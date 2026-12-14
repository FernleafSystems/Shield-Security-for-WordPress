<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts;

class EmailInstantAlertFirewallBlock extends EmailSecurityAlert {

	public const SLUG = 'email_instant_alert_firewall_block';
	protected const OPTION = 'instant_alert_firewall_block';

	protected function buildAlert( array $data ) :array {
		$block = $data[ 'firewall_block' ];
		return [
			'category'   => __( 'Firewall · Blocked', 'wp-simple-firewall' ),
			/* translators: %s: plugin name */
			'title'      => sprintf( __( '%s blocked a suspicious request', 'wp-simple-firewall' ), self::con()->labels->Name ),
			'intro'      => __( 'No action is needed. The request matched a firewall rule and was blocked.', 'wp-simple-firewall' ),
			'lines'      => [
				$this->alertLine( __( 'Firewall rule', 'wp-simple-firewall' ), $block[ 'firewall_rule_name' ] ),
				$this->alertLine( __( 'IP address', 'wp-simple-firewall' ), $block[ 'ip' ] ),
				$this->alertLine( __( 'Request path', 'wp-simple-firewall' ), $block[ 'request_path' ], self::LINE_STYLE_CODE ),
				$this->alertLine( __( 'Parameter', 'wp-simple-firewall' ), $block[ 'match_request_param' ], self::LINE_STYLE_CODE ),
			],
			'review'     => __( 'Investigate IP address', 'wp-simple-firewall' ),
			'review_url' => self::con()->plugin_urls->investigateByIp( $block[ 'ip' ] ),
		];
	}
}
