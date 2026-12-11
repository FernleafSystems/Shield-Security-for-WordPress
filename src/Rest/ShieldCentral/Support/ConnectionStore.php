<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support;

class ConnectionStore {

	public const OPTION_KEY = 'shield_central_connection';

	public const AUTH_MODE = 'hmac';

	public function create( string $siteUuid ) :array {
		$secret = $this->generateSecret();
		$baseEndpoint = $this->restBaseEndpoint();

		$this->write( [
			'site_uuid'             => $siteUuid,
			'shared_secret_hash'    => $this->hashSecret( $secret ),
			'preferred_auth_mode'   => self::AUTH_MODE,
			'established_auth_modes' => [ self::AUTH_MODE ],
			'trusted_endpoint_url'  => $baseEndpoint,
			'callback_endpoint_url' => $baseEndpoint,
			'paired_at'             => \time(),
		] );

		return [
			'preferred_auth_mode'    => self::AUTH_MODE,
			'established_auth_modes' => [ self::AUTH_MODE ],
			'connection_material'    => [
				'shared_secret' => $secret,
			],
			'trusted_endpoint_url'   => $baseEndpoint,
			'callback_endpoint_url'  => $baseEndpoint,
		];
	}

	/**
	 * Whether the request was signed for this site's connection. The key is the shared secret's hash, which is what the
	 * site keeps, so Central signs with the SHA-256 of the secret it holds.
	 */
	public function verify( SignedRequest $req ) :bool {
		$connection = $this->read();
		return $req->siteUuid() !== ''
			   && (string)( $connection[ 'site_uuid' ] ?? '' ) === $req->siteUuid()
			   && $req->isSignedWith( (string)( $connection[ 'shared_secret_hash' ] ?? '' ) );
	}

	public function delete() :void {
		\delete_option( self::OPTION_KEY );
	}

	public function read() :array {
		$stored = \get_option( self::OPTION_KEY, [] );
		return \is_array( $stored ) ? $stored : [];
	}

	private function write( array $connection ) :void {
		\update_option( self::OPTION_KEY, $connection, false );
	}

	private function hashSecret( string $secret ) :string {
		return \hash( 'sha256', $secret );
	}

	private function generateSecret() :string {
		return \bin2hex( \random_bytes( 32 ) );
	}

	private function restBaseEndpoint() :string {
		return \rtrim( \rest_url( 'shield/v1/shield-central' ), '/' );
	}
}
