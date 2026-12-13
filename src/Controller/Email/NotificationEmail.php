<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Email;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

class NotificationEmail {

	use PluginControllerConsumer;

	public const FAILURES_TRANSIENT = 'shield_notification_email_failures';

	/**
	 * Count consecutive failures across reports and instant alerts sent to the report address.
	 * A null label means the caller logs its own failure event.
	 */
	public static function send( EmailVO $email, ?string $failureLabel ) :bool {
		try {
			$sent = self::con()->email_con->sendVO( $email );
		}
		catch ( \Exception $e ) {
			$sent = false;
		}

		$failures = (int)\get_transient( self::FAILURES_TRANSIENT );
		if ( !$sent ) {
			// Cover two weekly reports even when cron runs late.
			\set_transient( self::FAILURES_TRANSIENT, $failures + 1, 2 * \WEEK_IN_SECONDS );
			if ( $failureLabel !== null ) {
				self::con()->comps->events->fireEvent( 'notification_email_failed', [
					'audit_params' => [ 'type' => $failureLabel ],
				] );
			}
		}
		elseif ( $failures > 0 ) {
			\delete_transient( self::FAILURES_TRANSIENT );
		}
		return $sent;
	}

	public static function hasRepeatedFailures() :bool {
		return (int)\get_transient( self::FAILURES_TRANSIENT ) >= 2;
	}
}
