<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class ScanScheduling extends Base {

	public function title() :string {
		return __( 'Scan Scheduling', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Run automatic scans frequently enough to catch problems early.', 'wp-simple-firewall' );
	}

	protected function configItem() :string {
		return 'scan_frequency';
	}

	/**
	 * Scanning once a day is enough, so how often scans run is only said, never raised.
	 */
	protected function status() :array {
		$status = parent::status();
		$status[ 'level' ] = EnumEnabledStatus::GOOD;
		$status[ 'exp' ][] = (int)self::con()->opts->optGet( 'scan_frequency' ) > 1
			? __( 'Scans are scheduled to run at least twice per day.', 'wp-simple-firewall' )
			: $this->explanationFixedBy( __( 'Scans are only scheduled to run once per day.', 'wp-simple-firewall' ), 'scan_frequency' );
		return $status;
	}
}
