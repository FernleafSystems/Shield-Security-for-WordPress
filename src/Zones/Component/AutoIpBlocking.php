<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class AutoIpBlocking extends Base {

	public function title() :string {
		return __( 'Automatic IP Blocking', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Monitor for malicious visitors and automatically block their IP addresses.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Turn on automatic IP blocking', 'wp-simple-firewall' ),
			'why'    => sprintf(
				/* translators: %s: plugin name */
				__( 'Without it, a visitor can keep attacking this site for as long as they like. With an offense limit set, %s blocks an IP address once it has caused that many offenses.', 'wp-simple-firewall' ),
				self::con()->labels->Name
			),
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function status() :array {
		$lookup = self::con()->comps->opts_lookup;

		$status = parent::status();

		if ( $lookup->enabledIpAutoBlock() ) {
			// The limit is tuning, so a high one is only said.
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
			if ( $lookup->getIpAutoBlockOffenseLimit() >= 20 ) {
				$status[ 'exp' ][] = $this->explanationFixedBy( __( 'The offense limit is quite high - you may want to consider decreasing it.', 'wp-simple-firewall' ), 'transgression_limit' );
			}
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::BAD;
			$status[ 'exp' ][] = $this->explanationFixedBy( __( "Set a limit to offenses allowed before visitor IP is automatically blocked.", 'wp-simple-firewall' ), 'transgression_limit' );
		}

		return $status;
	}
}
