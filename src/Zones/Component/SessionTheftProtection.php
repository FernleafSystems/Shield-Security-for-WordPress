<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;
use FernleafSystems\Wordpress\Services\Services;

class SessionTheftProtection extends Base {

	public function title() :string {
		return __( 'Session Hijacking Protection', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Protect user sessions against the threat of hijacking and theft.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Protect logged-in sessions', 'wp-simple-firewall' ),
			'why'    => __( 'Someone who steals a person\'s login cookie can act as them without their password. Locking a session to where it started, or ending it once it\'s left idle, limits what a stolen one can do.', 'wp-simple-firewall' ),
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function status() :array {
		$con = self::con();
		$lookup = $con->comps->opts_lookup;

		$status = parent::status();

		// Neither a session lock nor an idle timeout is Important. Either one is enough not to raise the other.
		$status[ 'level' ] = empty( $con->opts->optGet( 'session_lock' ) ) && $lookup->getSessionIdleInterval() === 0
			? EnumEnabledStatus::OKAY
			: EnumEnabledStatus::GOOD;

		if ( empty( $con->opts->optGet( 'session_lock' ) ) ) {
			$status[ 'exp' ][] = $this->explanationFixedBy( __( "It's good practice to lock a session at least 1 property to help prevent theft of the session.", 'wp-simple-firewall' ), 'session_lock' );
		}
		if ( $lookup->getSessionIdleInterval() === 0 ) {
			$status[ 'exp' ][] = $this->explanationFixedBy( __( "It's good practice to limit session lifetime, particularly when left idle.", 'wp-simple-firewall' ), 'session_idle_timeout_interval' );
		}
		$source = Services::Request()->getIpDetector()->getPublicRequestSource();
		// No source means no visitor to read one from, such as a scheduled run: nothing to judge.
		if ( !\in_array( $source, [ 'REMOTE_ADDR', '' ], true ) && \in_array( 'ip', $con->opts->optGet( 'session_lock' ), true ) ) {
			$status[ 'exp' ][] = $this->explanationFixedBy(
				/* translators: %s: name of the visitor IP source */
				sprintf( __( 'Session IP locking is enabled, but the current visitor IP source (%s) can weaken that protection.', 'wp-simple-firewall' ), $source ),
				'session_lock'
			);
		}

		return $status;
	}
}
