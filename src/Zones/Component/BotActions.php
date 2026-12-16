<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;
use FernleafSystems\Wordpress\Services\Utilities\Net\DNS;

class BotActions extends Base {

	public function title() :string {
		return __( 'Bot Actions', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		/* translators: %s: plugin name */
		return sprintf( __( "Decide how %s should respond when a bot performs certain actions.", 'wp-simple-firewall' ),
			self::con()->labels->Name );
	}

	public function attentionGuidance() :array {
		$signals = $this->botSignalStates();
		if ( $signals[ 'track_fakewebcrawler' ] && $this->hasPrimaryPenalty( $signals ) && $this->crawlerDnsIssue() !== '' ) {
			return [
				'action' => __( 'Ask your host to enable crawler DNS verification', 'wp-simple-firewall' ),
				'why'    => __( 'Shield skips the fake crawler penalty when it cannot perform the required DNS checks.', 'wp-simple-firewall' ),
			];
		}
		return [
			'action' => __( 'Penalise bots that attack your login', 'wp-simple-firewall' ),
			'why'    => sprintf(
				/* translators: %s: plugin name */
				__( 'Failed logins, invalid usernames and XML-RPC access are the clearest signs of a password-guessing bot. When they count as offenses, %s blocks the IP address of a bot that keeps trying.', 'wp-simple-firewall' ),
				self::con()->labels->Name
			),
		];
	}

	public function crawlerDnsNote() :string {
		return self::con()->opts->optGet( 'track_fakewebcrawler' ) === 'log' ? $this->crawlerDnsIssue() : '';
	}

	private function crawlerDnsIssue() :string {
		// Another plugin may load an older, unprefixed WordPress Services (before 3.17.9) without this check.
		// @phpstan-ignore function.alreadyNarrowedType
		if ( !\method_exists( DNS::class, 'MissingVerificationFunctions' ) ) {
			return '';
		}
		$ipv4 = DNS::MissingVerificationFunctions( 4 );
		$ipv6 = DNS::MissingVerificationFunctions( 6 );
		if ( empty( $ipv4 ) && empty( $ipv6 ) ) {
			return '';
		}

		return sprintf(
			/* translators: %1$s: affected IP versions, %2$s: PHP functions to enable */
			__( 'Fake crawler detection is limited for %1$s. Published IP ranges still work. Ask your host to enable %2$s for DNS verification.', 'wp-simple-firewall' ),
			empty( $ipv4 ) ? 'IPv6' : ( empty( $ipv6 ) ? 'IPv4' : 'IPv4/IPv6' ),
			\implode( ', ', \array_unique( \array_merge( $ipv4, $ipv6 ) ) )
		);
	}

	protected function status() :array {
		$signalStates = $this->botSignalStates();
		$status = parent::status();
		$status[ 'level' ] = EnumEnabledStatus::GOOD;

		if ( !$this->hasPrimaryPenalty( $signalStates ) ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = __( 'No primary bot penalties are enabled for login abuse or XML-RPC attacks.', 'wp-simple-firewall' );
		}

		$issue = $signalStates[ 'track_fakewebcrawler' ] ? $this->crawlerDnsIssue() : '';
		if ( $issue !== '' ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = $this->fixedByNoSetting( $issue );
		}

		$definitions = $this->botSignalDefinitions();
		foreach ( \array_keys( \array_filter( $signalStates, static fn( bool $enabled ) :bool => !$enabled ) ) as $signalKey ) {
			$exp = $this->signalNotPenalisedExplanation( $signalKey );
			// A main penalty is how to fix having none on; the others are only said.
			$status[ 'exp' ][] = empty( $definitions[ $signalKey ][ 'primary' ] ) ? $this->saidOnly( $exp ) : $exp;
		}

		// Offenses only lead to a block once they reach the limit, so a limit of 0 leaves them doing nothing. The
		// limit is set in another topic, so this is said about these settings as a whole.
		if ( !self::con()->comps->opts_lookup->enabledIpAutoBlock() ) {
			$status[ 'exp' ][] = $this->saidOnly( __( "Responses that record an offense have no effect while the offense limit is 0.", 'wp-simple-firewall' ) );
		}

		return $status;
	}

	/**
	 * Each signal is its own setting, so the reason is shown on that setting.
	 */
	private function signalNotPenalisedExplanation( string $signalKey ) :string {
		return $this->explanationFixedBy( sprintf(
			/* translators: %s: name of the bot signal */
			__( "Visitors that repeatedly trigger the signal '%s' aren't penalised.", 'wp-simple-firewall' ),
			$this->botSignalDefinitions()[ $signalKey ][ 'name' ]
		), $signalKey );
	}

	/** @param array<string,bool> $signals */
	private function hasPrimaryPenalty( array $signals ) :bool {
		foreach ( $this->botSignalDefinitions() as $key => $definition ) {
			if ( $definition[ 'primary' ] && $signals[ $key ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<string,bool>
	 */
	private function botSignalStates() :array {
		$states = [];
		foreach ( \array_keys( $this->botSignalDefinitions() ) as $signalKey ) {
			$states[ $signalKey ] = !\in_array( self::con()->opts->optGet( $signalKey ), [ 'disabled', 'log' ], true );
		}
		return $states;
	}

	/**
	 * @return array<string,array{name:string,primary:bool}>
	 */
	private function botSignalDefinitions() :array {
		return [
			'track_logininvalid'   => [ 'name' => __( 'Invalid Usernames', 'wp-simple-firewall' ), 'primary' => true ],
			'track_loginfailed'    => [ 'name' => __( 'Failed Login', 'wp-simple-firewall' ), 'primary' => true ],
			'track_xmlrpc'         => [ 'name' => __( 'XML-RPC Access', 'wp-simple-firewall' ), 'primary' => true ],
			'track_fakewebcrawler' => [ 'name' => __( 'Fake Web Crawler', 'wp-simple-firewall' ), 'primary' => false ],
			'track_404'            => [ 'name' => __( '404 Detect', 'wp-simple-firewall' ), 'primary' => false ],
			'track_linkcheese'     => [ 'name' => __( 'Link Cheese', 'wp-simple-firewall' ), 'primary' => false ],
			'track_invalidscript'  => [ 'name' => __( 'Invalid Script Load', 'wp-simple-firewall' ), 'primary' => false ],
		];
	}
}
