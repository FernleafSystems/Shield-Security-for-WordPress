<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support\{
	BuildCapabilityReport,
	BuildSyncPayload,
	CentralDisabledException,
	CentralOptions,
	ConnectionStore,
	PairingSessionStore,
	PairingTokenStore,
	SeenNonceStore,
	SignedRequest
};
use FernleafSystems\Wordpress\Services\Services;

class CentralController {

	use PluginControllerConsumer;

	public const PAIRING_TOKEN_TTL = 900;

	/**
	 * How far a signed request's time may be from the site's clock, either way. It's wide so that a site whose clock is
	 * a little out never drops off; the nonce, kept for twice as long, stops a request being used twice inside it.
	 */
	public const SIGNED_REQUEST_WINDOW = 3600;

	public function isEnabled() :bool {
		return (bool)\apply_filters( 'shield/central/enabled', false )
			   && self::con()->comps->opts_lookup->isPluginEnabled()
			   && !self::con()->this_req->is_force_off;
	}

	public function assertEnabled() :void {
		if ( !$this->isEnabled() ) {
			throw new CentralDisabledException( 'Central is disabled.' );
		}
	}

	/**
	 * When the site was linked to Central, or 0 if it isn't.
	 */
	public function linkedAt() :int {
		return (int)( ( new ConnectionStore() )->read()[ 'paired_at' ] ?? 0 );
	}

	/**
	 * @return array{pairing_token:string, ttl_seconds:int, expires_at:string}
	 */
	public function issuePairingToken( int $ttlSeconds = self::PAIRING_TOKEN_TTL ) :array {
		$this->assertEnabled();
		$token = \bin2hex( \random_bytes( 32 ) );
		( new PairingTokenStore() )->add( $token, $ttlSeconds );
		return [
			'pairing_token' => $token,
			'ttl_seconds'   => $ttlSeconds,
			'expires_at'    => \gmdate( 'c', \time() + $ttlSeconds ),
		];
	}

	public function pairBootstrap( string $pairingToken, string $siteUrl ) :array {
		$this->assertEnabled();
		$tokenStore = new PairingTokenStore();
		if ( !$tokenStore->has( $pairingToken ) ) {
			return $this->failure( 'invalid_pairing_token', 'The ShieldCentral pairing token is invalid or expired.' );
		}

		$pairingSession = ( new PairingSessionStore() )->create(
			$pairingToken,
			$siteUrl
		);
		$tokenStore->forget( $pairingToken );

		return [
			'success'         => true,
			'pairing_session' => $pairingSession,
		];
	}

	public function pairHealth( string $pairingSession ) :array {
		$this->assertEnabled();
		if ( !( new PairingSessionStore() )->exists( $pairingSession ) ) {
			return $this->failure( 'invalid_pairing_session', 'The ShieldCentral pairing session is invalid or expired.' );
		}

		return [
			'success'            => true,
			'site_name'          => (string)\get_bloginfo( 'name' ),
			'wordpress_home_url' => Services::WpGeneral()->getHomeUrl(),
			'wordpress_site_url' => \site_url( '/' ),
			'capability_report'  => ( new BuildCapabilityReport() )->build(),
			'reported_channels'  => [ BuildSyncPayload::CHANNEL_REST ],
			'reported_actions'   => BuildSyncPayload::ACTIONS,
		];
	}

	public function pairFinalize( string $pairingSession, string $siteUuid ) :array {
		$this->assertEnabled();
		if ( !( new PairingSessionStore() )->exists( $pairingSession ) ) {
			return $this->failure( 'invalid_pairing_session', 'The ShieldCentral pairing session is invalid or expired.' );
		}

		( new PairingSessionStore() )->delete( $pairingSession );

		return \array_merge(
			[ 'success' => true ],
			( new ConnectionStore() )->create( $siteUuid )
		);
	}

	/**
	 * Ends a link that didn't finish: the pairing session always, and the connection too when Central signs for it.
	 */
	public function pairCleanup( string $pairingSession, SignedRequest $req ) :array {
		$this->assertEnabled();
		( new PairingSessionStore() )->delete( $pairingSession );

		if ( $req->isSigned() ) {
			return $this->whenConnected( $req, fn() :array => $this->unlink() );
		}

		return [ 'success' => true ];
	}

	public function siteUnpair( SignedRequest $req ) :array {
		return $this->whenConnected( $req, fn() :array => $this->unlink() );
	}

	public function syncCollect( SignedRequest $req ) :array {
		$since = $req->param( 'daily_totals_since' );
		return $this->whenConnected(
			$req,
			fn() :array => ( new BuildSyncPayload() )->build( \is_string( $since ) ? $since : null )
		);
	}

	public function optionsGet( SignedRequest $req ) :array {
		return $this->whenConnected(
			$req,
			fn() :array => ( new CentralOptions() )->get( (string)$req->param( 'known_catalogue_hash' ) )
		);
	}

	public function optionsSet( SignedRequest $req ) :array {
		$options = $req->param( 'options' );
		return $this->whenConnected(
			$req,
			fn() :array => ( new CentralOptions() )->set( (string)$req->param( 'catalogue_hash' ), \is_array( $options ) ? $options : [] )
		);
	}

	/**
	 * Answers a request that Central signed for this site's connection, within the time window, and that the site hasn't
	 * accepted before. Only a wrong signature asks Central to reconnect: a relink can't mend a wrong clock or a replay.
	 */
	private function whenConnected( SignedRequest $req, \Closure $respond ) :array {
		$this->assertEnabled();
		if ( !( new ConnectionStore() )->verify( $req ) ) {
			return $this->failure( 'invalid_signature', 'The ShieldCentral request signature is invalid.', true );
		}
		if ( \abs( \time() - $req->timestamp() ) > self::SIGNED_REQUEST_WINDOW ) {
			return $this->failure(
				'request_out_of_time',
				"The ShieldCentral request's time is more than an hour from the site's clock. Check the site's server time."
			);
		}
		$nonces = new SeenNonceStore();
		if ( $nonces->has( $req->nonce() ) ) {
			return $this->failure( 'request_replayed', 'The ShieldCentral request has already been used.' );
		}
		// a request dated up to a window ahead stays acceptable for two windows, so its nonce is kept a little longer
		$nonces->add( $req->nonce(), 2*self::SIGNED_REQUEST_WINDOW + 60 );

		return $respond();
	}

	private function unlink() :array {
		( new ConnectionStore() )->delete();
		return [ 'success' => true ];
	}

	private function failure( string $diagnosticCode, string $message, bool $reconnectRequired = false ) :array {
		return [
			'success'            => false,
			'message'            => $message,
			'diagnostic_code'    => $diagnosticCode,
			'reconnect_required' => $reconnectRequired,
		];
	}
}
