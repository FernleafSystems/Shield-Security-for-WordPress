<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts;

class EmailInstantAlertAdminLogin extends EmailSecurityAlert {

	public const SLUG = 'email_instant_alert_admin_login';
	protected const OPTION = 'instant_alert_admin_login';

	protected function buildAlert( array $data ) :array {
		$login = $data[ 'admin_login' ];
		$ip = $login[ 'ip' ];
		if ( $login[ 'ip_identity' ] !== '' ) {
			$ip .= ' ('.$login[ 'ip_identity' ].')';
		}
		return [
			/* translators: %s: role threshold, such as Administrator+ */
			'category'   => sprintf( __( '%s login', 'wp-simple-firewall' ), $this->displayText( $login[ 'role_name' ] ) ),
			/* translators: %s: WordPress username */
			'title'      => sprintf( __( 'Login detected for %s', 'wp-simple-firewall' ), $this->displayText( $login[ 'username' ] ) ),
			'intro'      => __( 'WordPress accepted the sign-in details. If two-factor authentication is required, that check may still be pending.', 'wp-simple-firewall' ),
			'lines'      => [
				$this->alertLine( __( 'Account', 'wp-simple-firewall' ), $login[ 'username' ] ),
				$this->alertLine( __( 'Email', 'wp-simple-firewall' ), $login[ 'user_email' ] ),
				$this->alertLine( __( 'IP address', 'wp-simple-firewall' ), $ip ),
			],
			'review'     => __( 'Review account activity', 'wp-simple-firewall' ),
			'review_url' => self::con()->plugin_urls->investigateByUser( (string)( $login[ 'user_id' ] ?? $login[ 'username' ] ) ),
			'note'       => __( 'If you recognise this login, no action is needed.', 'wp-simple-firewall' ),
		];
	}
}
