<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class WebApplicationFirewall extends Base {

	public function title() :string {
		return __( 'Web Application Firewall (WAF)', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Block requests to the site that contain suspicious data.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Turn on the firewall rules', 'wp-simple-firewall' ),
			'why'    => __( 'SQL injection, cross-site scripting and directory traversal in requests are common ways to attack a site. The firewall rules block requests that try them.', 'wp-simple-firewall' ),
		];
	}

	/**
	 * Switched off, the firewall is Important rather than Critical, as it always has been.
	 */
	protected function status() :array {
		$status = parent::status();
		if ( self::con()->comps->firewall_rules->isEnabled() ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = $this->explanationFixedBy(
				__( "Requests aren't checked against the firewall rules.", 'wp-simple-firewall' ),
				'fw_rules_enabled'
			);
		}
		return $status;
	}
}
