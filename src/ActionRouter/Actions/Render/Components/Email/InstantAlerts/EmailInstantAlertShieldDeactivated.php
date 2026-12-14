<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\AlertStyle;
use FernleafSystems\Wordpress\Services\Services;

class EmailInstantAlertShieldDeactivated extends EmailSecurityAlert {

	public const SLUG = 'email_instant_alert_shield_deactivated';
	protected const OPTION = 'instant_alert_shield_deactivated';

	protected function getEmailFlags() :array {
		return parent::getEmailFlags() + [ 'is_deactivated' => true ];
	}

	protected function buildAlert( array $data ) :array {
		$event = $data[ 'shield_deactivated' ];
		$name = self::con()->labels->Name;
		$time = \strtotime( $event[ 'time' ] );
		return [
			'category'   => __( 'Protection off', 'wp-simple-firewall' ),
			/* translators: %s: plugin name */
			'title'      => sprintf( __( '%s was deactivated', 'wp-simple-firewall' ), $name ),
			/* translators: %s: plugin name */
			'intro'      => sprintf( __( '%s is no longer protecting this site. If you didn’t expect this change, reactivate it on the WordPress Plugins page.', 'wp-simple-firewall' ), $name ),
			'lines'      => [
				$this->alertLine( __( 'Account', 'wp-simple-firewall' ), $event[ 'user' ] ),
				$this->alertLine( __( 'IP address', 'wp-simple-firewall' ), $event[ 'ip' ] ),
				$this->alertLine( __( 'Deactivated', 'wp-simple-firewall' ), $time === false ? $event[ 'time' ] : AlertStyle::timestamp( $time ) ),
				$this->alertLine( __( 'Request', 'wp-simple-firewall' ), $event[ 'path' ], self::LINE_STYLE_CODE ),
			],
			'review'     => __( 'Open Plugins page', 'wp-simple-firewall' ),
			'review_url' => Services::WpGeneral()->getAdminUrl_Plugins(),
			/* translators: %s: plugin name */
			'note'       => sprintf( __( 'Opening the page won’t reactivate %s automatically.', 'wp-simple-firewall' ), $name ),
		];
	}
}
