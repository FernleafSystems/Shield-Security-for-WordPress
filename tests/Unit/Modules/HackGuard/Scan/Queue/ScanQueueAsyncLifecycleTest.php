<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\HackGuard\Scan\Queue;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\Scans\Ops\Record as ScanRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\{
	ScansController,
	StartScansResult
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Controller\Afs as AfsController;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginDeactivate;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Queue\{
	CompleteQueue,
	Controller as QueueController,
	ProcessQueueItem,
	QueueInit,
	QueueItemVO,
	QueueItems,
	QueueMaintenance,
	QueueProcessor,
	QueueRecovery,
	QueueWatchdog,
	ReconcileQueue,
	RunState
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ErrorLogCapture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TempDirLifecycleTrait;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\HackGuard\Scan\Queue\Support\ScanQueueLifecycleHarness;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState
};
use FernleafSystems\Wordpress\Services\Core\Db;

class ScanQueueAsyncLifecycleTest extends BaseUnitTest {
	use TempDirLifecycleTrait;

	private array $servicesSnapshot = [];

	protected function setUp() :void {
		parent::setUp();
		$this->servicesSnapshot = ServicesState::snapshot();
	}

	protected function tearDown() :void {
		$this->cleanupTrackedTempDirs();
		ServicesState::restore( $this->servicesSnapshot );
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_wp_loaded_does_not_orchestrate_scan_queue_work_during_ordinary_requests() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$harness->insertScan( [
			'scan'   => 'afs',
			'status' => 'queued',
		] );
		$readyScanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'built',
			'ready_at'        => 1700000000,
			'last_process_at' => 1700000000,
		] );
		$harness->insertScanItem( $readyScanID, [ 'wpv-a' ] );
		$harness->sql->resetQueryLog();
		$harness->async->resetTransport();

		( new QueueController() )->onWpLoaded();

		$this->assertSame( [], $harness->sql->queryLog() );
		$this->assertSame( [], $harness->async->scheduled );
		$this->assertSame( [], $harness->async->remotePosts );
	}

	public function test_manual_start_creates_fresh_queued_rows_with_complete_producer_contract() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();

		$result = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs', 'apc', 'wpv' ] );

		$this->assertInstanceOf( StartScansResult::class, $result );
		$this->assertSame( [ 1, 2, 3 ], $result->getStartedScanIDs() );
		$this->assertCount( 3, $harness->scansDb->rawInserts );

		foreach ( $harness->scansDb->rawInserts as $rawInsert ) {
			$this->assertSame( 'queued', $rawInsert[ 'status' ] ?? null );
			$this->assertSame( 1700000000, $rawInsert[ 'created_at' ] ?? null );
			$this->assertSame( 0, $rawInsert[ 'started_at' ] ?? null );
			$this->assertSame( 0, $rawInsert[ 'last_process_at' ] ?? null );
			$this->assertSame( 0, $rawInsert[ 'ready_at' ] ?? null );
			$this->assertSame( 0, $rawInsert[ 'finished_at' ] ?? null );
			$this->assertSame( 'full', $rawInsert[ 'scope_type' ] ?? null );
			$this->assertSame( '', $rawInsert[ 'scope_key' ] ?? null );
			$this->assertSame( 'manual', $rawInsert[ 'run_trigger' ] ?? null );
			$this->assertSame( [], \json_decode( \base64_decode( (string)( $rawInsert[ 'meta' ] ?? '' ) ), true ) );
		}
		$this->assertSame( 0, $this->queryLogCount( $harness->sql->queryLog(), 'SELECT `id`, `scan`' ) );
		$this->assertFalse( $this->queryLogContains( $harness->sql->queryLog(), 'SELECT * FROM `scans` WHERE `id`' ) );
	}

	public function test_afs_asset_start_resumes_same_scope_stale_built_blocker_without_duplicate_row() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install( true );
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'scope_type'      => 'plugin',
			'scope_key'       => 'akismet/akismet.php',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ] );
		$harness->sql->resetQueryLog();
		$harness->async->resetTransport();

		$started = ( new LifecycleScansControllerTestDouble() )->startAfsAssetScan( 'plugin', ' akismet/akismet.php ' );

		$this->assertTrue( $started );
		$this->assertSame( [ $scanID ], $this->scanIDsForScope( $harness, 'afs', 'plugin', 'akismet/akismet.php' ) );
		$this->assertSame( 'built', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
		$this->assertArrayHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $scanID ) ) );
		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanq_cron' ) );
		$this->assertSingleRemoteAction( $harness, 'icwp_wpsf_shield_scanq' );
	}

	public function test_wpcli_asset_start_leaves_unrelated_queue_work_untouched() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install( true );
		$unrelatedID = $harness->insertScan( [
			'scan'       => 'wpv',
			'status'     => 'queued',
			'created_at' => 1699999900,
		] );
		$harness->async->resetTransport();

		$started = ( new LifecycleScansControllerTestDouble() )->startAfsAssetScan( 'plugin', 'root-plugin.php' );
		$assetID = $unrelatedID + 1;

		$this->assertTrue( $started );
		$this->assertSame( 'queued', $harness->scanRow( $unrelatedID )[ 'status' ] );
		$this->assertSame( 'queued', $harness->scanRow( $assetID )[ 'status' ] );
		$this->assertSame( 0, $harness->countScanItems( $unrelatedID ) );
		$this->assertSame( 0, $harness->countScanItems( $assetID ) );
		$this->assertSame( 'plugin', $harness->scanRow( $assetID )[ 'scope_type' ] );
		$this->assertSame( 'root-plugin.php', $harness->scanRow( $assetID )[ 'scope_key' ] );
		$this->assertSame( 'asset_change', $harness->scanRow( $assetID )[ 'run_trigger' ] );
		$this->assertSingleRemoteAction( $harness, 'icwp_wpsf_shield_scanqbuild' );
		$this->assertTrue( $harness->async->hasScheduledHook( ( new QueueWatchdog() )->hook() ) );
	}

	public function test_wpcli_asset_scan_completes_through_normal_queue_workers() :void {
		$harness = ( new ScanQueueLifecycleHarness( 1700000000, [
			'afs' => [ \base64_encode( '0' ) ],
		] ) )
			->install( true )
			->installAfsWorkerEnvironment( $this->createTrackedTempDir( 'shield-scan-queue-afs-' ) );
		$this->assertTrue( ( new LifecycleScansControllerTestDouble() )->startAfsAssetScan( 'plugin', 'root-plugin.php' ) );
		$assetID = 1;

		$harness->builder()->handle_cron_healthcheck();
		$this->assertSame( 'built', $harness->scanRow( $assetID )[ 'status' ] );
		$this->assertSame( 1, $harness->countScanItems( $assetID ) );
		$this->assertSame( 0, (int)$harness->scanItemRow( 1 )[ 'started_at' ] );

		$harness->processor()->handle_cron_healthcheck();
		$scan = $harness->scanRow( $assetID );
		$this->assertSame( 'completed', $scan[ 'status' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'started_at' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'last_process_at' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 0, $harness->countScanItems( $assetID ) );
		$this->assertArrayNotHasKey( RunState::META_KEY_LAST_ERROR, $this->scanMeta( $scan ) );
		$this->assertSame( 1, $this->actionCount( $harness, 'shield/scan_queue_completed' ) );
	}

	public function test_afs_asset_start_replaces_same_scope_stale_building_blocker() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$oldScanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'building',
			'scope_type'      => 'plugin',
			'scope_key'       => 'akismet/akismet.php',
			'created_at'      => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$harness->sql->resetQueryLog();
		$harness->async->resetTransport();

		$started = ( new LifecycleScansControllerTestDouble() )->startAfsAssetScan( 'plugin', 'akismet/akismet.php' );

		$this->assertTrue( $started );
		$this->assertSame(
			[ $oldScanID, $oldScanID + 1 ],
			$this->scanIDsForScope( $harness, 'afs', 'plugin', 'akismet/akismet.php' )
		);
		$this->assertSame( 'failed', $harness->scanRow( $oldScanID )[ 'status' ] );
		$this->assertSame( ReconcileQueue::MESSAGE_TIMED_OUT, $this->scanMeta( $harness->scanRow( $oldScanID ) )[ RunState::META_KEY_LAST_ERROR ] ?? '' );
		$this->assertSame( 'queued', $harness->scanRow( $oldScanID + 1 )[ 'status' ] );
		$this->assertSame( 'asset_change', $harness->scanRow( $oldScanID + 1 )[ 'run_trigger' ] );
	}

	public function test_afs_asset_start_fresh_same_scope_duplicate_returns_false_without_recovery_or_replacement() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'scope_type'      => 'plugin',
			'scope_key'       => 'akismet/akismet.php',
			'ready_at'        => 1699999950,
			'last_process_at' => 1699999950,
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ] );
		$harness->sql->resetQueryLog();
		$harness->async->resetTransport();

		$started = ( new LifecycleScansControllerTestDouble() )->startAfsAssetScan( 'plugin', 'akismet/akismet.php' );
		$queries = $harness->sql->queryLog();

		$this->assertFalse( $started );
		$this->assertSame( [ $scanID ], $this->scanIDsForScope( $harness, 'afs', 'plugin', 'akismet/akismet.php' ) );
		$this->assertSame( 'built', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
		$this->assertSame( [], $this->scanMeta( $harness->scanRow( $scanID ) ) );
		$this->assertFalse( $this->queryLogContains( $queries, 'FROM `scan_items`' ) );
		$this->assertFalse( $this->queryLogContains( $queries, 'UPDATE `scans` SET' ) );
		$this->assertSame( [], $harness->async->remotePosts );
		$this->assertSame( [], $harness->async->scheduled );
	}

	public function test_afs_asset_start_ignores_different_scope_stale_blocker() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$otherScanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'scope_type'      => 'plugin',
			'scope_key'       => 'wordfence/wordfence.php',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$harness->insertScanItem( $otherScanID, [ 'afs-other' ] );
		$harness->sql->resetQueryLog();
		$harness->async->resetTransport();

		$started = ( new LifecycleScansControllerTestDouble() )->startAfsAssetScan( 'plugin', 'akismet/akismet.php' );
		$queries = $harness->sql->queryLog();

		$this->assertTrue( $started );
		$this->assertSame( [ $otherScanID ], $this->scanIDsForScope( $harness, 'afs', 'plugin', 'wordfence/wordfence.php' ) );
		$this->assertSame( [ $otherScanID + 1 ], $this->scanIDsForScope( $harness, 'afs', 'plugin', 'akismet/akismet.php' ) );
		$this->assertSame( 'built', $harness->scanRow( $otherScanID )[ 'status' ] );
		$this->assertArrayNotHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $otherScanID ) ) );
		$this->assertSame( 'queued', $harness->scanRow( $otherScanID + 1 )[ 'status' ] );
		$this->assertSame( 'asset_change', $harness->scanRow( $otherScanID + 1 )[ 'run_trigger' ] );
		$this->assertFalse( $this->queryLogContains( $queries, 'FROM `scan_items`' ) );
	}

	public function test_start_new_scans_recovers_stale_queued_blocker_without_duplicate_row() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'       => 'afs',
			'status'     => 'queued',
			'created_at' => 1699999000,
		] );
		$harness->async->resetTransport();

		$result = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs' ] );

		$this->assertFalse( $result->hasFailures(), 'Recoverable stale queued blockers should not be surfaced as hard start failures.' );
		$this->assertSame( [ $scanID ], $this->scanIDsForSlug( $harness, 'afs' ) );
		$this->assertSame( 'queued', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSingleRemoteAction( $harness, 'icwp_wpsf_shield_scanqbuild' );
		$this->assertTrue( $harness->async->hasScheduledHook( ( new QueueWatchdog() )->hook() ) );
	}

	public function test_start_new_scans_probes_non_stale_duplicate_once_without_recovery_or_item_queries() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'ready_at'        => 1699999950,
			'last_process_at' => 1699999950,
		] );
		$harness->insertScanItem( $scanID, [ 'afs-a' ] );
		$harness->sql->resetQueryLog();
		$harness->async->resetTransport();

		$result = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs' ] );
		$queries = $harness->sql->queryLog();

		$this->assertSame( [ $scanID ], $result->getStartedScanIDs() );
		$this->assertSame( [], $result->getFailures() );
		$this->assertSame( 1, $this->queryLogCount( $queries, 'SELECT `id` FROM `scans`' ) );
		$this->assertSame( 1, $this->queryLogCount( $queries, 'SELECT `id`, `scan`' ) );
		$this->assertFalse( $this->queryLogContains( $queries, 'FROM `scan_items`' ) );
		$this->assertOnlyQueueWatchdogScheduledWithoutBuilderDispatch( $harness );
		$this->assertSame( [ $scanID ], $this->scanIDsForSlug( $harness, 'afs' ) );
	}

	public function test_start_new_scans_fails_stale_building_blocker_then_creates_replacement_scan() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$oldScanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'building',
			'created_at'      => 1699999000,
			'last_process_at' => 1699999000,
		] );

		$result = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs' ] );

		$this->assertSame( [ $oldScanID, $oldScanID + 1 ], $this->scanIDsForSlug( $harness, 'afs' ) );
		$this->assertSame( [ $oldScanID + 1 ], $result->getStartedScanIDs() );
		$this->assertSame( 'failed', $harness->scanRow( $oldScanID )[ 'status' ] );
		$this->assertSame( 'queued', $harness->scanRow( $oldScanID + 1 )[ 'status' ] );
		$this->assertSame( ReconcileQueue::MESSAGE_TIMED_OUT, $this->scanMeta( $harness->scanRow( $oldScanID ) )[ RunState::META_KEY_LAST_ERROR ] ?? '' );
	}

	public function test_start_new_scans_recovers_stale_built_blocker_without_duplicate_row() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ] );
		$harness->async->resetTransport();

		$result = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs' ] );

		$this->assertFalse( $result->hasFailures(), 'Recoverable stale built blockers should resume instead of returning already_exists.' );
		$this->assertSame( [ $scanID ], $this->scanIDsForSlug( $harness, 'afs' ) );
		$this->assertSame( 'built', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
		$this->assertArrayHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $scanID ) ) );
		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanq_cron' ) );
	}

	public function test_start_new_scans_resets_stale_running_claimed_item_under_attempt_limit_without_duplicate_row() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ], 1699999000, 0, QueueRecovery::MAX_ITEM_ATTEMPTS - 1 );
		$harness->async->resetTransport();

		$result = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs' ] );

		$this->assertFalse( $result->hasFailures(), 'Recoverable stale claimed items should be reset through central start.' );
		$this->assertSame( [ $scanID ], $this->scanIDsForSlug( $harness, 'afs' ) );
		$this->assertSame( 'running', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
		$this->assertSame( QueueRecovery::MAX_ITEM_ATTEMPTS - 1, (int)$harness->scanItemRow( $itemID )[ 'attempts' ] );
		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanq_cron' ) );
	}

	public function test_start_new_scans_fails_exhausted_stale_running_scan_then_creates_replacement_scan() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$oldScanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$harness->insertScanItem( $oldScanID, [ 'afs-a' ], 1699999000, 0, QueueRecovery::MAX_ITEM_ATTEMPTS );

		$result = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs' ] );

		$this->assertSame( [ $oldScanID, $oldScanID + 1 ], $this->scanIDsForSlug( $harness, 'afs' ) );
		$this->assertSame( [ $oldScanID + 1 ], $result->getStartedScanIDs() );
		$this->assertSame( 'failed', $harness->scanRow( $oldScanID )[ 'status' ] );
		$this->assertSame( 0, $harness->countScanItems( $oldScanID ) );
		$this->assertSame( 'queued', $harness->scanRow( $oldScanID + 1 )[ 'status' ] );
	}

	public function test_start_new_scans_handles_fresh_and_stale_blockers_in_same_request() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$staleScanID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'built',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$harness->insertScanItem( $staleScanID, [ 'apc-a' ] );
		$harness->sql->resetQueryLog();

		$result = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs', 'apc' ] );
		$queries = $harness->sql->queryLog();

		$this->assertSame( [ 'afs', 'apc' ], $result->getStartedSlugs() );
		$this->assertContains( $staleScanID, $result->getStartedScanIDs() );
		$this->assertFalse( $result->hasFailures(), 'A mixed fresh/stale start should not report recoverable stale blockers as hard failures.' );
		$this->assertSame( [ $staleScanID ], $this->scanIDsForSlug( $harness, 'apc' ) );
		$this->assertArrayHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $staleScanID ) ) );
		$this->assertSame( 1, $this->queryLogCount( $queries, 'SELECT `id`, `scan`' ) );
		$this->assertTrue( $harness->async->hasScheduledHook( ( new QueueWatchdog() )->hook() ) );
		$this->assertSame( 1, $harness->async->scheduledHookAttempts( ( new QueueWatchdog() )->hook() ) );
	}

	public function test_repeated_start_after_recoverable_intervention_is_throttled_inside_stale_window() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$harness->insertScanItem( $scanID, [ 'afs-a' ] );

		$firstResult = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs' ] );
		$this->assertSame( [ 'afs' ], $firstResult->getStartedSlugs() );
		$this->assertSame( 1700000000, (int)$harness->scanRow( $scanID )[ 'last_process_at' ] );

		$harness->sql->resetQueryLog();
		$harness->async->resetTransport();

		$secondResult = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs' ] );
		$queries = $harness->sql->queryLog();

		$this->assertSame( [ $scanID ], $secondResult->getStartedScanIDs() );
		$this->assertSame( [], $secondResult->getFailures() );
		$this->assertSame( 1, $this->queryLogCount( $queries, 'SELECT `id` FROM `scans`' ) );
		$this->assertSame( 1, $this->queryLogCount( $queries, 'SELECT `id`, `scan`' ) );
		$this->assertFalse( $this->queryLogContains( $queries, 'FROM `scan_items`' ) );
		$this->assertOnlyQueueWatchdogScheduledWithoutBuilderDispatch( $harness );
	}

	public function test_repeated_start_after_exhausted_prior_release_rows_does_not_remain_all_already_exists_forever() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		foreach ( [ 'afs', 'apc', 'wpv' ] as $slug ) {
			$scanID = $harness->insertScan( [
				'scan'            => $slug,
				'status'          => 'running',
				'ready_at'        => 1699999000,
				'last_process_at' => 1699999000,
				'started_at'      => 1699999000,
			] );
			$harness->insertScanItem( $scanID, [ $slug.'-a' ], 1699999000, 0, QueueRecovery::MAX_ITEM_ATTEMPTS );
		}

		$firstResult = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs', 'apc', 'wpv' ] );
		$secondResult = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs', 'apc', 'wpv' ] );

		$this->assertNotSame(
			[
				StartScansResult::REASON_ALREADY_EXISTS,
				StartScansResult::REASON_ALREADY_EXISTS,
				StartScansResult::REASON_ALREADY_EXISTS,
			],
			\array_column( $firstResult->getFailures(), 'reason' )
		);
		$startedSlugs = \array_values( \array_unique( \array_merge(
			$firstResult->getStartedSlugs(),
			$secondResult->getStartedSlugs()
		) ) );
		\sort( $startedSlugs );
		$this->assertSame( [ 'afs', 'apc', 'wpv' ], $startedSlugs );
		foreach ( [ 'afs', 'apc', 'wpv' ] as $slug ) {
			$rows = $this->scanRowsForSlug( $harness, $slug );
			$this->assertSame( 'failed', $rows[ 0 ][ 'status' ] );
			$this->assertSame( 'queued', $rows[ 1 ][ 'status' ] );
		}
	}

	public function test_queue_init_rejects_failed_or_finished_scan_rows() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'        => 'afs',
			'status'      => 'failed',
			'finished_at' => 1699999900,
		] );

		$this->assertFalse( ( new QueueInit() )->init( $scanID ) );

		$row = $harness->scanRow( $scanID );
		$this->assertSame( 'failed', $row[ 'status' ] );
		$this->assertSame( 1699999900, (int)$row[ 'finished_at' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
	}

	public function test_builder_healthcheck_builds_all_selected_manual_scans_and_does_not_stop_after_first_active_scan() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();

		( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs', 'apc', 'wpv' ] );

		$harness->builder()->handle_cron_healthcheck();

		$rowsByScan = [];
		foreach ( $harness->scanRows() as $row ) {
			$rowsByScan[ $row[ 'scan' ] ] = $row;
		}
		$this->assertSame( [ 'afs', 'apc', 'wpv' ], \array_keys( $rowsByScan ) );
		foreach ( [ 'afs', 'apc', 'wpv' ] as $slug ) {
			$this->assertSame( 'built', $rowsByScan[ $slug ][ 'status' ], $slug.' should be built' );
			$this->assertSame( 0, (int)$rowsByScan[ $slug ][ 'finished_at' ], $slug.' should remain unfinished' );
			$this->assertGreaterThan( 0, $harness->countScanItems( (int)$rowsByScan[ $slug ][ 'id' ] ), $slug.' should have queue items' );
		}
		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanq_cron' ) );
	}

	public function test_builder_output_is_visible_to_processor_queue_selection() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs', 'apc', 'wpv' ] );
		$harness->builder()->handle_cron_healthcheck();

		$item = ( new QueueItems() )->next();

		$this->assertSame( 'afs', $item->scan );
		$this->assertSame( 1, $item->scan_id );
		$this->assertSame( 1, $item->qitem_id );
		$this->assertSame( 'full', $item->scope_type );
		$this->assertSame( '', $item->scope_key );
		$this->assertSame( 'manual', $item->run_trigger );
		$this->assertSame( 0, $item->scan_started_at );
	}

	public function test_builder_failure_marks_scan_failed_and_removes_active_blocker() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install()
													   ->failBuildFor( 'afs' );
		$scanID = $harness->insertScan( [
			'scan'   => 'afs',
			'status' => 'queued',
		] );

		$log = $this->captureLog( [ $harness->builder(), 'handle_cron_healthcheck' ] );

		$this->assertStringContainsString( 'exception=RuntimeException', $log );
		$this->assertStringContainsString( 'origin=ScanQueueLifecycleHarness.php:', $log );
		$scan = $harness->scanRow( $scanID );
		$meta = $this->scanMeta( $scan );
		$this->assertSame( 'failed', $scan[ 'status' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
		$this->assertArrayHasKey( RunState::META_KEY_LAST_ERROR, $meta );
		$this->assertStringStartsWith( 'Scan queue build failed:', $meta[ RunState::META_KEY_LAST_ERROR ] );
	}

	public function test_builder_dispatch_fallback_schedules_builder_cron_when_async_post_fails() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$harness->insertScan( [
			'scan'   => 'afs',
			'status' => 'queued',
		] );
		$harness->async->remotePostResponse = false;
		$harness->async->resetTransport();

		$result = $harness->builder()->dispatch();

		$this->assertFalse( $result );
		$this->assertSame( 1, \count( $harness->async->remotePosts ) );
		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanqbuild_cron' ) );
		$this->assertSame( 1, $harness->async->scheduledHookAttempts( 'icwp_wpsf_shield_scanqbuild_cron' ) );
	}

	public function test_dispatch_reports_transport_errors_without_logging_request_data() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$error = new \WP_Error( 'http_request_not_executed', "Blocked request to\nhttps://example.test/wp-admin/admin-ajax.php?nonce=unit-nonce", [ 'secret' => 'private-data' ] );
		$harness->async->remotePostResponse = $error;
		$log = $this->captureLog( function () use ( $harness, $error ) :void {
			$this->assertSame( $error, $harness->builder()->dispatch() );
			$this->assertSame( $error, $harness->processor()->dispatch() );
		} );

		$this->assertStringContainsString( 'action=icwp_wpsf_shield_scanqbuild', $log );
		$this->assertStringContainsString( 'action=icwp_wpsf_shield_scanq;', $log );
		$this->assertSame( 2, \substr_count( $log, 'http_request_not_executed' ) );
		$this->assertSame( 2, \substr_count( $log, 'Blocked request to [URL]' ) );
		$this->assertStringNotContainsString( 'private-data', $log );
		$this->assertStringNotContainsString( 'unit-nonce', $log );
	}

	public function test_dispatch_returns_original_error_even_when_reading_diagnostics_throws() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$error = new class extends \WP_Error {
			public function get_error_message( $code = '' ) :string {
				throw new \Error( 'Unable to read error details' );
			}
		};
		$harness->async->remotePostResponse = $error;

		$this->assertSame( $error, $harness->processor()->dispatch() );
		$this->assertCount( 1, $harness->async->remotePosts );
	}

	public function test_queue_init_persists_built_state() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'   => 'afs',
			'status' => 'queued',
		] );
		$harness->sql->resetQueryLog();

		$this->assertTrue( ( new QueueInit() )->init( $scanID ) );

		$this->assertSame( 'built', $harness->scanRow( $scanID )[ 'status' ] );
	}

	public function test_processor_healthcheck_completes_ready_queue_work() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'built',
			'ready_at'        => 1700000000,
			'last_process_at' => 1700000000,
		] );
		$itemID = $harness->insertScanItem( $scanID, [] );
		$harness->sql->resetQueryLog();

		$harness->processor()->handle_cron_healthcheck();

		$this->assertSame( 'completed', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 1700000000, (int)$harness->scanRow( $scanID )[ 'finished_at' ] );
		$this->assertSame( [], $harness->scanItemRow( $itemID ) );
		$this->assertSame( 1, $this->queryLogCount( $harness->sql->queryLog(), 'UPDATE `scan_items` SET `finished_at`' ) );
	}

	public function test_processor_attempts_idempotent_completion_for_non_final_queue_item() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'built',
			'ready_at'        => 1700000000,
			'last_process_at' => 1700000000,
		] );
		$harness->insertScanItem( $scanID, [] );
		$harness->insertScanItem( $scanID, [] );
		$harness->sql->resetQueryLog();

		( new ProcessQueueItem() )->run( ( new QueueItems() )->next() );

		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'running', $scan[ 'status' ] );
		$this->assertSame( 0, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 2, $harness->countScanItems( $scanID ) );
		$this->assertTrue( $this->queryLogContains( $harness->sql->queryLog(), "`status`='completed'" ) );
	}

	public function test_successful_item_finish_clears_matching_queue_exception_after_finish_write() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'built',
			'ready_at'        => 1700000000,
			'last_process_at' => 1700000000,
		] );
		$itemID = $harness->insertScanItem( $scanID, [] );
		$diagnostic = \sprintf(
			'Queue item exception: scan=wpv qitem_id=%d attempt=1 exception=RuntimeException message=previous hard death',
			$itemID
		);
		$harness->sql->updateRowById( 'scans', $scanID, [
			'meta' => $this->encodedScanMeta( [ RunState::META_KEY_LAST_ERROR => $diagnostic ] ),
		] );
		( new ProcessQueueItem() )->run( ( new QueueItems() )->next() );

		$this->assertSame( 1700000000, (int)$harness->scanItemRow( $itemID )[ 'finished_at' ] );
		$this->assertArrayNotHasKey(
			RunState::META_KEY_LAST_ERROR,
			$this->scanMeta( $harness->scanRow( $scanID ) )
		);
	}

	public function test_finished_item_does_not_clear_other_item_exception_with_decoy_id_in_message() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'built',
			'ready_at'        => 1700000000,
			'last_process_at' => 1700000000,
		] );
		$finishedItemID = $harness->insertScanItem( $scanID, [] );
		$otherItemID = $harness->insertScanItem( $scanID, [] );
		$diagnostic = \sprintf(
			'Queue item exception: scan=wpv qitem_id=%d attempt=1 exception=RuntimeException message=earlier item qitem_id=%d also failed',
			$otherItemID,
			$finishedItemID
		);
		$harness->sql->updateRowById( 'scans', $scanID, [
			'meta' => $this->encodedScanMeta( [ RunState::META_KEY_LAST_ERROR => $diagnostic ] ),
		] );

		( new ProcessQueueItem() )->run( ( new QueueItems() )->next() );

		$this->assertSame(
			$diagnostic,
			$this->scanMeta( $harness->scanRow( $scanID ) )[ RunState::META_KEY_LAST_ERROR ] ?? null
		);
	}

	public function test_failed_item_finish_write_leaves_queue_exception_untouched() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'built',
			'ready_at'        => 1700000000,
			'last_process_at' => 1700000000,
		] );
		$itemID = $harness->insertScanItem( $scanID, [] );
		$diagnostic = \sprintf(
			'Queue item exception: scan=wpv qitem_id=%d attempt=1 exception=RuntimeException message=previous hard death',
			$itemID
		);
		$harness->sql->updateRowById( 'scans', $scanID, [
			'meta' => $this->encodedScanMeta( [ RunState::META_KEY_LAST_ERROR => $diagnostic ] ),
		] );
		$scanItemsDb = $harness->scanItemsDb;
		$harness->controller->db_con->scan_items = new class( $scanItemsDb ) {
			private object $inner;

			public function __construct( object $inner ) {
				$this->inner = $inner;
			}

			public function getTable() :string {
				return $this->inner->getTable();
			}

			public function getQueryUpdater() :object {
				return new class {
					public function updateById( int $id, array $data ) :bool {
						unset( $id, $data );
						return false;
					}
				};
			}
		};

		$log = $this->captureLog( static function () :void {
			( new ProcessQueueItem() )->run( ( new QueueItems() )->next() );
		} );

		$this->assertStringContainsString( 'finished_at update unconfirmed', $log );
		$this->assertStringContainsString( 'qitem_id='.$itemID, $log );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'finished_at' ] );
		$this->assertSame(
			$diagnostic,
			$this->scanMeta( $harness->scanRow( $scanID ) )[ RunState::META_KEY_LAST_ERROR ] ?? null
		);
	}

	public function test_finished_item_cleanup_rejects_noncanonical_exception_item_ids() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$overflowID = (string)\PHP_INT_MAX.'0';
		$diagnostics = [
			'Queue item exception: scan=afs qitem_id=0 attempt=1 exception=RuntimeException message=zero',
			'Queue item exception: scan=afs qitem_id=012 attempt=1 exception=RuntimeException message=leading zero',
			'Queue item exception: scan=afs qitem_id='.$overflowID.' attempt=1 exception=RuntimeException message=overflow',
			'Queue item exception: qitem_id=12 scan=afs attempt=1 exception=RuntimeException message=wrong field order',
			'Queue item exception: scan=afs attempt=1 exception=RuntimeException message=decoy qitem_id=12',
		];

		foreach ( $diagnostics as $diagnostic ) {
			$scanID = $harness->insertScan( [
				'scan' => 'afs',
				'meta' => $this->encodedScanMeta( [ RunState::META_KEY_LAST_ERROR => $diagnostic ] ),
			] );
			$item = ( new QueueItemVO() )->applyFromArray( [
				'scan_id'  => $scanID,
				'qitem_id' => 12,
			] );

			( new RunState() )->clearQueueItemExceptionForFinishedItem( $item );

			$this->assertSame(
				$diagnostic,
				$this->scanMeta( $harness->scanRow( $scanID ) )[ RunState::META_KEY_LAST_ERROR ] ?? null
			);
		}
	}

	public function test_complete_queue_completes_active_scan_with_finished_items_before_deleting_queue_rows() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'ready_at'        => 1700000000,
			'last_process_at' => 1700000000,
			'started_at'      => 1700000000,
		] );
		$harness->insertScanItem( $scanID, [ 'wpv-a' ], 0, 1700000000 );
		$harness->sql->resetQueryLog();

		( new CompleteQueue() )->complete();

		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'completed', $scan[ 'status' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
		$this->assertArrayNotHasKey( RunState::META_KEY_LAST_ERROR, $this->scanMeta( $scan ) );
	}

	public function test_complete_queue_fails_ready_scan_without_queue_rows_immediately() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'ready_at'        => 1700000000,
			'last_process_at' => 1700000000,
			'started_at'      => 1700000000,
		] );

		( new CompleteQueue() )->complete();

		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'failed', $scan[ 'status' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
		$this->assertArrayHasKey( RunState::META_KEY_LAST_ERROR, $this->scanMeta( $scan ) );
	}

	public function test_complete_queue_fires_completed_action_when_no_active_scans_remain() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();

		( new CompleteQueue() )->complete();

		$this->assertTrue( $this->actionWasFired( $harness, 'shield/scan_queue_completed' ) );
	}

	public function test_processor_expired_cleanup_recovers_built_work_with_items_instead_of_failing_it() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ], 1699999000 );

		( new QueueProcessor() )->handleExpiredItems();

		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'built', $scan[ 'status' ] );
		$this->assertSame( 0, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 1, $harness->countScanItems( $scanID ) );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
		$this->assertArrayNotHasKey( RunState::META_KEY_LAST_ERROR, $this->scanMeta( $scan ) );
		$this->assertTrue( $harness->async->hasScheduledHook( ( new QueueWatchdog() )->hook() ) );
	}

	public function test_watchdog_leaves_fresh_running_scan_untouched() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999900,
			'last_process_at' => 1699999950,
			'started_at'      => 1699999900,
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ], 1699999900 );
		$harness->sql->resetQueryLog();

		( new QueueWatchdog() )->run();

		$this->assertSame( 'running', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 1699999950, (int)$harness->scanRow( $scanID )[ 'last_process_at' ] );
		$this->assertSame( 1699999900, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
		$this->assertFalse( $this->queryLogContains( $harness->sql->queryLog(), 'UPDATE `scan_items` SET `started_at`=0' ) );
	}

	public function test_watchdog_keeps_fresh_queued_scan_and_dispatches_builder_once() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'       => 'afs',
			'status'     => 'queued',
			'created_at' => 1699999950,
		] );
		$scanBefore = $harness->scanRow( $scanID );
		$harness->async->resetTransport();

		( new QueueWatchdog() )->run();

		$this->assertSame( $scanBefore, $harness->scanRow( $scanID ) );
		$this->assertSingleRemoteAction( $harness, 'icwp_wpsf_shield_scanqbuild' );
		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanqbuild_cron' ) );
		$this->assertSame( 1, $harness->async->scheduledHookAttempts( 'icwp_wpsf_shield_scanqbuild_cron' ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'scheduledWatchdogCronProvider' )]
	public function test_scheduled_watchdog_finalizes_last_active_terminal_scan( bool $isCron ) :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$harness->controller->opts->optSet( 'is_scan_cron', $isCron );
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'ready_at'        => 1699999950,
			'last_process_at' => 1699999950,
			'started_at'      => 1699999950,
		] );
		$harness->insertScanItem( $scanID, [ 'wpv-a' ], 0, 1699999990 );
		$watchdog = new QueueWatchdog();

		$watchdog->runScheduled();

		$this->assertSame( 'completed', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
		$this->assertSame( 1, $this->actionCount( $harness, 'shield/scan_queue_completed' ) );
		$this->assertSame(
			$isCron,
			$harness->async->hasScheduledHook( $harness->controller->prefix( ScansController::HOOK_POST_SCAN ) )
		);
		$this->assertSame(
			!$isCron,
			$harness->async->hasScheduledHook( $harness->controller->prefix( ScansController::HOOK_POST_SCAN_MALAI ) )
		);
		$this->assertFalse( $harness->controller->opts->optGet( 'is_scan_cron' ) );
		$this->assertFalse( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	public static function scheduledWatchdogCronProvider() :array {
		return [
			'cron scan'   => [ true ],
			'manual scan' => [ false ],
		];
	}

	public function test_scheduled_watchdog_cleans_finished_rows_without_finalizing_while_active_work_remains() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$harness->controller->opts->optSet( 'is_scan_cron', true );
		$activeID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999950,
			'last_process_at' => 1699999950,
			'started_at'      => 1699999950,
		] );
		$activeItemID = $harness->insertScanItem( $activeID, [ 'afs-a' ], 1699999950 );
		$terminalID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'ready_at'        => 1699999950,
			'last_process_at' => 1699999950,
			'started_at'      => 1699999950,
		] );
		$harness->insertScanItem( $terminalID, [ 'wpv-a' ], 0, 1699999990 );
		$watchdog = new QueueWatchdog();

		$watchdog->runScheduled();

		$this->assertSame( 'running', $harness->scanRow( $activeID )[ 'status' ] );
		$this->assertSame( 1699999950, (int)$harness->scanRow( $activeID )[ 'last_process_at' ] );
		$this->assertSame( 1699999950, (int)$harness->scanItemRow( $activeItemID )[ 'started_at' ] );
		$this->assertSame( 'completed', $harness->scanRow( $terminalID )[ 'status' ] );
		$this->assertSame( 0, $harness->countScanItems( $terminalID ) );
		$this->assertSame( 0, $this->actionCount( $harness, 'shield/scan_queue_completed' ) );
		$this->assertFalse( $harness->async->hasScheduledHook( $harness->controller->prefix( ScansController::HOOK_POST_SCAN ) ) );
		$this->assertFalse( $harness->async->hasScheduledHook( $harness->controller->prefix( ScansController::HOOK_POST_SCAN_MALAI ) ) );
		$this->assertTrue( $harness->controller->opts->optGet( 'is_scan_cron' ) );
		$this->assertSame( [], $harness->async->remotePosts );
		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	public function test_empty_scheduled_watchdog_callback_has_no_completion_effects() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$harness->controller->opts->optSet( 'is_scan_cron', true );
		$scanID = $harness->insertScan( [
			'scan'        => 'wpv',
			'status'      => 'completed',
			'finished_at' => 1699999990,
		] );
		$harness->insertScanItem( $scanID, [ 'wpv-a' ], 0, 1699999990 );
		$scanBefore = $harness->scanRow( $scanID );
		$watchdog = new QueueWatchdog();
		$harness->sql->resetQueryLog();

		$watchdog->runScheduled();
		$queries = $harness->sql->queryLog();

		$this->assertCount( 2, $queries );
		$this->assertSame( $scanBefore, $harness->scanRow( $scanID ) );
		$this->assertSame( 1, $harness->countScanItems( $scanID ) );
		$this->assertSame( 0, $this->actionCount( $harness, 'shield/scan_queue_completed' ) );
		$this->assertFalse( $harness->async->hasScheduledHook( $harness->controller->prefix( ScansController::HOOK_POST_SCAN ) ) );
		$this->assertFalse( $harness->async->hasScheduledHook( $harness->controller->prefix( ScansController::HOOK_POST_SCAN_MALAI ) ) );
		$this->assertTrue( $harness->controller->opts->optGet( 'is_scan_cron' ) );
		$this->assertFalse( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	public function test_watchdog_leaves_fresh_building_scan_without_heartbeat_untouched() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'building',
			'created_at'      => 1699999950,
			'last_process_at' => 0,
		] );

		( new QueueWatchdog() )->run();

		$this->assertSame( 'building', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanRow( $scanID )[ 'finished_at' ] );
	}

	public function test_watchdog_leaves_old_building_scan_with_fresh_heartbeat_untouched() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'building',
			'created_at'      => 1699999000,
			'last_process_at' => 1699999950,
		] );

		( new QueueWatchdog() )->run();

		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'building', $scan[ 'status' ] );
		$this->assertSame( 0, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 1699999950, (int)$scan[ 'last_process_at' ] );
		$this->assertArrayNotHasKey( RunState::META_KEY_LAST_ERROR, $this->scanMeta( $scan ) );
	}

	public function test_watchdog_leaves_fresh_built_scan_untouched() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'ready_at'        => 1699999950,
			'last_process_at' => 1699999950,
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ] );
		$harness->async->resetTransport();

		( new QueueWatchdog() )->run();

		$this->assertSame( 'built', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
		$this->assertArrayNotHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $scanID ) ) );
		$this->assertSame( [], $harness->async->remotePosts );
		$this->assertSame( [], $harness->async->scheduled );
	}

	public function test_scheduled_watchdog_allows_two_stale_queued_builder_redispatches_then_fails() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'       => 'afs',
			'status'     => 'queued',
			'created_at' => 1699999000,
		] );
		$watchdog = new QueueWatchdog();
		$harness->async->resetTransport();

		$watchdog->runScheduled();

		$this->assertSame( 'queued', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 1, $this->scanMeta( $harness->scanRow( $scanID ) )[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
		$this->assertSingleRemoteAction( $harness, 'icwp_wpsf_shield_scanqbuild' );
		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );

		$harness->scansDb->getQueryUpdater()->updateById( $scanID, [
			'last_process_at' => 1699999000,
			'meta'            => $this->recoveryMeta( 1, 1699999000 ),
		] );
		$harness->async->resetTransport();
		$watchdog->runScheduled();

		$this->assertSame( 'queued', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 2, $this->scanMeta( $harness->scanRow( $scanID ) )[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
		$this->assertSingleRemoteAction( $harness, 'icwp_wpsf_shield_scanqbuild' );

		$harness->scansDb->getQueryUpdater()->updateById( $scanID, [
			'last_process_at' => 1699999000,
			'meta'            => $this->recoveryMeta( 2, 1699999000 ),
		] );
		$harness->async->resetTransport();
		$log = $this->captureLog( [ $watchdog, 'runScheduled' ] );

		$this->assertStringContainsString( 'stage=queued', $log );
		$this->assertStringContainsString( 'recorded_recoveries=2', $log );
		$this->assertStringContainsString( 'builder', $log );
		$this->assertSame( 'failed', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( [], $harness->async->remotePosts );
	}

	public function test_scheduled_queued_recovery_skips_builder_when_attempt_persistence_fails() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'queued',
			'created_at'      => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$watchdog = new QueueWatchdog();
		$harness->scansDb->failNextUpdate();
		$harness->async->resetTransport();

		$watchdog->runScheduled();

		$this->assertSame( 1699999000, (int)$harness->scanRow( $scanID )[ 'last_process_at' ] );
		$this->assertArrayNotHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $scanID ) ) );
		$this->assertSame( [], $harness->async->remotePosts );
		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	public function test_scheduled_queued_recovery_charges_only_oldest_stale_head() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$oldestID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'queued',
			'created_at'      => 1699998000,
			'last_process_at' => 1699999000,
		] );
		$youngerID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'queued',
			'created_at'      => 1699998100,
			'last_process_at' => 1699999000,
		] );
		$harness->async->resetTransport();

		( new QueueWatchdog() )->run();

		$this->assertSame( 1, $this->scanMeta( $harness->scanRow( $oldestID ) )[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
		$this->assertArrayNotHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $youngerID ) ) );
		$this->assertSingleRemoteAction( $harness, 'icwp_wpsf_shield_scanqbuild' );
	}

	public function test_scheduled_queued_recovery_does_not_charge_stale_younger_row_behind_fresh_head() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$freshHeadID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'queued',
			'created_at'      => 1699998000,
			'last_process_at' => 1699999990,
		] );
		$staleYoungerID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'queued',
			'created_at'      => 1699998100,
			'last_process_at' => 1699999000,
		] );
		$harness->async->resetTransport();

		( new QueueWatchdog() )->run();

		$this->assertArrayNotHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $freshHeadID ) ) );
		$this->assertArrayNotHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $staleYoungerID ) ) );
		$this->assertSingleRemoteAction( $harness, 'icwp_wpsf_shield_scanqbuild' );
	}

	public function test_ready_attempt_persistence_failure_skips_processor_but_not_independent_builder() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$readyID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'created_at'      => 1699998000,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$harness->insertScanItem( $readyID, [ 'afs-a' ] );
		$harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'queued',
			'created_at'      => 1699998100,
			'last_process_at' => 1699999990,
		] );
		$harness->sql->failNextConditionalScanMetaUpdate();
		$harness->async->resetTransport();

		( new QueueWatchdog() )->run();

		$this->assertArrayNotHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $readyID ) ) );
		$this->assertSingleRemoteAction( $harness, 'icwp_wpsf_shield_scanqbuild' );
	}

	public function test_failure_log_does_not_claim_a_status_change_when_the_write_fails() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'building',
			'last_process_at' => 1699999000,
		] );
		$harness->scansDb->failNextUpdate();
		$log = $this->captureLog( [ new QueueWatchdog(), 'run' ] );
		$this->assertSame( 'building', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertStringContainsString( 'failure update unconfirmed', $log );
		$this->assertStringContainsString( 'stage=building', $log );
		$this->assertStringNotContainsString( 'marked failed', $log );
	}

	public function test_watchdog_run_fails_stale_building_scan() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'building',
			'created_at'      => 1699998000,
			'last_process_at' => 1699999000,
		] );

		$log = $this->captureLog( [ new QueueWatchdog(), 'run' ] );

		$this->assertStringContainsString( 'scan_id='.$scanID, $log );
		$this->assertStringContainsString( 'scan=afs', $log );
		$this->assertStringContainsString( 'stage=building', $log );
		$this->assertStringContainsString( 'scope=full', $log );
		$this->assertStringContainsString( 'trigger=manual', $log );
		$this->assertStringContainsString( 'scan_age_s=2000', $log );
		$this->assertStringContainsString( 'since_last_activity_or_recovery_s=1000', $log );
		$this->assertStringContainsString( 'stale_after_s='.QueueWatchdog::STALE_AFTER, $log );
		$this->assertStringNotContainsString( 'recorded_recoveries', $log );
		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'failed', $scan[ 'status' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'finished_at' ] );
		$this->assertSame( ReconcileQueue::MESSAGE_TIMED_OUT, $this->scanMeta( $scan )[ RunState::META_KEY_LAST_ERROR ] ?? '' );
	}

	public function test_watchdog_run_fails_stale_building_scan_without_heartbeat_from_created_at() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'building',
			'created_at'      => 1699999000,
			'last_process_at' => 0,
		] );

		( new QueueWatchdog() )->run();

		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'failed', $scan[ 'status' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'finished_at' ] );
		$this->assertSame( ReconcileQueue::MESSAGE_TIMED_OUT, $this->scanMeta( $scan )[ RunState::META_KEY_LAST_ERROR ] ?? '' );
	}

	public function test_watchdog_run_resumes_stale_built_scan_with_unstarted_items() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ] );
		$harness->async->resetTransport();

		( new QueueWatchdog() )->run();

		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'built', $scan[ 'status' ] );
		$this->assertSame( 0, (int)$scan[ 'finished_at' ] );
		$this->assertArrayHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $scan ) );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
		$this->assertSingleRemoteAction( $harness, 'icwp_wpsf_shield_scanq' );
	}

	public function test_watchdog_run_completes_stale_ready_scan_when_all_items_finished() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$harness->insertScanItem( $scanID, [ 'wpv-a' ], 0, 1699999100 );

		( new QueueWatchdog() )->run();

		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'completed', $scan[ 'status' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'finished_at' ] );
	}

	public function test_watchdog_resets_only_one_stale_claimed_item_when_attempts_remain() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$claimedItemID = $harness->insertScanItem( $scanID, [ 'afs-a' ], 1699999000, 0, 1 );
		$otherItemID = $harness->insertScanItem( $scanID, [ 'afs-b' ], 0, 0, 0 );

		( new QueueWatchdog() )->run();

		$this->assertSame( 'running', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $claimedItemID )[ 'started_at' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $claimedItemID )[ 'finished_at' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $otherItemID )[ 'started_at' ] );
		$this->assertSame( 2, $harness->countScanItems( $scanID ) );
	}

	public function test_watchdog_resets_stale_claimed_item_with_zero_attempts_and_dispatches_processor() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ], 1699999000, 0, 0 );
		$harness->async->resetTransport();

		( new QueueWatchdog() )->run();

		$this->assertSame( 'running', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'attempts' ] );
		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanq_cron' ) );
	}

	public function test_watchdog_resets_all_stale_claimed_items_for_same_scan_in_one_pass() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$firstItemID = $harness->insertScanItem(
			$scanID,
			[ 'wp-simple-firewall/icwp-wpsf.php' ],
			1699999000,
			0,
			QueueRecovery::MAX_ITEM_ATTEMPTS - 1
		);
		$secondItemID = $harness->insertScanItem(
			$scanID,
			[ 'two-factor/two-factor.php' ],
			1699999000,
			0,
			QueueRecovery::MAX_ITEM_ATTEMPTS - 1
		);
		$harness->async->resetTransport();

		( new QueueWatchdog() )->run();

		$this->assertSame( 'running', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $firstItemID )[ 'started_at' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $secondItemID )[ 'started_at' ] );
		$this->assertSame( QueueRecovery::MAX_ITEM_ATTEMPTS - 1, (int)$harness->scanItemRow( $firstItemID )[ 'attempts' ] );
		$this->assertSame( QueueRecovery::MAX_ITEM_ATTEMPTS - 1, (int)$harness->scanItemRow( $secondItemID )[ 'attempts' ] );
		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanq_cron' ) );
	}

	public function test_recovered_scan_claims_remaining_items_before_later_scans_proceed() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$firstItemID = $harness->insertScanItem(
			$scanID,
			[ 'wp-simple-firewall/icwp-wpsf.php' ],
			1699999000,
			0,
			QueueRecovery::MAX_ITEM_ATTEMPTS - 1
		);
		$secondItemID = $harness->insertScanItem(
			$scanID,
			[ 'two-factor/two-factor.php' ],
			1699999000,
			0,
			QueueRecovery::MAX_ITEM_ATTEMPTS - 1
		);

		( new QueueWatchdog() )->run();
		$harness->sql->updateRowById( 'scan_items', $firstItemID, [
			'finished_at' => 1700000001,
		] );

		$laterScanID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'built',
			'created_at'      => 1699999100,
			'ready_at'        => 1699999100,
			'last_process_at' => 1699999100,
		] );
		$laterItemID = $harness->insertScanItem( $laterScanID, [ 'apc-common/plugin.php' ] );

		$item = ( new QueueItems() )->next();

		$this->assertSame( $scanID, $item->scan_id );
		$this->assertSame( $secondItemID, $item->qitem_id );
		$this->assertSame( 'wpv', $item->scan );
		$this->assertSame( 2, $item->attempts );
		$this->assertSame( 0, (int)$harness->scanItemRow( $laterItemID )[ 'started_at' ] );
	}

	public function test_watchdog_fails_scan_when_stale_claimed_item_exhausted_attempts() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$harness->insertScanItem( $scanID, [ 'afs-a' ], 1699999000, 0, QueueRecovery::MAX_ITEM_ATTEMPTS );

		( new QueueWatchdog() )->run();

		$this->assertSame( 'failed', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 1700000000, (int)$harness->scanRow( $scanID )[ 'finished_at' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
		$this->assertSame(
			ReconcileQueue::MESSAGE_TIMED_OUT,
			$this->scanMeta( $harness->scanRow( $scanID ) )[ RunState::META_KEY_LAST_ERROR ] ?? ''
		);
	}

	public function test_watchdog_fails_scan_when_later_stale_claimed_item_exhausted_attempts() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$harness->insertScanItem(
			$scanID,
			[ 'wp-simple-firewall/icwp-wpsf.php' ],
			1699999000,
			0,
			QueueRecovery::MAX_ITEM_ATTEMPTS - 1
		);
		$harness->insertScanItem(
			$scanID,
			[ 'two-factor/two-factor.php' ],
			1699999000,
			0,
			QueueRecovery::MAX_ITEM_ATTEMPTS
		);

		( new QueueWatchdog() )->run();

		$this->assertSame( 'failed', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 1700000000, (int)$harness->scanRow( $scanID )[ 'finished_at' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
		$this->assertSame(
			ReconcileQueue::MESSAGE_TIMED_OUT,
			$this->scanMeta( $harness->scanRow( $scanID ) )[ RunState::META_KEY_LAST_ERROR ] ?? ''
		);
	}

	public function test_watchdog_timeout_preserves_recorded_queue_item_exception() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$specificError = 'Queue item exception: scan=afs qitem_id=12 attempt=2 exception=RuntimeException message=original failure';
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
			'meta'            => $this->encodedScanMeta( [
				RunState::META_KEY_LAST_ERROR => $specificError,
			] ),
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ], 1699999000, 0, QueueRecovery::MAX_ITEM_ATTEMPTS );

		$log = $this->captureLog( [ new QueueWatchdog(), 'run' ] );

		$this->assertStringContainsString( 'qitem_id='.$itemID.';', $log );
		$this->assertStringContainsString( 'item_attempts='.QueueRecovery::MAX_ITEM_ATTEMPTS, $log );
		$this->assertStringContainsString( 'prior_scan_exception='.$specificError, $log );
		$this->assertStringNotContainsString( 'item_exception=', $log );
		$this->assertStringNotContainsString( 'afs-a', $log );
		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'failed', $scan[ 'status' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
		$this->assertSame( $specificError, $this->scanMeta( $scan )[ RunState::META_KEY_LAST_ERROR ] ?? '' );
	}

	public function test_watchdog_timeout_replaces_non_queue_item_error() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
			'meta'            => $this->encodedScanMeta( [
				RunState::META_KEY_LAST_ERROR => 'previous non-specific failure',
			] ),
		] );
		$harness->insertScanItem( $scanID, [ 'afs-a' ], 1699999000, 0, QueueRecovery::MAX_ITEM_ATTEMPTS );

		( new QueueWatchdog() )->run();

		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'failed', $scan[ 'status' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
		$this->assertSame( ReconcileQueue::MESSAGE_TIMED_OUT, $this->scanMeta( $scan )[ RunState::META_KEY_LAST_ERROR ] ?? '' );
	}

	public function test_result_insert_failure_retries_once_and_watchdog_fails_after_second_claim() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install()
			->failNextResultItemInsert();
		$scanID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'started_at'      => 1699999000,
			'last_process_at' => 1699999000,
			'meta'            => $this->encodedScanMeta( [ 'abandoned_limit' => 1 ] ),
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'akismet/akismet.php' ] );

		$item = ( new QueueItems() )->next();
		$this->assertSame( 1, $item->attempts );
		( new ProcessQueueItem() )->run( $item );

		$this->assertSame( 1, $harness->resultItemInsertFailureCount() );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'finished_at' ] );
		$firstDiagnostic = $this->scanMeta( $harness->scanRow( $scanID ) )[ RunState::META_KEY_LAST_ERROR ] ?? null;
		$this->assertIsString( $firstDiagnostic );
		$this->assertNotSame( '', $firstDiagnostic );

		$harness->sql->updateRowById( 'scans', $scanID, [ 'last_process_at' => 1699999000 ] );
		$watchdog = new QueueWatchdog();
		$this->assertTrue( $watchdog->recoverScanIfStale( $scanID ) );
		$retryItem = ( new QueueItems() )->next();
		$this->assertSame( 2, $retryItem->attempts );
		$this->assertSame( $firstDiagnostic, $retryItem->meta[ RunState::META_KEY_LAST_ERROR ] ?? null );

		$harness->failNextResultItemInsert();
		( new ProcessQueueItem() )->run( $retryItem );

		$this->assertSame( 2, $harness->resultItemInsertFailureCount() );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'finished_at' ] );
		$secondDiagnostic = $this->scanMeta( $harness->scanRow( $scanID ) )[ RunState::META_KEY_LAST_ERROR ] ?? null;
		$this->assertIsString( $secondDiagnostic );
		$this->assertNotSame( '', $secondDiagnostic );
		$this->assertNotSame( $firstDiagnostic, $secondDiagnostic );

		$harness->sql->updateRowById( 'scans', $scanID, [ 'last_process_at' => 1699999000 ] );
		$log = $this->captureLog( function () use ( $watchdog, $scanID ) :void {
			$this->assertTrue( $watchdog->recoverScanIfStale( $scanID ) );
		} );
		$this->assertStringContainsString( 'item_exception='.$secondDiagnostic, $log );
		$this->assertStringContainsString( 'reason=Queue item still unfinished after final attempt', $log );
		$this->assertStringNotContainsString( 'since_last_activity_or_recovery_s=', $log );

		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'failed', $scan[ 'status' ] );
		$this->assertSame( [], $harness->scanItemRow( $itemID ) );
		$this->assertSame( $secondDiagnostic, $this->scanMeta( $scan )[ RunState::META_KEY_LAST_ERROR ] ?? null );
	}

	public function test_watchdog_recovers_reported_dead_running_scan_shape_without_existing_cron() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a', 'afs-b' ] );
		$harness->async->resetTransport();

		$watchdog = new QueueWatchdog();
		$watchdog->runScheduled();

		$this->assertSame( 'running', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanRow( $scanID )[ 'finished_at' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	public function test_scheduled_watchdog_reconciles_all_eligible_stale_scans() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$buildingID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'building',
			'created_at'      => 1699998000,
			'last_process_at' => 1699999000,
		] );
		$runningID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'created_at'      => 1699998100,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$runningItemID = $harness->insertScanItem( $runningID, [ 'wpv-a' ], 1699999000, 0, 1 );

		( new QueueWatchdog() )->runScheduled();

		$this->assertSame( 'failed', $harness->scanRow( $buildingID )[ 'status' ] );
		$this->assertSame( 'running', $harness->scanRow( $runningID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $runningItemID )[ 'started_at' ] );
	}

	public function test_start_blocker_watchdog_runs_global_reconciliation_for_all_eligible_stale_scans() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$matchingID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'building',
			'scope_type'      => 'full',
			'scope_key'       => '',
			'created_at'      => 1699998000,
			'last_process_at' => 1699999000,
		] );
		$unrelatedID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'building',
			'scope_type'      => 'plugin',
			'scope_key'       => 'unrelated/plugin.php',
			'created_at'      => 1699998100,
			'last_process_at' => 1699999000,
		] );
		$freshID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'building',
			'created_at'      => 1699998200,
			'last_process_at' => 1699999990,
		] );
		$freshBefore = $harness->scanRow( $freshID );
		$watchdog = new QueueWatchdog();

		$blockers = $watchdog->runForStaleStartBlockers( [ 'afs' ], 'full', '' );

		$this->assertSame( [ 'afs' => $matchingID ], $blockers );
		$this->assertSame( 'failed', $harness->scanRow( $matchingID )[ 'status' ] );
		$this->assertSame( 'failed', $harness->scanRow( $unrelatedID )[ 'status' ] );
		$this->assertSame( $freshBefore, $harness->scanRow( $freshID ) );
		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	public function test_watchdog_preserves_stale_waiting_scans_behind_fresh_running_afs() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$createdAt = 1699999000;
		$afsID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'created_at'      => $createdAt,
			'ready_at'        => 1699999900,
			'started_at'      => 1699999900,
			'last_process_at' => 1699999950,
		] );
		$harness->insertScanItem( $afsID, [ 'afs-a' ], 1699999950, 0, 1 );
		$apcID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'built',
			'created_at'      => $createdAt,
			'ready_at'        => $createdAt,
			'last_process_at' => $createdAt,
			'meta'            => $this->recoveryMeta( 1, $createdAt ),
		] );
		$apcItemID = $harness->insertScanItem( $apcID, [ 'apc-a' ] );
		$wpvID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'built',
			'created_at'      => $createdAt,
			'ready_at'        => $createdAt,
			'last_process_at' => $createdAt,
			'meta'            => $this->recoveryMeta( 1, $createdAt ),
		] );
		$wpvItemID = $harness->insertScanItem( $wpvID, [ 'wpv-a' ] );

		( new QueueWatchdog() )->run();

		$this->assertSame( 'running', $harness->scanRow( $afsID )[ 'status' ] );
		foreach ( [ $apcID => $apcItemID, $wpvID => $wpvItemID ] as $scanID => $itemID ) {
			$scan = $harness->scanRow( $scanID );
			$meta = $this->scanMeta( $scan );
			$this->assertSame( 'built', $scan[ 'status' ] );
			$this->assertSame( 0, (int)$scan[ 'finished_at' ] );
			$this->assertSame( 1700000000, (int)$scan[ 'last_process_at' ] );
			$this->assertSame( 1, $harness->countScanItems( (int)$scanID ) );
			$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
			$this->assertSame( 1, $meta[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
			$this->assertSame( $createdAt, $meta[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'last_attempt_at' ] ?? null );
			$this->assertArrayNotHasKey( RunState::META_KEY_LAST_ERROR, $meta );
		}
	}

	public function test_watchdog_does_not_exhaust_waiting_scans_after_recovering_stale_afs_claim() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$afsID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999000,
			'started_at'      => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$afsItemID = $harness->insertScanItem( $afsID, [ 'afs-a' ], 1699999000, 0, QueueRecovery::MAX_ITEM_ATTEMPTS - 1 );
		$apcID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'built',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'meta'            => $this->recoveryMeta( 1, 1699999000 ),
		] );
		$apcItemID = $harness->insertScanItem( $apcID, [ 'apc-a' ] );
		$wpvID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'built',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'meta'            => $this->recoveryMeta( 1, 1699999000 ),
		] );
		$wpvItemID = $harness->insertScanItem( $wpvID, [ 'wpv-a' ] );

		( new QueueWatchdog() )->run();

		$this->assertSame( 'running', $harness->scanRow( $afsID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $afsItemID )[ 'started_at' ] );
		foreach ( [ $apcID => $apcItemID, $wpvID => $wpvItemID ] as $scanID => $itemID ) {
			$scan = $harness->scanRow( $scanID );
			$meta = $this->scanMeta( $scan );
			$this->assertSame( 'built', $scan[ 'status' ] );
			$this->assertSame( 0, (int)$scan[ 'finished_at' ] );
			$this->assertSame( 1, $harness->countScanItems( (int)$scanID ) );
			$this->assertSame( 0, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
			$this->assertSame( 1, $meta[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
			$this->assertArrayNotHasKey( RunState::META_KEY_LAST_ERROR, $meta );
		}
	}

	public function test_same_created_at_scans_are_blocked_by_queue_item_order_not_scan_id_order() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$createdAt = 1699999000;
		$apcID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'built',
			'created_at'      => $createdAt,
			'ready_at'        => $createdAt,
			'last_process_at' => $createdAt,
			'meta'            => $this->recoveryMeta( 1, $createdAt ),
		] );
		$afsID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'created_at'      => $createdAt,
			'ready_at'        => 1699999900,
			'started_at'      => 1699999900,
			'last_process_at' => 1699999950,
		] );
		$harness->insertScanItem( $afsID, [ 'afs-a' ], 1699999950, 0, 1 );
		$apcItemID = $harness->insertScanItem( $apcID, [ 'apc-a' ] );

		( new QueueWatchdog() )->run();

		$scan = $harness->scanRow( $apcID );
		$meta = $this->scanMeta( $scan );
		$this->assertGreaterThan( $apcID, $afsID );
		$this->assertSame( 'built', $scan[ 'status' ] );
		$this->assertSame( 0, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 1, $harness->countScanItems( $apcID ) );
		$this->assertSame( 0, (int)$harness->scanItemRow( $apcItemID )[ 'started_at' ] );
		$this->assertSame( 1, $meta[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
		$this->assertArrayNotHasKey( RunState::META_KEY_LAST_ERROR, $meta );
	}

	public function test_zero_created_at_scans_still_use_queue_item_order_for_blocking() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$apcID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'built',
			'created_at'      => 0,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'meta'            => $this->recoveryMeta( 1, 1699999000 ),
		] );
		$afsID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'created_at'      => 0,
			'ready_at'        => 1699999900,
			'started_at'      => 1699999900,
			'last_process_at' => 1699999950,
		] );
		$harness->insertScanItem( $afsID, [ 'afs-a' ], 1699999950, 0, 1 );
		$apcItemID = $harness->insertScanItem( $apcID, [ 'apc-a' ] );

		( new QueueWatchdog() )->run();

		$scan = $harness->scanRow( $apcID );
		$meta = $this->scanMeta( $scan );
		$this->assertSame( 'built', $scan[ 'status' ] );
		$this->assertSame( 0, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 1, $harness->countScanItems( $apcID ) );
		$this->assertSame( 0, (int)$harness->scanItemRow( $apcItemID )[ 'started_at' ] );
		$this->assertSame( 1, $meta[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
		$this->assertArrayNotHasKey( RunState::META_KEY_LAST_ERROR, $meta );
	}

	public function test_blocked_stale_scan_without_recovery_metadata_does_not_consume_resume_attempt() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$afsID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999900,
			'started_at'      => 1699999900,
			'last_process_at' => 1699999950,
		] );
		$harness->insertScanItem( $afsID, [ 'afs-a' ], 1699999950, 0, 1 );
		$apcID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'built',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$apcItemID = $harness->insertScanItem( $apcID, [ 'apc-a' ] );

		( new QueueWatchdog() )->run();

		$scan = $harness->scanRow( $apcID );
		$meta = $this->scanMeta( $scan );
		$this->assertSame( 'built', $scan[ 'status' ] );
		$this->assertSame( 0, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'last_process_at' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $apcItemID )[ 'started_at' ] );
		$this->assertArrayNotHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $meta );
		$this->assertArrayNotHasKey( RunState::META_KEY_LAST_ERROR, $meta );
	}

	public function test_start_new_scans_resumes_waiting_duplicate_without_timeout_or_replacement_row() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$afsID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999900,
			'started_at'      => 1699999900,
			'last_process_at' => 1699999950,
		] );
		$harness->insertScanItem( $afsID, [ 'afs-a' ], 1699999950, 0, 1 );
		$apcID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'built',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'meta'            => $this->recoveryMeta( 1, 1699999000 ),
		] );
		$harness->insertScanItem( $apcID, [ 'apc-a' ] );
		$harness->async->resetTransport();

		$result = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'apc' ] );

		$this->assertFalse( $result->hasFailures() );
		$this->assertSame( [ $apcID ], $result->getStartedScanIDs() );
		$this->assertSame( [ $apcID ], $this->scanIDsForSlug( $harness, 'apc' ) );
		$this->assertSame( 'built', $harness->scanRow( $apcID )[ 'status' ] );
		$this->assertSame( 0, (int)$harness->scanRow( $apcID )[ 'finished_at' ] );
		$this->assertArrayNotHasKey( RunState::META_KEY_LAST_ERROR, $this->scanMeta( $harness->scanRow( $apcID ) ) );
	}

	public function test_later_running_scan_does_not_protect_older_unblocked_stale_scan() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$apcID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'built',
			'created_at'      => 1699998000,
			'ready_at'        => 1699998000,
			'last_process_at' => 1699998000,
			'meta'            => $this->recoveryMeta( 1, 1699998000 ),
		] );
		$harness->insertScanItem( $apcID, [ 'apc-a' ] );
		$afsID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999900,
			'started_at'      => 1699999900,
			'last_process_at' => 1699999950,
		] );
		$harness->insertScanItem( $afsID, [ 'afs-a' ], 1699999950, 0, 1 );

		( new QueueWatchdog() )->run();

		$this->assertSame( 'built', $harness->scanRow( $apcID )[ 'status' ] );
		$this->assertSame( 2, $this->scanMeta( $harness->scanRow( $apcID ) )[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
		$harness->scansDb->getQueryUpdater()->updateById( $apcID, [
			'last_process_at' => 1699998000,
			'meta'            => $this->recoveryMeta( 2, 1699998000 ),
		] );
		( new QueueWatchdog() )->run();

		$this->assertSame( 'failed', $harness->scanRow( $apcID )[ 'status' ] );
		$this->assertSame( 0, $harness->countScanItems( $apcID ) );
		$this->assertSame( ReconcileQueue::MESSAGE_TIMED_OUT, $this->scanMeta( $harness->scanRow( $apcID ) )[ RunState::META_KEY_LAST_ERROR ] ?? '' );
	}

	public function test_exhausted_claimed_item_still_fails_even_when_other_active_work_exists() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$afsID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'created_at'      => 1699998000,
			'ready_at'        => 1699999900,
			'started_at'      => 1699999900,
			'last_process_at' => 1699999950,
		] );
		$harness->insertScanItem( $afsID, [ 'afs-a' ], 1699999950, 0, 1 );
		$apcID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'running',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999000,
			'started_at'      => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$harness->insertScanItem( $apcID, [ 'apc-a' ], 1699999000, 0, QueueRecovery::MAX_ITEM_ATTEMPTS );

		( new QueueWatchdog() )->run();

		$this->assertSame( 'failed', $harness->scanRow( $apcID )[ 'status' ] );
		$this->assertSame( 0, $harness->countScanItems( $apcID ) );
	}

	public function test_protected_waiting_scan_remains_selectable_after_blocker_completes() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$afsID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999900,
			'started_at'      => 1699999900,
			'last_process_at' => 1699999950,
		] );
		$afsItemID = $harness->insertScanItem( $afsID, [ 'afs-a' ], 1699999950, 0, 1 );
		$apcID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'built',
			'created_at'      => 1699999000,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'meta'            => $this->recoveryMeta( 1, 1699999000 ),
		] );
		$apcItemID = $harness->insertScanItem( $apcID, [ 'apc-a' ] );

		( new QueueWatchdog() )->run();

		$this->assertSame( 'built', $harness->scanRow( $apcID )[ 'status' ] );
		$harness->sql->updateRowById( 'scan_items', $afsItemID, [ 'finished_at' => 1700000000 ] );
		$harness->sql->updateRowById( 'scans', $afsID, [
			'status'      => 'completed',
			'finished_at' => 1700000000,
		] );

		$item = ( new QueueItems() )->next();

		$this->assertSame( $apcID, $item->scan_id );
		$this->assertSame( $apcItemID, $item->qitem_id );
		$this->assertSame( 'apc', $item->scan );
	}

	public function test_watchdog_allows_second_unstarted_resume_then_fails_after_attempts_are_exhausted() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
			'meta'            => $this->recoveryMeta( 1, 1699999000 ),
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ] );

		( new QueueWatchdog() )->run();

		$this->assertSame( 'running', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 2, $this->scanMeta( $harness->scanRow( $scanID ) )[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanq_cron' ) );

		$harness->scansDb->getQueryUpdater()->updateById( $scanID, [
			'last_process_at' => 1699999000,
			'meta'            => $this->recoveryMeta( 2, 1699999000 ),
		] );
		$harness->async->resetTransport();
		$log = $this->captureLog( [ new QueueWatchdog(), 'run' ] );

		$this->assertStringContainsString( 'stage=running', $log );
		$this->assertStringContainsString( 'recorded_recoveries=2', $log );
		$this->assertStringContainsString( 'qitem_id='.$itemID, $log );
		$this->assertStringNotContainsString( 'item_attempts', $log );
		$this->assertSame( 'failed', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
		$this->assertSame( [], $harness->async->remotePosts );
	}

	public function test_watchdog_does_not_resume_unstarted_work_inside_recovery_cooldown() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
			'meta'            => $this->recoveryMeta( 1, 1700000000 - QueueRecovery::RESUME_COOLDOWN + 1 ),
		] );
		$harness->insertScanItem( $scanID, [ 'afs-a' ] );
		$harness->async->resetTransport();

		( new QueueWatchdog() )->run();

		$meta = $this->scanMeta( $harness->scanRow( $scanID ) );
		$this->assertSame( 1, $meta[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
		$this->assertSame( [], $harness->async->remotePosts );
		$this->assertSame( [], $harness->async->scheduled );
	}

	public function test_watchdog_resumes_unstarted_work_after_recovery_cooldown() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
			'meta'            => $this->recoveryMeta( 0, 1700000000 - QueueRecovery::RESUME_COOLDOWN - 1 ),
		] );
		$harness->insertScanItem( $scanID, [ 'afs-a' ] );
		$harness->async->resetTransport();

		( new QueueWatchdog() )->run();

		$meta = $this->scanMeta( $harness->scanRow( $scanID ) );
		$this->assertSame( 1, $meta[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
		$this->assertSame( 1700000000, $meta[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'last_attempt_at' ] ?? null );
		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanq_cron' ) );
	}

	public function test_failed_scans_are_terminal_for_watchdog_recovery() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'failed',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
			'finished_at'     => 1699999100,
		] );
		$itemID = $harness->insertScanItem( $scanID, [ 'afs-a' ], 1699999000 );
		$harness->async->resetTransport();

		( new QueueWatchdog() )->run();

		$this->assertSame( 'failed', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 1699999000, (int)$harness->scanItemRow( $itemID )[ 'started_at' ] );
		$this->assertSame( [], $harness->async->remotePosts );
		$this->assertSame( [], $harness->async->scheduled );
	}

	public function test_failed_stale_rows_do_not_block_fresh_scan_creation() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$failedScanID = $harness->insertScan( [
			'scan'        => 'afs',
			'status'      => 'failed',
			'finished_at' => 1699999100,
		] );

		$result = ( new LifecycleScansControllerTestDouble() )->startNewScans( [ 'afs' ] );

		$this->assertSame( [ $failedScanID + 1 ], $result->getStartedScanIDs() );
		$this->assertSame( [ $failedScanID, $failedScanID + 1 ], $this->scanIDsForSlug( $harness, 'afs' ) );
		$this->assertSame( 'failed', $harness->scanRow( $failedScanID )[ 'status' ] );
		$this->assertSame( 'queued', $harness->scanRow( $failedScanID + 1 )[ 'status' ] );
	}

	public function test_watchdog_leaves_last_event_pending_when_no_active_scans_remain() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$watchdog = new QueueWatchdog();
		$harness->async->scheduleEvent( 1700000060, $watchdog->hook(), 'single' );

		$watchdog->scheduleIfActive();
		$watchdog->scheduleIfActive();

		$this->assertSame( 1700000060, $harness->async->nextScheduled( $watchdog->hook() ) );
		$this->assertSame( 1, $harness->async->scheduledHookAttempts( $watchdog->hook() ) );
	}

	public function test_watchdog_reuses_pending_event_for_new_scan_and_rearms_after_consumption() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$watchdog = new QueueWatchdog();
		$harness->async->scheduleEvent( 1700000060, $watchdog->hook(), 'single' );
		$scanID = $harness->insertScan( [
			'scan'       => 'afs',
			'status'     => 'building',
			'created_at' => 1699999950,
		] );

		$watchdog->scheduleIfActive();

		$this->assertSame( 1, $harness->async->scheduledHookAttempts( $watchdog->hook() ) );
		// WordPress consumes a one-off event before invoking its callback.
		$harness->async->unscheduleEvent( 1700000060, $watchdog->hook() );
		$watchdog->runScheduled();

		$this->assertSame( 'building', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );
		$this->assertSame( 2, $harness->async->scheduledHookAttempts( $watchdog->hook() ) );
	}

	public function test_watchdog_schedules_new_scan_after_idle_callback() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$watchdog = new QueueWatchdog();
		$watchdog->runScheduled();

		$this->assertFalse( $harness->async->hasScheduledHook( $watchdog->hook() ) );
		$harness->insertScan( [
			'scan'       => 'afs',
			'status'     => 'queued',
			'created_at' => 1700000000,
		] );
		$watchdog->scheduleIfActive();

		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	public function test_watchdog_rechecks_scheduling_after_initial_active_scan_read_fails() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'       => 'afs',
			'status'     => 'building',
			'created_at' => 1699999950,
		] );
		ServicesState::mergeItems( [
			'service_wpdb' => new class extends Db {
				private bool $failFirstRead = true;

				public function getVar( $sql ) {
					if ( $this->failFirstRead ) {
						$this->failFirstRead = false;
						return null;
					}
					return 1;
				}
			},
		] );
		$watchdog = new QueueWatchdog();

		$watchdog->runScheduled();

		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );
		$this->assertSame( 'building', $harness->scanRow( $scanID )[ 'status' ] );
	}

	public function test_queue_maintenance_completes_ready_scan_when_all_items_are_finished() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$harness->insertScanItem( $scanID, [ 'wpv-a' ], 0, 1699999100 );
		$harness->sql->resetQueryLog();

		( new QueueMaintenance() )->run();
		$maintenanceQueries = $harness->sql->queryLog();

		$scan = $harness->scanRow( $scanID );
		$this->assertSame( 'completed', $scan[ 'status' ] );
		$this->assertSame( 1700000000, (int)$scan[ 'finished_at' ] );
		$this->assertSame( 1, $harness->countScanItems( $scanID ) );
		$this->assertArrayNotHasKey( RunState::META_KEY_LAST_ERROR, $this->scanMeta( $scan ) );
		$this->assertFalse( $this->queryLogContains( $maintenanceQueries, 'UPDATE `scan_items` SET `started_at`=0' ) );
	}

	public function test_watchdog_fails_only_irrecoverable_ready_scan_without_items_and_stale_building_scan() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$readyWithoutItems = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$staleBuilding = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'building',
			'last_process_at' => 1699999000,
		] );

		( new QueueWatchdog() )->run();

		$readyScan = $harness->scanRow( $readyWithoutItems );
		$buildingScan = $harness->scanRow( $staleBuilding );
		$this->assertSame( 'failed', $readyScan[ 'status' ] );
		$this->assertSame( 'failed', $buildingScan[ 'status' ] );
		$this->assertArrayHasKey( RunState::META_KEY_LAST_ERROR, $this->scanMeta( $readyScan ) );
		$this->assertArrayHasKey( RunState::META_KEY_LAST_ERROR, $this->scanMeta( $buildingScan ) );
	}

	public function test_plugin_deactivation_marks_unfinished_scans_failed_before_dropping_scan_tables() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'ready_at'        => 1700000000,
			'last_process_at' => 1700000000,
			'started_at'      => 1700000000,
		] );
		$harness->insertScanItem( $scanID, [ 'wpv-a' ], 1700000000 );
		$harness->insertScan( [
			'scan'        => 'afs',
			'status'      => 'completed',
			'finished_at' => 1700000000,
		] );
		$harness->sql->resetQueryLog();

		$method = new \ReflectionMethod( PluginDeactivate::class, 'purgeScans' );
		$method->setAccessible( true );
		$method->invoke( new PluginDeactivate() );
		$queries = $harness->sql->queryLog();

		$this->assertSame( 'failed', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
		$scanFailedAt = $this->queryLogFirstIndex( $queries, 'UPDATE `scans` SET' );
		$scanItemsDroppedAt = $this->queryLogLastIndex( $queries, 'DELETE FROM `scan_items`' );
		$scanResultsDroppedAt = $this->queryLogFirstIndex( $queries, 'DELETE FROM `scan_results`' );

		$this->assertGreaterThanOrEqual( 0, $scanFailedAt );
		$this->assertGreaterThan( $scanFailedAt, $scanItemsDroppedAt );
		$this->assertGreaterThan( $scanFailedAt, $scanResultsDroppedAt );
	}

	public function test_locked_builder_dispatch_schedules_normal_builder_healthcheck_when_queued_work_exists() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$harness->insertScan( [
			'scan'   => 'afs',
			'status' => 'queued',
		] );
		set_site_transient( 'icwp_wpsf_shield_scanqbuild_process_lock', 'locked', 60 );

		$harness->builder()->dispatch();

		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanqbuild_cron' ) );
	}

	public function test_locked_processor_dispatch_schedules_normal_processor_healthcheck_when_ready_items_exist() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'built',
			'ready_at'        => 1700000000,
			'last_process_at' => 1700000000,
		] );
		$harness->insertScanItem( $scanID, [] );
		set_site_transient( 'icwp_wpsf_shield_scanq_process_lock', 'locked', 60 );

		$harness->processor()->dispatch();

		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanq_cron' ) );
		$this->assertTrue( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanq_expired_cron' ) );
	}

	public function test_builder_has_no_expired_cleanup_authority() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$harness->insertScan( [
			'scan'   => 'afs',
			'status' => 'queued',
		] );

		$harness->builder()->dispatch();

		$this->assertFalse( $harness->async->hasScheduledHook( 'icwp_wpsf_shield_scanqbuild_expired_cron' ) );
	}

	public function test_queue_builder_breaks_same_created_at_ties_by_scan_id() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$lowerID = $harness->insertScan( [
			'scan'       => 'afs',
			'status'     => 'queued',
			'created_at' => 1699999000,
		] );
		$harness->insertScan( [
			'scan'       => 'wpv',
			'status'     => 'queued',
			'created_at' => 1699999000,
		] );
		$getBatch = new \ReflectionMethod( $harness->builder(), 'get_batch' );
		$getBatch->setAccessible( true );

		$batch = $getBatch->invoke( $harness->builder() );

		$this->assertSame( (string)$lowerID, $batch->key );
		$this->assertSame( [ $lowerID ], $batch->data );
	}

	public function test_explicit_recovery_mutates_only_selected_stale_ready_scan() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$selectedScanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'created_at'      => 1699998000,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$unrelatedStaleID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'created_at'      => 1699998100,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
			'meta'            => \base64_encode( '{"unrelated":"stale"}' ),
		] );
		$unrelatedFreshID = $harness->insertScan( [
			'scan'            => 'apc',
			'status'          => 'running',
			'created_at'      => 1699998200,
			'ready_at'        => 1699999990,
			'last_process_at' => 1699999990,
			'started_at'      => 1699999990,
			'meta'            => \base64_encode( '{"unrelated":"fresh"}' ),
		] );
		$selectedItemID = $harness->insertScanItem( $selectedScanID, [ 'afs-a' ], 1699999000, 0, 1 );
		$staleItemID = $harness->insertScanItem( $unrelatedStaleID, [ 'wpv-a' ], 1699999000, 0, 2 );
		$freshItemID = $harness->insertScanItem( $unrelatedFreshID, [ 'apc-a' ], 1699999990, 0, 3 );
		$staleBefore = $harness->scanRow( $unrelatedStaleID );
		$freshBefore = $harness->scanRow( $unrelatedFreshID );
		$staleItemBefore = $harness->scanItemRow( $staleItemID );
		$freshItemBefore = $harness->scanItemRow( $freshItemID );
		$watchdog = new QueueWatchdog();

		$this->assertTrue( $watchdog->recoverScanIfStale( $selectedScanID ) );

		$this->assertSame( 1700000000, (int)$harness->scanRow( $selectedScanID )[ 'last_process_at' ] );
		$this->assertSame( 0, (int)$harness->scanItemRow( $selectedItemID )[ 'started_at' ] );
		$this->assertSame( $staleBefore, $harness->scanRow( $unrelatedStaleID ) );
		$this->assertSame( $freshBefore, $harness->scanRow( $unrelatedFreshID ) );
		$this->assertSame( $staleItemBefore, $harness->scanItemRow( $staleItemID ) );
		$this->assertSame( $freshItemBefore, $harness->scanItemRow( $freshItemID ) );
		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	public function test_explicit_recovery_refuses_fresh_head_and_waiting_row() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$freshHeadID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'running',
			'created_at'      => 1699998000,
			'ready_at'        => 1699999990,
			'last_process_at' => 1699999990,
			'started_at'      => 1699999990,
		] );
		$waitingID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'queued',
			'created_at'      => 1699997000,
		] );
		$freshBefore = $harness->scanRow( $freshHeadID );
		$waitingBefore = $harness->scanRow( $waitingID );
		$watchdog = new QueueWatchdog();

		$this->assertFalse( $watchdog->recoverScanIfStale( $freshHeadID ) );
		$this->assertFalse( $watchdog->recoverScanIfStale( $waitingID ) );

		$this->assertSame( $freshBefore, $harness->scanRow( $freshHeadID ) );
		$this->assertSame( $waitingBefore, $harness->scanRow( $waitingID ) );
		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	public function test_explicit_recovery_refuses_non_positive_unknown_and_terminal_ids() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$completedID = $harness->insertScan( [
			'scan'        => 'afs',
			'status'      => 'completed',
			'finished_at' => 1699999900,
		] );
		$failedID = $harness->insertScan( [
			'scan'        => 'wpv',
			'status'      => 'failed',
			'finished_at' => 1699999950,
		] );
		$completedBefore = $harness->scanRow( $completedID );
		$failedBefore = $harness->scanRow( $failedID );
		$watchdog = new QueueWatchdog();

		$this->assertFalse( $watchdog->recoverScanIfStale( 0 ) );
		$this->assertFalse( $watchdog->recoverScanIfStale( -1 ) );
		$this->assertFalse( $watchdog->recoverScanIfStale( 999999 ) );
		$this->assertFalse( $watchdog->recoverScanIfStale( $completedID ) );
		$this->assertFalse( $watchdog->recoverScanIfStale( $failedID ) );

		$this->assertSame( $completedBefore, $harness->scanRow( $completedID ) );
		$this->assertSame( $failedBefore, $harness->scanRow( $failedID ) );
	}

	public function test_explicit_recovery_fails_only_selected_stale_building_scan() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$selectedID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'building',
			'created_at'      => 1699998000,
			'last_process_at' => 1699999000,
		] );
		$unrelatedID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'building',
			'created_at'      => 1699998100,
			'last_process_at' => 1699999000,
			'meta'            => \base64_encode( '{"keep":true}' ),
		] );
		$selectedItemID = $harness->insertScanItem( $selectedID, [ 'afs-a' ] );
		$unrelatedItemID = $harness->insertScanItem( $unrelatedID, [ 'wpv-a' ], 1699999000, 0, 2 );
		$unrelatedBefore = $harness->scanRow( $unrelatedID );
		$unrelatedItemBefore = $harness->scanItemRow( $unrelatedItemID );

		$this->assertTrue( ( new QueueWatchdog() )->recoverScanIfStale( $selectedID ) );

		$this->assertSame( 'failed', $harness->scanRow( $selectedID )[ 'status' ] );
		$this->assertSame( 0, $harness->countScanItems( $selectedID ) );
		$this->assertSame( [], $harness->scanItemRow( $selectedItemID ) );
		$this->assertSame( $unrelatedBefore, $harness->scanRow( $unrelatedID ) );
		$this->assertSame( $unrelatedItemBefore, $harness->scanItemRow( $unrelatedItemID ) );
	}

	public function test_explicit_recovery_dispatches_selected_queued_head_in_created_and_id_order() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$selectedID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'queued',
			'created_at'      => 1699998000,
			'last_process_at' => 1699999000,
		] );
		$unrelatedID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'queued',
			'created_at'      => 1699998000,
			'last_process_at' => 1699999000,
		] );
		$unrelatedBefore = $harness->scanRow( $unrelatedID );
		$watchdog = new QueueWatchdog();
		$harness->async->resetTransport();

		$this->assertTrue( $watchdog->recoverScanIfStale( $selectedID ) );
		$this->assertFalse( $watchdog->recoverScanIfStale( $selectedID ) );

		$this->assertSame( 1700000000, (int)$harness->scanRow( $selectedID )[ 'last_process_at' ] );
		$this->assertSame( 1, $this->scanMeta( $harness->scanRow( $selectedID ) )[ RunState::META_KEY_WATCHDOG_RECOVERY ][ 'attempts' ] ?? null );
		$this->assertSame( $unrelatedBefore, $harness->scanRow( $unrelatedID ) );
		$this->assertSingleRemoteAction( $harness, 'icwp_wpsf_shield_scanqbuild' );
	}

	public function test_explicit_queued_recovery_returns_false_when_attempt_persistence_fails() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'queued',
			'created_at'      => 1699998000,
			'last_process_at' => 1699999000,
		] );
		$watchdog = new QueueWatchdog();
		$harness->scansDb->failNextUpdate();
		$harness->async->resetTransport();

		$this->assertFalse( $watchdog->recoverScanIfStale( $scanID ) );

		$this->assertArrayNotHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $scanID ) ) );
		$this->assertSame( [], $harness->async->remotePosts );
		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	public function test_explicit_ready_recovery_returns_false_when_attempt_persistence_fails() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$scanID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'created_at'      => 1699998000,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );
		$harness->insertScanItem( $scanID, [ 'afs-a' ] );
		$watchdog = new QueueWatchdog();
		$harness->sql->failNextConditionalScanMetaUpdate();
		$harness->async->resetTransport();

		$this->assertFalse( $watchdog->recoverScanIfStale( $scanID ) );

		$this->assertArrayNotHasKey( RunState::META_KEY_WATCHDOG_RECOVERY, $this->scanMeta( $harness->scanRow( $scanID ) ) );
		$this->assertSame( [], $harness->async->remotePosts );
		$this->assertTrue( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	public function test_explicit_recovery_fails_selected_ready_scan_when_queue_is_empty() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$orphanedID = $harness->insertScan( [
			'scan'            => 'afs',
			'status'          => 'built',
			'created_at'      => 1699998000,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
		] );

		$this->assertTrue( ( new QueueWatchdog() )->recoverScanIfStale( $orphanedID ) );
		$this->assertSame( 'failed', $harness->scanRow( $orphanedID )[ 'status' ] );
	}

	public function test_explicit_recovery_finalizes_successfully_claimed_terminal_scan() :void {
		$harness = ( new ScanQueueLifecycleHarness() )->install();
		$harness->controller->opts->optSet( 'is_scan_cron', true );
		$scanID = $harness->insertScan( [
			'scan'            => 'wpv',
			'status'          => 'running',
			'created_at'      => 1699998000,
			'ready_at'        => 1699999000,
			'last_process_at' => 1699999000,
			'started_at'      => 1699999000,
		] );
		$harness->insertScanItem( $scanID, [ 'wpv-a' ], 1699999000, 1699999100, 1 );
		$watchdog = new QueueWatchdog();

		$this->assertTrue( $watchdog->recoverScanIfStale( $scanID ) );

		$this->assertSame( 'completed', $harness->scanRow( $scanID )[ 'status' ] );
		$this->assertSame( 1700000000, (int)$harness->scanRow( $scanID )[ 'finished_at' ] );
		$this->assertSame( 0, $harness->countScanItems( $scanID ) );
		$this->assertSame( 1, $this->actionCount( $harness, 'shield/scan_queue_completed' ) );
		$this->assertTrue( $harness->async->hasScheduledHook( $harness->controller->prefix( ScansController::HOOK_POST_SCAN ) ) );
		$this->assertFalse( $harness->async->hasScheduledHook( $harness->controller->prefix( ScansController::HOOK_POST_SCAN_MALAI ) ) );
		$this->assertFalse( $harness->controller->opts->optGet( 'is_scan_cron' ) );
		$this->assertFalse( $harness->async->hasScheduledHook( $watchdog->hook() ) );
	}

	private function assertSingleRemoteAction( ScanQueueLifecycleHarness $harness, string $expectedAction ) :void {
		$this->assertCount( 1, $harness->async->remotePosts );
		\parse_str(
			(string)\parse_url( $harness->async->remotePosts[ 0 ][ 'url' ], \PHP_URL_QUERY ),
			$queryArgs
		);
		$this->assertArrayHasKey( 'action', $queryArgs );
		$this->assertSame( $expectedAction, $queryArgs[ 'action' ] );
	}

	private function assertOnlyQueueWatchdogScheduledWithoutBuilderDispatch( ScanQueueLifecycleHarness $harness ) :void {
		$watchdogHook = ( new QueueWatchdog() )->hook();
		$this->assertSame( [], $harness->async->remotePosts );
		$this->assertTrue( $harness->async->hasScheduledHook( $watchdogHook ) );
		$this->assertSame( 1, $harness->async->scheduledHookAttempts( $watchdogHook ) );
		$this->assertSame( 1, \count( $harness->async->scheduled ) );
	}

	private function actionWasFired( ScanQueueLifecycleHarness $harness, string $hook ) :bool {
		return $this->actionCount( $harness, $hook ) > 0;
	}

	private function actionCount( ScanQueueLifecycleHarness $harness, string $hook ) :int {
		$count = 0;
		foreach ( $harness->async->didActions as $action ) {
			if ( $action[ 'hook' ] === $hook ) {
				$count++;
			}
		}
		return $count;
	}

	private function scanIDsForSlug( ScanQueueLifecycleHarness $harness, string $slug ) :array {
		return \array_map(
			static fn( array $row ) :int => (int)$row[ 'id' ],
			$this->scanRowsForSlug( $harness, $slug )
		);
	}

	private function scanIDsForScope( ScanQueueLifecycleHarness $harness, string $slug, string $scopeType, string $scopeKey ) :array {
		return \array_map(
			static fn( array $row ) :int => (int)$row[ 'id' ],
			$this->scanRowsForScope( $harness, $slug, $scopeType, $scopeKey )
		);
	}

	private function scanRowsForSlug( ScanQueueLifecycleHarness $harness, string $slug ) :array {
		return \array_values( \array_filter(
			$harness->scanRows(),
			static fn( array $row ) :bool => $row[ 'scan' ] === $slug
		) );
	}

	private function scanRowsForScope( ScanQueueLifecycleHarness $harness, string $slug, string $scopeType, string $scopeKey ) :array {
		return \array_values( \array_filter(
			$harness->scanRows(),
			static fn( array $row ) :bool => $row[ 'scan' ] === $slug
											 && $row[ 'scope_type' ] === $scopeType
											 && $row[ 'scope_key' ] === $scopeKey
		) );
	}

	private function queryLogContains( array $queries, string $needle ) :bool {
		return $this->queryLogCount( $queries, $needle ) > 0;
	}

	private function queryLogCount( array $queries, string $needle ) :int {
		$count = 0;
		foreach ( $queries as $query ) {
			if ( \strpos( $query, $needle ) !== false ) {
				$count++;
			}
		}
		return $count;
	}

	private function queryLogFirstIndex( array $queries, string $needle ) :int {
		foreach ( $queries as $index => $query ) {
			if ( \strpos( $query, $needle ) !== false ) {
				return (int)$index;
			}
		}
		return -1;
	}

	private function queryLogLastIndex( array $queries, string $needle ) :int {
		$match = -1;
		foreach ( $queries as $index => $query ) {
			if ( \strpos( $query, $needle ) !== false ) {
				$match = (int)$index;
			}
		}
		return $match;
	}

	private function captureLog( callable $operation ) :string {
		$capture = ErrorLogCapture::start();
		try {
			$operation();
			return \implode( "\n", $capture->messages() );
		}
		finally {
			$capture->stop();
		}
	}

	private function recoveryMeta( int $attempts, int $lastAttemptAt ) :string {
		return $this->encodedScanMeta( [
			RunState::META_KEY_WATCHDOG_RECOVERY => [
				'attempts'        => $attempts,
				'last_attempt_at' => $lastAttemptAt,
			],
		] );
	}

	private function encodedScanMeta( array $meta ) :string {
		$scan = new ScanRecord();
		$scan->meta = $meta;
		return (string)( $scan->getRawData()[ 'meta' ] ?? '' );
	}

	private function scanMeta( array $scan ) :array {
		return \json_decode( \base64_decode( (string)( $scan[ 'meta' ] ?? '' ) ), true ) ?: [];
	}
}

class LifecycleScansControllerTestDouble extends ScansController {

	public function AFS() :AfsController {
		return new LifecycleAfsScanControllerTestDouble();
	}

	public function getScanCon( string $slug ) {
		return self::con()->comps->scans->getScanCon( $slug );
	}

	public function canStartScans( bool $isCli = false ) :bool {
		unset( $isCli );
		return true;
	}
}

class LifecycleAfsScanControllerTestDouble extends AfsController {

	public function getSlug() :string {
		return 'afs';
	}

	public function isReady() :bool {
		return true;
	}
}
