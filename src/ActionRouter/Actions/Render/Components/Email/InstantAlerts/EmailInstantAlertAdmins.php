<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts;

class EmailInstantAlertAdmins extends EmailSecurityAlert {

	public const SLUG = 'email_instant_alert_admins';
	protected const OPTION = 'instant_alert_admins';

	protected function buildAlert( array $data ) :array {
		$labels = [
			'added'      => __( 'New administrator', 'wp-simple-firewall' ),
			'removed'    => __( 'Account deleted', 'wp-simple-firewall' ),
			'user_pass'  => __( 'Password changed for', 'wp-simple-firewall' ),
			'user_email' => __( 'Email changed for', 'wp-simple-firewall' ),
			'promoted'   => __( 'Gained admin access', 'wp-simple-firewall' ),
			'demoted'    => __( 'Lost admin access', 'wp-simple-firewall' ),
		];
		$lines = [];
		$accounts = [];
		foreach ( $data as $change => $usernames ) {
			foreach ( $usernames as $username ) {
				$accounts[ $username ] = true;
				$lines[] = $this->alertLine( $labels[ $change ], $username );
			}
		}
		$count = \count( $accounts );
		return [
			'category'   => __( 'Administrator changes', 'wp-simple-firewall' ),
			/* translators: %s: number of distinct WordPress accounts */
			'title'      => sprintf( _n( '%s administrator account changed', '%s administrator accounts changed', $count, 'wp-simple-firewall' ), $count ),
			'intro'      => __( 'If you don’t recognise these changes, check who has administrator access now.', 'wp-simple-firewall' ),
			'lines'      => $lines,
			'review'     => __( 'Review administrators', 'wp-simple-firewall' ),
			'review_url' => admin_url( 'users.php?role=administrator' ),
		];
	}
}
