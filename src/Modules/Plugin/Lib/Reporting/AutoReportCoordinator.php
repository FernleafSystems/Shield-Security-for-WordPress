<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\AlertPreferences;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Reports\Ops as ReportsDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\RetrieveCount;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Controller\Afs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\WpContentFindings;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

class AutoReportCoordinator {
	use PluginControllerConsumer;

	public function run() :void {
		// Held reports aren't built at all; their next run after the hold picks up what's pending.
		if ( $this->isReportEmailHoldActive() ) {
			return;
		}
		$this->attemptAlert();
		$this->attempt( Constants::REPORT_TYPE_INFO );
	}

	/** The scan hooks must never trigger a scheduled summary. */
	public function afterScan() :void {
		if ( !$this->isReportEmailHoldActive() ) {
			$this->attemptAlert();
		}
	}

	protected function buildScanAlert() :?ReportVO {
		$enabled = AlertPreferences::enabledScans( self::con()->opts );
		if ( empty( $enabled ) || !$this->hasPendingFindings( $enabled ) ) {
			return null;
		}

		$report = new ReportVO();
		$report->type = Constants::REPORT_TYPE_ALERT;
		$report->areas = [ Constants::REPORT_AREA_SCANS => [ 'scan_results' ] ];
		$data = ( new Data\BuildForScans( $report ) )->build();
		// Filter before calculating counts, examples and the IDs to mark as notified.
		$data[ 'scan_results' ] = \array_values( \array_filter(
			$data[ 'scan_results' ],
			static fn( array $row ) => isset( $enabled[ $row[ 'slug' ] ] )
		) );
		$report->areas_data = [ Constants::REPORT_AREA_SCANS => $data ];
		$report->alert_digest = ( new BuildAlertDigestContract() )->build( $report );
		return $report->alert_digest[ 'has_new_items' ] ? $report : null;
	}

	// Avoid loading every active finding on quiet hourly runs. All file categories share the AFS scan.
	private function hasPendingFindings( array $enabled ) :bool {
		$scans = self::con()->comps->scans;
		$slugs = \array_unique( \array_map( static fn( string $key ) => \explode( '_', $key, 2 )[ 0 ], \array_keys( $enabled ) ) );
		foreach ( $slugs as $slug ) {
			$count = ( new RetrieveCount() )->setScanController( $scans->getScanCon( $slug ) );
			if ( $slug === Afs::SCAN_SLUG ) {
				// Only a malware alert can notify a discovery with a malware match.
				$canAlertMalware = isset( $enabled[ Afs::SCAN_SLUG.'_malware' ] ) && $scans->AFS()->isEnabledMalwareScanPHP();
				$count->addWheres( [ 'NOT '.( $canAlertMalware ? WpContentFindings::reviewOnly() : WpContentFindings::discovery() ) ] );
			}
			if ( $count->count( RetrieveCount::CONTEXT_NOT_YET_NOTIFIED ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	protected function attemptAlert() :?ReportVO {
		if ( !$this->isReadyForScanResultNotifications() ) {
			return null;
		}
		$report = $this->buildScanAlert();
		if ( $report !== null && $this->persistAlertNotifications( $report ) ) {
			$this->sendNotificationEmail( $report );
		}
		return $report;
	}

	protected function attempt( string $reportType ) :?ReportVO {
		if ( !$this->isReadyForScanResultNotifications() ) {
			return null;
		}
		try {
			$report = $this->createReport( $reportType );
			$report->record = $this->buildAndStoreReport( $report );
			$this->sendNotificationEmail( $report );
			return $report;
		}
		catch ( Exceptions\ReportBuildException $e ) {
			return null;
		}
	}

	protected function createReport( string $reportType ) :ReportVO {
		return ( new CreateReportVO() )->create( $reportType );
	}

	protected function buildAndStoreReport( ReportVO $report ) :ReportsDB\Record {
		return ( new ReportGenerator() )->buildAndStore( $report );
	}

	protected function sendNotificationEmail( ReportVO $report ) :void {
		( new ReportGenerator() )->sendNotificationEmail( $report );
	}

	protected function persistAlertNotifications( ReportVO $report ) :bool {
		return ( new ReportGenerator() )->persistAlertNotifications( $report );
	}

	protected function isReadyForScanResultNotifications() :bool {
		return self::con()->comps->scans->isReadyForScanResultNotifications();
	}

	protected function isReportEmailHoldActive() :bool {
		return ( new ReportEmailHold() )->isActive();
	}
}
