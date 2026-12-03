<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ActionsQueueGroupsBuilder,
	ActionsQueueLandingAssessmentBuilder,
	ScansResultsRailTabAvailability
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\ScansEnable;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Ops\{
	BuildFileFromFileKey,
	GetFileLockCandidateDisplays
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\RuntimeTestState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * Each kind of scan has one state, from the scan state, that both the Actions Queue's failing rows (the attention
 * list) and its passing rows read: not scanned (no row), clean, waiting, or needs attention.
 */
class ActionsQueueScanStateIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionsSnapshot = [];

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'scans' );
		$this->requireDb( 'scan_results' );
		$this->requireDb( 'scan_result_items' );
		$this->requireDb( 'scan_result_item_meta' );
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [
			'enable_core_file_integrity_scan',
			'file_scan_areas',
			'enable_wpvuln_scan',
			'enabled_scan_apc',
			'file_locker',
		] );
		$this->loginAsSecurityAdmin();
		$this->requireController()->this_req->wp_is_ajax = false;
		$this->requireController()->opts
			 ->optSet( 'enable_core_file_integrity_scan', 'Y' )
			 ->optSet( 'file_scan_areas', [ 'wp' ] )
			 ->optSet( 'enable_wpvuln_scan', 'N' )
			 ->optSet( 'enabled_scan_apc', 'N' )
			 ->optSet( 'file_locker', [] )
			 ->store();
		$this->refreshState();
	}

	public function tear_down() {
		if ( static::con() !== null ) {
			static::con()->comps->file_locker->clearLocks();
			$this->restoreSelectedOptions( $this->optionsSnapshot );
		}
		parent::tear_down();
	}

	public function test_a_kind_switched_off_has_no_row_and_does_not_pass() :void {
		$this->enablePremiumCapabilities( [ 'scan_malware_local' ] );
		$this->refreshState();

		$this->assertTrue( ScansEnable::isInPlan( 'malware' ) );
		$this->assertArrayNotHasKey( 'malware', $this->scanRows() );
		$this->assertNotContains( 'malware', $this->passingKeys() );
		$this->assertSame( 'not_enabled', ( new ScansResultsRailTabAvailability() )->build( 'malware' )[ 'disabled_reason' ] );
	}

	public function test_a_kind_outside_the_plan_has_no_row_even_when_chosen() :void {
		$this->requireController()->opts->optSet( 'file_scan_areas', [ 'wp', 'malware_php' ] )->store();
		$this->refreshState();

		$this->assertFalse( ScansEnable::isInPlan( 'malware' ) );
		$this->assertArrayNotHasKey( 'malware', $this->scanRows() );
		$this->assertNotContains( 'malware', $this->passingKeys() );
		$this->assertSame( 'upgrade_required', ( new ScansResultsRailTabAvailability() )->build( 'malware' )[ 'disabled_reason' ] );
	}

	public function test_a_clean_kind_passes_and_is_not_in_the_attention_list() :void {
		$rows = $this->scanRows();

		$this->assertSame( 'clean', $rows[ 'wp_files' ][ 'state' ] );
		$this->assertSame( 0, $rows[ 'wp_files' ][ 'count' ] );
		$this->assertContains( 'wp_files', $this->passingKeys() );
		$this->assertNotContains( 'wp_files', $this->attentionKeys() );
	}

	public function test_a_kind_with_findings_needs_attention_and_does_not_pass() :void {
		$afsId = TestDataFactory::insertCompletedScan( 'afs' );
		TestDataFactory::insertScanResultItem( $afsId, [
			'item_id'    => 'wp-admin/admin.php',
			'is_in_core' => 1,
		] );
		$this->refreshState();

		$rows = $this->scanRows();

		$this->assertSame( 'needs_attention', $rows[ 'wp_files' ][ 'state' ] );
		// WordPress's files count once, however many have changed.
		$this->assertSame( 1, $rows[ 'wp_files' ][ 'count' ] );
		$this->assertContains( 'wp_files', $this->attentionKeys() );
		$this->assertNotContains( 'wp_files', $this->passingKeys() );
	}

	/**
	 * The WP root area alone files its findings under WordPress's, so its kind is scanned without the core area.
	 */
	public function test_the_wp_root_area_alone_is_clean_until_it_has_a_finding() :void {
		$this->enablePremiumCapabilities( [ 'scan_files_everywhere' ] );
		$this->requireController()->opts->optSet( 'file_scan_areas', [ 'wproot' ] )->store();
		$this->refreshState();

		$this->assertFalse( self::con()->comps->scans->AFS()->isScanEnabledWpCore() );
		$rows = $this->scanRows();
		$this->assertSame( 'clean', $rows[ 'wp_files' ][ 'state' ] );
		$this->assertContains( 'wp_files', $this->passingKeys() );
		$this->assertNotContains( 'wp_files', $this->attentionKeys() );

		$afsId = TestDataFactory::insertCompletedScan( 'afs' );
		TestDataFactory::insertScanResultItem( $afsId, [
			'item_id'    => 'unexpected-root-file.php',
			'is_in_core' => 1,
		] );
		$this->refreshState();

		$this->assertSame( 'needs_attention', $this->scanRows()[ 'wp_files' ][ 'state' ] );
		$this->assertContains( 'wp_files', $this->attentionKeys() );
		$this->assertNotContains( 'wp_files', $this->passingKeys() );
	}

	/**
	 * A kind whose findings are all ignored passes, and its passing group still lists what's ignored, so it can be
	 * restored.
	 */
	public function test_a_kind_with_every_finding_ignored_passes_and_lists_them() :void {
		$this->requireController()->opts->optSet( 'enabled_scan_apc', 'Y' )->store();
		$apcId = TestDataFactory::insertCompletedScan( 'apc' );
		$tracked = TestDataFactory::insertScanResultItemTracked( $apcId, [
			'item_id'      => self::con()->base_file,
			'is_abandoned' => 1,
		] );
		TestDataFactory::markScanResultItemIgnored( (int)$tracked[ 'result_item_id' ] );
		$this->refreshState();

		$rows = $this->scanRows();

		$this->assertSame( 'clean', $rows[ 'abandoned' ][ 'state' ] );
		$this->assertNotContains( 'abandoned', $this->attentionKeys() );
		$this->assertContains( 'abandoned', $this->passingKeys() );
		$group = $this->healthyGroup( 'abandoned' );
		$this->assertSame( 'good', $group[ 'status' ] );
		$this->assertCount( 1, $group[ 'ignored_rows' ] );
	}

	/**
	 * File Locker passes while its first locks are made, and says so; once they're made, it's clean.
	 */
	public function test_file_locker_waits_for_its_first_locks_then_is_clean() :void {
		$candidates = ( new GetFileLockCandidateDisplays() )->run();
		if ( empty( $candidates ) ) {
			$this->markTestSkipped( 'This test site has no critical files File Locker can lock.' );
		}
		$this->prepareFileLocker( \array_column( $candidates, 'file_key' ) );

		$rows = $this->scanRows();
		$this->assertSame( 'waiting', $rows[ 'file_locker' ][ 'state' ] );
		$this->assertSame( 0, $rows[ 'file_locker' ][ 'count' ] );
		// Every critical file is chosen for locking, so none is left unlocked.
		$this->assertArrayNotHasKey( 'file_locker_unlocked', $rows );
		$this->assertNotContains( 'file_locker', $this->attentionKeys() );
		$passing = \array_column( $this->passingRows(), null, 'key' );
		$this->assertTrue( $passing[ 'file_locker' ][ 'is_waiting' ] );
		$this->assertSame( 'neutral', $this->healthyGroup( 'file_locker' )[ 'status' ] );

		foreach ( $candidates as $candidate ) {
			$this->insertLock( $candidate[ 'file_key' ] );
		}
		self::con()->comps->file_locker->clearLocks();
		$this->refreshState();

		$rows = $this->scanRows();
		$this->assertSame( 'clean', $rows[ 'file_locker' ][ 'state' ] );
		$passing = \array_column( $this->passingRows(), null, 'key' );
		$this->assertFalse( $passing[ 'file_locker' ][ 'is_waiting' ] );
		$this->assertSame( 'good', $this->healthyGroup( 'file_locker' )[ 'status' ] );
	}

	public function test_file_locker_needs_attention_for_a_changed_locked_file() :void {
		$candidates = ( new GetFileLockCandidateDisplays() )->run();
		if ( empty( $candidates ) ) {
			$this->markTestSkipped( 'This test site has no critical files File Locker can lock.' );
		}
		$this->prepareFileLocker( [ $candidates[ 0 ][ 'file_key' ] ] );
		$this->insertLock( $candidates[ 0 ][ 'file_key' ], \time() );
		self::con()->comps->file_locker->clearLocks();
		$this->refreshState();

		$rows = $this->scanRows();

		$this->assertSame( 'needs_attention', $rows[ 'file_locker' ][ 'state' ] );
		$this->assertSame( 1, $rows[ 'file_locker' ][ 'count' ] );
		// Changes to locked files come first: files left unlocked aren't raised alongside them.
		$this->assertArrayNotHasKey( 'file_locker_unlocked', $rows );
		$this->assertContains( 'file_locker', $this->attentionKeys() );
		$this->assertNotContains( 'file_locker', $this->passingKeys() );
	}

	public function test_critical_files_left_unlocked_need_attention_for_review() :void {
		$candidates = ( new GetFileLockCandidateDisplays() )->run();
		if ( empty( $candidates ) ) {
			$this->markTestSkipped( 'This test site has no critical files File Locker can lock.' );
		}
		// Every critical file but the last is locked.
		$lockedKeys = \array_column( \array_slice( $candidates, 0, -1 ), 'file_key' );
		$this->prepareFileLocker( $lockedKeys );
		foreach ( $lockedKeys as $fileKey ) {
			$this->insertLock( $fileKey );
		}
		self::con()->comps->file_locker->clearLocks();
		$this->refreshState();

		$rows = $this->scanRows();

		if ( empty( $lockedKeys ) ) {
			// With no file chosen for locking, File Locker is off.
			$this->assertArrayNotHasKey( 'file_locker', $rows );
		}
		else {
			$this->assertSame( 'clean', $rows[ 'file_locker' ][ 'state' ] );
		}
		$this->assertSame( 'needs_attention', $rows[ 'file_locker_unlocked' ][ 'state' ] );
		$this->assertSame( 'warning', $rows[ 'file_locker_unlocked' ][ 'severity' ] );
		$this->assertSame( 1, $rows[ 'file_locker_unlocked' ][ 'count' ] );
		$this->assertContains( 'file_locker_unlocked', $this->attentionKeys() );
		$this->assertNotContains( 'file_locker_unlocked', $this->passingKeys() );
	}

	/**
	 * @param list<string> $fileKeys
	 */
	private function prepareFileLocker( array $fileKeys ) :void {
		$this->enablePremiumCapabilities( [ 'scan_file_locker' ] );
		RuntimeTestState::primeShieldNetHandshake();
		$this->requireDb( 'file_locker' );
		$this->requireController()->opts->optSet( 'file_locker', $fileKeys )->store();
		self::con()->comps->file_locker->clearLocks();
		$this->refreshState();
	}

	/**
	 * A lock at the path File Locker finds the file by, as it records it.
	 */
	private function insertLock( string $fileKey, int $detectedAt = 0 ) :void {
		$path = ( new BuildFileFromFileKey() )->build( $fileKey )->getExistingPossiblePaths()[ 0 ];
		TestDataFactory::insertFileLockRecord( $fileKey, $path, $detectedAt );
	}

	private function refreshState() :void {
		$this->resetScanResultCountMemoization();
		self::con()->comps->site_query->statusChanged();
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	private function scanRows() :array {
		return \array_column( self::con()->comps->site_query->scanState()[ 'rows' ], null, 'key' );
	}

	/**
	 * @return list<string>
	 */
	private function attentionKeys() :array {
		return \array_column( self::con()->comps->site_query->attention()[ 'items' ], 'key' );
	}

	private function passingRows() :array {
		return \array_values( \array_filter(
			( new ActionsQueueLandingAssessmentBuilder() )->buildForZone( 'scans' ),
			static fn( array $row ) :bool => $row[ 'status' ] === 'good'
		) );
	}

	/**
	 * @return list<string>
	 */
	private function passingKeys() :array {
		return \array_column( $this->passingRows(), 'key' );
	}

	private function healthyGroup( string $groupKey ) :array {
		$assessmentBuilder = new ActionsQueueLandingAssessmentBuilder();
		$layer = ( new ActionsQueueGroupsBuilder() )->build(
			'critical',
			self::con()->comps->site_query->attention(),
			[
				'scans'       => $assessmentBuilder->buildForZone( 'scans' ),
				'maintenance' => $assessmentBuilder->buildForZone( 'maintenance' ),
			]
		);
		$matches = [];
		foreach ( $layer[ 'healthy_sections' ] as $section ) {
			foreach ( $section[ 'groups' ] as $group ) {
				if ( $group[ 'key' ] === $groupKey ) {
					$matches[] = $group;
				}
			}
		}
		$this->assertCount( 1, $matches, 'Expected one passing group for '.$groupKey );
		return $matches[ 0 ];
	}
}
