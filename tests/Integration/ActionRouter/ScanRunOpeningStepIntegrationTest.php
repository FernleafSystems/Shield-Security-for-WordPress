<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Scans\{
	ScanProgressBuilder,
	ScansProgress
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Queue\RunState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Run Manual Scan opens on the result only of a scan someone ran by hand in the last ten minutes. Anything
 * older, and any scheduled scan, leaves it on choosing scans.
 */
class ScanRunOpeningStepIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'scans' );
		Services::WpDb()->doSql( \sprintf( 'DELETE FROM `%s`', self::con()->db_con->scans->getTable() ) );
		$this->loginAsSecurityAdmin();
	}

	public function test_warnings_belong_to_the_completed_run_and_a_clean_scan_replaces_them() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs', \time() - 90, [ 'existing' => true ] );
		$db = self::con()->db_con->scans;
		$run = new RunState();
		$path = 'file<one>.php';
		$warnings = [ $path => 'packet_limit', 'second.php' => 'unreadable' ];
		$run->recordWarnings( $scanID, [ $path => 'packet_limit' ] );
		$run->recordWarnings( $scanID, $warnings );
		$progress = new ScanProgressBuilder();
		$this->assertSame( $warnings, $progress->latestFileWarnings() );
		$this->assertTrue( $db->getQuerySelector()->byId( $scanID )->meta[ 'existing' ] );
		$opening = $progress->forScans( [ $scanID ] );
		$this->assertSame( ScansProgress::STATE_COMPLETED, $opening[ 'progress_state' ] );
		$this->assertStringContainsString( 'file&lt;one&gt;.php', $opening[ 'progress_html' ] );
		$this->assertStringNotContainsString( $path, $opening[ 'progress_html' ] );
		$this->assertStringNotContainsString( 'packet_limit', $opening[ 'progress_html' ] );

		$failed = TestDataFactory::insertCompletedScan( 'afs', \time() - 60 );
		$db->getQueryUpdater()->updateById( $failed, [ 'status' => 'failed' ] );
		$this->assertSame( $warnings, $progress->latestFileWarnings() );
		$clean = TestDataFactory::insertCompletedScan( 'afs', \time() - 30 );
		$this->assertSame( [], $progress->latestFileWarnings() );
		$this->assertStringNotContainsString( 'second.php', $progress->forScans( [ $clean ] )[ 'progress_html' ] );
		$this->assertStringNotContainsString( 'second.php', $progress->forOpeningPage()[ 'progress_html' ] );
	}

	public function test_warning_list_is_bounded_across_batches() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$run = new RunState();
		$paths = \array_map( static fn( int $id ) :string => 'file-'.$id.'.php', \range( 1, 40 ) );
		foreach ( \array_chunk( \array_fill_keys( $paths, 'table_full' ), 4, true ) as $batch ) {
			$run->recordWarnings( $scanID, $batch );
		}
		$stored = ( new ScanProgressBuilder() )->latestFileWarnings();
		$this->assertCount( RunState::MAX_WARNINGS + 1, $stored );
		$notice = ScansProgress::warningNotice( $stored );
		$this->assertCount( RunState::MAX_WARNINGS, $notice[ 'messages' ] );
		$this->assertNotEmpty( $notice[ 'more' ] );
	}

	public function test_a_manual_scan_finished_minutes_ago_opens_on_its_result() :void {
		TestDataFactory::insertCompletedScan( 'wpv', \time() - 120 );

		$opening = ( new ScanProgressBuilder() )->forOpeningPage();

		$this->assertNotNull( $opening );
		$this->assertSame( ScansProgress::STATE_COMPLETED, $opening[ 'progress_state' ] );
		$this->assertStringContainsString( $this->scanName( 'wpv' ), $opening[ 'progress_html' ] );
		$this->assertStringNotContainsString( $this->scanName( 'afs' ), $opening[ 'progress_html' ] );
	}

	public function test_a_manual_scan_finished_over_ten_minutes_ago_does_not() :void {
		TestDataFactory::insertCompletedScan( 'afs', \time() - ScanProgressBuilder::RECENT_RESULT_WINDOW - 60 );

		$this->assertNull( ( new ScanProgressBuilder() )->forOpeningPage() );
	}

	public function test_a_scheduled_scan_shows_warnings_during_polling_but_does_not_reopen_results() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs', \time() - 30 );
		self::con()->db_con->scans->getQueryUpdater()->updateById( $scanID, [ 'run_trigger' => 'cron' ] );
		( new RunState() )->recordWarnings( $scanID, [ 'scheduled.php' => 'unreadable' ] );
		$progress = new ScanProgressBuilder();
		$this->assertNull( $progress->forOpeningPage() );
		$this->assertStringContainsString( 'scheduled.php', $progress->forScans( [] )[ 'progress_html' ] );
	}

	public function test_results_list_scans_in_page_order() :void {
		TestDataFactory::insertCompletedScan( 'apc', \time() - 60 );
		TestDataFactory::insertCompletedScan( 'afs', \time() - 90 );

		$html = ( new ScanProgressBuilder() )->forOpeningPage()[ 'progress_html' ];

		$afsAt = \strpos( $html, $this->scanName( 'afs' ) );
		$apcAt = \strpos( $html, $this->scanName( 'apc' ) );
		$this->assertIsInt( $afsAt );
		$this->assertIsInt( $apcAt );
		$this->assertLessThan( $apcAt, $afsAt );
		$this->assertStringNotContainsString( $this->scanName( 'wpv' ), $html );
	}

	private function scanName( string $slug ) :string {
		return self::con()->comps->scans->getScanCon( $slug )->getStrings()[ 'name' ];
	}
}
