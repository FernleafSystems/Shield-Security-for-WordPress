<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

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
		return [
			'action' => __( 'Penalise bots that attack your login', 'wp-simple-firewall' ),
			'why'    => sprintf(
				/* translators: %s: plugin name */
				__( 'Failed logins, invalid usernames and XML-RPC access are the clearest signs of a password-guessing bot. When they count as offenses, %s blocks the IP address of a bot that keeps trying.', 'wp-simple-firewall' ),
				self::con()->labels->Name
			),
		];
	}

	/**
	 * Only the main penalties being off is Important. Which others are on is tuning, and the offense limit being 0
	 * is raised by automatic IP blocking itself, so both are only said.
	 */
	protected function status() :array {
		$signalStates = $this->botSignalStates();
		$status = parent::status();
		$status[ 'level' ] = EnumEnabledStatus::GOOD;

		if ( \count( \array_filter( \array_intersect_key(
			$signalStates,
			\array_filter(
				$this->botSignalDefinitions(),
				static fn( array $definition ) :bool => !empty( $definition[ 'primary' ] )
			)
		) ) ) === 0 ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = __( 'No primary bot penalties are enabled for login abuse or XML-RPC attacks.', 'wp-simple-firewall' );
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
			'track_useragent'      => [ 'name' => __( 'Empty User Agents', 'wp-simple-firewall' ), 'primary' => false ],
		];
	}
}
