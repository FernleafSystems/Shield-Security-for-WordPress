<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class Reporting extends Base {

	public function title() :string {
		return __( 'Reporting', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Manage alert digests and informational status reports.', 'wp-simple-firewall' );
	}

	public function configureRows() :array {
		return [
			$this->buildConfigureRowInput(
				'reporting',
				__( 'Reports', 'wp-simple-firewall' ),
				EnumEnabledStatus::NEUTRAL,
				__( 'Manage alert digest delivery, informational reports, and reporting email settings.', 'wp-simple-firewall' ),
				[],
				$this->buildConfigureRowScope(
					$this->configZoneComponentSlugs(),
					$this->configureRowOptionsForSections( [ 'section_reporting' ] ),
					'',
					__( 'Edit report settings', 'wp-simple-firewall' )
				)
			),
		];
	}
}
