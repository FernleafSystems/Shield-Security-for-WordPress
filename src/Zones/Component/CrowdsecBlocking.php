<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class CrowdsecBlocking extends Base {

	public function title() :string {
		return __( 'CrowdSec IP Blocking', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Crowd-Sourced IP address blocking in partnership with CrowdSec.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Turn on CrowdSec IP blocking', 'wp-simple-firewall' ),
			'why'    => sprintf(
				/* translators: %s: plugin name */
				__( 'CrowdSec shares the IP addresses of attackers seen across many sites. With it on, %s blocks those addresses before they reach this site.', 'wp-simple-firewall' ),
				self::con()->labels->Name
			),
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function status() :array {
		$status = parent::status();

		if ( self::con()->comps->opts_lookup->enabledCrowdSecAutoBlock() ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = __( "Switch-on the CrowdSec feature to block known (crowd-sourced) malicious IPs.", 'wp-simple-firewall' );
		}

		return $status;
	}
}
