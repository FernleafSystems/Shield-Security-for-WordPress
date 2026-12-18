<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\Plugin\Lib\Reporting;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Queue\QueueItemVO;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Store;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\{
	BuildAlertDigestContract,
	Constants,
	ReportGenerator,
	ReportVO
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\Data\BuildForScans;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Processing\{
	MalwareStatus,
	RetrieveMalwareMalaiStatus
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

/**
 * @phpstan-import-type ScanReportRow from BuildForScans
 */
class MalaiPendingAlertIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionsSnapshot = [];

	public function set_up() {
		parent::set_up();
		foreach ( [ 'malware', 'scans', 'scan_results', 'scan_result_items', 'scan_result_item_meta' ] as $dbKey ) {
			$this->requireDb( $dbKey );
		}
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [
			'enable_core_file_integrity_scan',
			'file_scan_areas',
			'scan_alert_malware',
		] );
		$this->enableCapabilities( true );
		self::con()->opts
			->optSet( 'enable_core_file_integrity_scan', 'Y' )
			->optSet( 'file_scan_areas', [ 'plugins', 'malware_php' ] )
			->store();
		self::con()->cache_dir_handler->buildSubDir( 'integration-fixture' );
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->optionsSnapshot );
		parent::tear_down();
	}

	public function test_new_pending_malware_on_an_old_discovery_gets_one_grace_period() :void {
		$this->enablePremiumCapabilities( [ 'scan_files_everywhere', 'scan_malware_local', 'scan_malware_malai' ] );
		self::con()->opts->optSet( 'file_scan_areas', [ 'wp', 'wpcontent', 'malware_php' ] )->store();
		$path = 'wp-content/old-discovery.php';
		$flags = [ 'is_in_core' => 1, 'is_in_wpcontent' => 1, 'is_unidentified' => 1 ];
		$id = TestDataFactory::insertAfsFileScanResultTracked( TestDataFactory::insertCompletedScan( 'afs' ), $path, $flags )[ 'result_item_id' ];
		$old = Services::Request()->ts() - \DAY_IN_SECONDS;
		$this->setCreatedAt( $id, $old );
		$recordID = TestDataFactory::insertMalwareRecord( $path, 'pending', [ 'malai_status' => MalwareStatus::STATUS_UNKNOWN ] );
		$rescan = static function ( array $areas ) use ( $path, $recordID ) :void {
			$queue = new QueueItemVO();
			$queue->scan_id = TestDataFactory::insertCompletedScan( 'afs' );
			$queue->qitem_id = 0;
			$queue->scan = 'afs';
			( new Store() )->store( $queue, [
				$areas + [ 'path_fragment' => $path, 'is_mal' => 1, 'malware_record_id' => $recordID ],
			] );
		};
		$rescan( $flags );
		$entries = $this->buildEntries();
		$this->assertSame( [], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );
		$this->assertSame( [], $entries[ 'afs_wp' ][ 'notification_target_ids' ] );
		$this->assertSame( 0, $this->notifiedAt( $id ) );

		// The same file now appears only in malware scans. Keep the original assessment window.
		self::con()->opts->optSet( 'file_scan_areas', [ 'wp', 'malware_php' ] )->store();
		$rescan( [] );
		$rescan( [] );
		$this->assertSame( [], $this->buildEntries()[ 'afs_malware' ][ 'notification_target_ids' ] );

		global $wpdb;
		$this->assertSame( 1, $wpdb->update( self::con()->db_con->scan_result_item_meta->getTable(),
			[ 'meta_value' => (string)$old ], [ 'ri_ref' => $id, 'meta_key' => 'malware_detected_at' ] ) );
		$rescan( [] );
		$entries = $this->buildEntries();
		$this->assertSame( [ $id ], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );
		$this->assertSame( [], $entries[ 'afs_wp' ][ 'notification_target_ids' ] );
	}

	public function test_fresh_pending_malware_is_withheld_from_all_alert_rows_and_notification_targets() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$malwareOnlyID = $this->seedFinding( $scanID, 'only.php', MalwareStatus::STATUS_UNKNOWN );
		$mixedID = $this->seedFinding(
			$scanID,
			'mixed.php',
			MalwareStatus::STATUS_UNCLASSIFIED,
			[ 'is_checksumfail' => 1 ]
		);

		$entries = $this->buildEntries();
		$this->assertSame( 0, $entries[ 'afs_malware' ][ 'count' ] );
		$this->assertSame( [], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );
		$this->assertSame( 0, $entries[ 'afs_plugin' ][ 'count' ] );
		$this->assertSame( [], $entries[ 'afs_plugin' ][ 'notification_target_ids' ] );
		$this->assertNotContains( $malwareOnlyID, $entries[ 'afs_plugin' ][ 'notification_target_ids' ] );
		$this->assertNotContains( $mixedID, $entries[ 'afs_plugin' ][ 'notification_target_ids' ] );

		$report = $this->buildAlertReport( $entries );
		$this->assertSame( [], $report->alert_digest[ 'notification_target_ids' ] );
		$this->assertFalse( ( new ReportGenerator() )->persistAlertNotifications( $report ) );
		$this->assertSame( 0, $this->notifiedAt( $malwareOnlyID ) );
		$this->assertSame( 0, $this->notifiedAt( $mixedID ) );
	}

	public function test_expired_pending_results_are_released_and_notified_once() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$malwareOnlyID = $this->seedFinding( $scanID, 'expired-only.php', MalwareStatus::STATUS_UNKNOWN );
		$mixedID = $this->seedFinding(
			$scanID,
			'expired-mixed.php',
			MalwareStatus::STATUS_UNCLASSIFIED,
			[ 'is_checksumfail' => 1 ]
		);
		$createdAt = Services::Request()->ts() - \HOUR_IN_SECONDS;
		$this->setCreatedAt( $malwareOnlyID, $createdAt );
		$this->setCreatedAt( $mixedID, $createdAt );

		$entries = $this->buildEntries();
		$this->assertSame( 2, $entries[ 'afs_malware' ][ 'count' ] );
		$this->assertEqualsCanonicalizing(
			[ $malwareOnlyID, $mixedID ],
			$entries[ 'afs_malware' ][ 'notification_target_ids' ]
		);
		// Both files are in the one plugin, which counts once.
		$this->assertSame( 1, $entries[ 'afs_plugin' ][ 'count' ] );
		$this->assertEqualsCanonicalizing(
			[ $malwareOnlyID, $mixedID ],
			$entries[ 'afs_plugin' ][ 'notification_target_ids' ]
		);

		$report = $this->buildAlertReport( $entries );
		$this->assertEqualsCanonicalizing(
			[ $malwareOnlyID, $mixedID ],
			$report->alert_digest[ 'notification_target_ids' ]
		);
		$this->assertTrue( ( new ReportGenerator() )->persistAlertNotifications( $report ) );
		$this->assertGreaterThan( 0, $this->notifiedAt( $malwareOnlyID ) );
		$this->assertGreaterThan( 0, $this->notifiedAt( $mixedID ) );

		$entries = $this->buildEntries();
		$this->assertSame( [], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );
		$this->assertSame( [], $entries[ 'afs_plugin' ][ 'notification_target_ids' ] );

		self::con()->db_con->malware->getQueryUpdater()->updateById( $this->malwareRecordID( $mixedID ), [
			'malai_status'         => MalwareStatus::STATUS_MALWARE,
			'last_malai_status_at' => Services::Request()->ts(),
		] );
		$entries = $this->buildEntries();
		$this->assertSame( [], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );
		$this->assertSame( [], $entries[ 'afs_plugin' ][ 'notification_target_ids' ] );
	}

	public function test_missing_malware_record_respects_the_one_hour_grace() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$resultItemID = $this->seedFinding( $scanID, 'missing-record.php', MalwareStatus::STATUS_UNKNOWN );
		$this->assertTrue(
			self::con()->db_con->malware->getQueryDeleter()->deleteById( $this->malwareRecordID( $resultItemID ) )
		);

		$entries = $this->buildEntries();
		$this->assertSame( [], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );

		$this->setCreatedAt( $resultItemID, Services::Request()->ts() - \HOUR_IN_SECONDS );
		$entries = $this->buildEntries();
		$this->assertSame( [ $resultItemID ], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );
	}

	public function test_invalid_result_timestamps_fail_open() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$zeroID = $this->seedFinding( $scanID, 'zero-created.php', MalwareStatus::STATUS_UNKNOWN );
		$futureID = $this->seedFinding( $scanID, 'future-created.php', MalwareStatus::STATUS_UNKNOWN );
		$this->setCreatedAt( $zeroID, 0 );
		$this->setCreatedAt( $futureID, Services::Request()->ts() + \HOUR_IN_SECONDS );

		$entries = $this->buildEntries();
		$this->assertEqualsCanonicalizing(
			[ $zeroID, $futureID ],
			$entries[ 'afs_malware' ][ 'notification_target_ids' ]
		);
	}

	public function test_pending_to_malware_becomes_a_new_malware_alert() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$resultItemID = $this->seedFinding( $scanID, 'settled-malware.php', MalwareStatus::STATUS_UNKNOWN );
		$recordID = $this->malwareRecordID( $resultItemID );

		self::con()->db_con->malware->getQueryUpdater()->updateById( $recordID, [
			'malai_status' => MalwareStatus::STATUS_MALWARE,
		] );

		$entries = $this->buildEntries();
		$this->assertSame( [ $resultItemID ], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );
		$this->assertSame( 0, $this->notifiedAt( $resultItemID ) );
	}

	public function test_pending_to_definitive_clean_alerts_only_the_remaining_finding() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$resultItemID = $this->seedFinding(
			$scanID,
			'settled-clean.php',
			MalwareStatus::STATUS_UNKNOWN,
			[ 'is_checksumfail' => 1 ]
		);
		$recordID = $this->malwareRecordID( $resultItemID );
		self::con()->db_con->malware->getQueryUpdater()->updateById( $recordID, [
			'malai_status'         => MalwareStatus::STATUS_CLEAN,
			'last_malai_status_at' => Services::Request()->ts(),
		] );

		$this->assertSame( 1, ( new RetrieveMalwareMalaiStatus() )->reconcileActiveResults()[ 'reconciled' ] );
		$entries = $this->buildEntries();

		$this->assertSame( [], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );
		$this->assertSame( [ $resultItemID ], $entries[ 'afs_plugin' ][ 'notification_target_ids' ] );
		$this->assertSame( 0, $this->notifiedAt( $resultItemID ) );
	}

	public function test_scheduled_recheck_restores_the_malware_count_and_alert_when_a_prediction_changes() :void {
		self::con()->opts->optSet( 'scan_alert_malware', 'email' );
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$single = $this->seedFinding( $scanID, 'single.php', MalwareStatus::STATUS_PREDICTED_CLEAN );
		$mixed = $this->seedFinding( $scanID, 'mixed.php', MalwareStatus::STATUS_PREDICTED_FP, [ 'is_checksumfail' => 1 ] );
		$entries = $this->buildEntries();
		$this->assertSame( 0, $entries[ 'afs_malware' ][ 'count' ] );
		$this->assertSame( [ $mixed ], $entries[ 'afs_plugin' ][ 'notification_target_ids' ] );
		$generator = new ReportGenerator();
		$this->assertTrue( $generator->persistAlertNotifications( $this->buildAlertReport( $entries ) ) );
		$this->assertGreaterThan( 0, $this->notifiedAt( $mixed ) );

		$scans = self::con()->comps->scans;
		$this->assertSame( 0, $scans->getScanResultsCount()->countMalware() );
		foreach ( [ $single, $mixed ] as $id ) {
			self::con()->db_con->malware->getQueryUpdater()->updateById( $this->malwareRecordID( $id ), [
				'last_malai_status_at' => Services::Request()->ts() - \WEEK_IN_SECONDS - 1,
			] );
		}
		$recheck = $this->recheckReturning( MalwareStatus::STATUS_MALWARE );
		$recheck->reconcileActiveResults( RetrieveMalwareMalaiStatus::MODE_SCHEDULED );

		$this->assertSame( 2, $scans->getScanResultsCount()->countMalware() );
		$entries = $this->buildEntries();
		$this->assertEqualsCanonicalizing( [ $single, $mixed ], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );
		$this->assertTrue( $generator->persistAlertNotifications( $this->buildAlertReport( $entries ) ) );

		$recheck->reconcileActiveResults( RetrieveMalwareMalaiStatus::MODE_MANUAL );
		$this->assertSame( [], $this->buildEntries()[ 'afs_malware' ][ 'notification_target_ids' ] );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'predictionRefreshes' )]
	public function test_refresh_of_an_already_notified_plugin_file( string $status, string $context, string $preference, bool $expectAlert ) :void {
		self::con()->opts->optSet( 'scan_alert_malware', $preference );
		$id = $this->seedFinding(
			TestDataFactory::insertCompletedScan( 'afs' ), 'changed.php', MalwareStatus::STATUS_PREDICTED_CLEAN, [ 'is_checksumfail' => 1 ]
		);
		$this->assertTrue( ( new ReportGenerator() )->persistAlertNotifications( $this->buildAlertReport( $this->buildEntries() ) ) );
		$notifiedAt = $this->notifiedAt( $id );
		$this->assertGreaterThan( 0, $notifiedAt );

		$result = $this->recheckReturning( $status, $context )->reconcileActiveResults( RetrieveMalwareMalaiStatus::MODE_MANUAL );
		$this->assertSame( $context === 'lookup_failed', $result[ 'has_failures' ] );
		$this->assertSame( $expectAlert ? 0 : $notifiedAt, $this->notifiedAt( $id ) );
	}

	public static function predictionRefreshes() :array {
		return [
			'predicted malware' => [ MalwareStatus::STATUS_PREDICTED_MALWARE, '', 'email', true ],
			'failed lookup'     => [ MalwareStatus::STATUS_UNKNOWN, 'lookup_failed', 'email', false ],
			'alerts disabled'   => [ MalwareStatus::STATUS_MALWARE, '', 'disabled', false ],
		];
	}

	public function test_settled_positive_verdict_remains_notifiable() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$resultItemID = $this->seedFinding( $scanID, 'positive.php', MalwareStatus::STATUS_MALWARE );

		$entries = $this->buildEntries();
		$this->assertSame( 1, $entries[ 'afs_malware' ][ 'count' ] );
		$this->assertSame( [ $resultItemID ], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );
	}

	public function test_pending_verdict_does_not_block_when_malai_is_unavailable() :void {
		$this->enableCapabilities( false );
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$resultItemID = $this->seedFinding( $scanID, 'local-only.php', MalwareStatus::STATUS_UNKNOWN );

		$entries = $this->buildEntries();
		$this->assertSame( 1, $entries[ 'afs_malware' ][ 'count' ] );
		$this->assertSame( [ $resultItemID ], $entries[ 'afs_malware' ][ 'notification_target_ids' ] );
	}

	private function recheckReturning( string $status, string $context = '' ) :RetrieveMalwareMalaiStatus {
		$recheck = new class extends RetrieveMalwareMalaiStatus {
			public array $assessment;

			protected function queryAssessments( array $hashes ) :array {
				return \array_fill_keys( $hashes, $this->assessment );
			}
		};
		$recheck->assessment = [ 'status' => $status, 'context' => $context ];
		return $recheck;
	}

	private function enableCapabilities( bool $withMalai ) :void {
		$caps = [
			'scan_pluginsthemes_local',
			'scan_malware_local',
		];
		if ( $withMalai ) {
			$caps[] = 'scan_malware_malai';
		}
		$this->enablePremiumCapabilities( $caps );
	}

	private function seedFinding( int $scanID, string $file, string $status, array $extraMeta = [] ) :int {
		$path = 'wp-content/plugins/fixture/'.$file;
		$malwareRecordID = TestDataFactory::insertMalwareRecord( $path, $file, [
			'malai_status'         => $status,
			'last_malai_status_at' => Services::Request()->ts(),
		] );
		$tracked = TestDataFactory::insertAfsFileScanResultTracked( $scanID, $path, \array_merge( [
			'is_in_plugin'      => 1,
			'is_mal'            => 1,
			'malware_record_id' => $malwareRecordID,
			'ptg_slug'          => 'fixture/fixture.php',
		], $extraMeta ) );

		return $tracked[ 'result_item_id' ];
	}

	private function malwareRecordID( int $resultItemID ) :int {
		$record = self::con()->db_con->scan_result_item_meta->getQuerySelector()
			->filterByResultItemRef( $resultItemID )
			->filterByMetaKey( 'malware_record_id' )
			->first();
		$this->assertNotEmpty( $record );
		return (int)$record->meta_value;
	}

	private function notifiedAt( int $resultItemID ) :int {
		$record = self::con()->db_con->scan_result_items->getQuerySelector()->byId( $resultItemID );
		$this->assertNotEmpty( $record );
		return (int)$record->notified_at;
	}

	private function setCreatedAt( int $resultItemID, int $createdAt ) :void {
		$this->assertTrue( self::con()->db_con->scan_result_items->getQueryUpdater()->updateById(
			$resultItemID,
			[ 'created_at' => $createdAt ]
		) );
	}

	/**
	 * @phpstan-param array<string,ScanReportRow> $entries
	 */
	private function buildAlertReport( array $entries ) :ReportVO {
		$report = new ReportVO();
		$report->areas_data = [
			Constants::REPORT_AREA_SCANS => [
				'scan_results' => \array_values( $entries ),
			],
		];
		$report->alert_digest = ( new BuildAlertDigestContract() )->build( $report );
		return $report;
	}

	/**
	 * @phpstan-return array<string,ScanReportRow>
	 */
	private function buildEntries() :array {
		$report = new ReportVO();
		$report->type = Constants::REPORT_TYPE_ALERT;
		$report->areas = [
			Constants::REPORT_AREA_SCANS => [ 'scan_results' ],
		];
		$data = ( new BuildForScans( $report ) )->build();

		$entries = [];
		foreach ( $data[ 'scan_results' ] as $entry ) {
			$entries[ $entry[ 'slug' ] ] = $entry;
		}
		return $entries;
	}
}
