<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\MaintenanceIssueStateProvider;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildAttentionItems;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\ScansBlockedCheck;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\MeterAnalysis\Component\ScansBlocked;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\RuntimeTestState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

/**
 * The Actions Queue has a to-do when scans have stopped because the site can't connect to itself. It goes by
 * whether scans finish, so a new install has time for its first scan, and a site whose scans finish anyway (as
 * they do when cron runs from WP-CLI) has nothing to do.
 */
class ScansBlockedIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionSnapshot = [];

	private int $loopbackStatus = 500;

	private int $requests = 0;

	/**
	 * @var callable
	 */
	private $httpStub;

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'scans' );
		$this->clearScans();
		$this->loginAsSecurityAdmin();
		$this->optionSnapshot = $this->snapshotSelectedOptions( [
			'installation_time',
			'scan_frequency',
			'enabled_scan_apc',
			MaintenanceIssueStateProvider::OPT_KEY,
		] );
		RuntimeTestState::restoreOptions( [
			'scan_frequency'                       => '1',
			'enabled_scan_apc'                     => 'Y',
			MaintenanceIssueStateProvider::OPT_KEY => [],
		], true );
		$this->forgetConnectionTest();

		$this->httpStub = function () {
			$this->requests++;
			return [
				'headers'  => [],
				'body'     => '',
				'response' => [ 'code' => $this->loopbackStatus, 'message' => '' ],
				'cookies'  => [],
			];
		};
		\add_filter( 'pre_http_request', $this->httpStub, 10, 3 );
	}

	public function tear_down() {
		\remove_filter( 'pre_http_request', $this->httpStub, 10 );
		$this->forgetConnectionTest();
		$this->restoreSelectedOptions( $this->optionSnapshot );
		parent::tear_down();
	}

	public function test_a_new_install_has_time_for_its_first_scan() :void {
		$this->installedAgo( ScansBlockedCheck::FIRST_SCAN_ALLOWANCE - 60 );

		$this->assertSame( [ 0, 0 ], $this->counts() );
		$this->assertNotContains( ScansBlocked::SLUG, $this->attentionKeys() );
	}

	public function test_a_first_scan_that_never_finished_is_a_todo_when_the_site_cannot_connect_to_itself() :void {
		$this->installedAgo( ScansBlockedCheck::FIRST_SCAN_ALLOWANCE + 60 );

		$this->assertSame( [ 1, 0 ], $this->counts() );
		$this->assertContains( ScansBlocked::SLUG, $this->attentionKeys() );
	}

	public function test_overdue_scans_are_not_this_todo_when_the_site_can_connect_to_itself() :void {
		$this->installedAgo( ScansBlockedCheck::FIRST_SCAN_ALLOWANCE + 60 );
		$this->loopbackStatus = 200;

		$this->assertSame( [ 0, 0 ], $this->counts() );
	}

	public function test_a_scan_finished_on_schedule_however_it_was_run_means_nothing_to_do() :void {
		$this->installedAgo( 30*\DAY_IN_SECONDS );
		TestDataFactory::insertCompletedScan( 'apc', \time() - \DAY_IN_SECONDS + 600 );

		$this->assertSame( [ 0, 0 ], $this->counts() );
	}

	public function test_a_scheduled_scan_long_overdue_is_a_todo_when_the_site_cannot_connect_to_itself() :void {
		$this->installedAgo( 30*\DAY_IN_SECONDS );
		TestDataFactory::insertCompletedScan( 'apc', \time() - \DAY_IN_SECONDS - ScansBlockedCheck::LATE_SCAN_ALLOWANCE - 60 );

		$this->assertSame( [ 1, 0 ], $this->counts() );
	}

	public function test_how_overdue_a_scan_is_follows_how_often_scans_are_scheduled() :void {
		$this->installedAgo( 30*\DAY_IN_SECONDS );
		// More than one scan a day is a Pro setting.
		$this->enablePremiumCapabilities( [ 'scan_frequent' ] );
		RuntimeTestState::restoreOptions( [ 'scan_frequency' => '4' ], true );
		$this->assertSame( '4', $this->requireController()->opts->optGet( 'scan_frequency' ) );
		$interval = \intdiv( \DAY_IN_SECONDS, 4 );

		TestDataFactory::insertCompletedScan( 'apc', \time() - $interval + 600 );
		$this->assertSame( [ 0, 0 ], $this->counts() );

		$this->clearScans();
		TestDataFactory::insertCompletedScan( 'apc', \time() - $interval - ScansBlockedCheck::LATE_SCAN_ALLOWANCE - 60 );
		$this->assertSame( [ 1, 0 ], $this->counts() );
	}

	/**
	 * Run Scans tests the connection for its own button, and then shows the queue's status. One test serves both.
	 */
	public function test_the_connection_is_tested_at_most_once_a_request_whoever_asks() :void {
		$this->installedAgo( ScansBlockedCheck::FIRST_SCAN_ALLOWANCE + 60 );
		$scans = $this->requireController()->comps->scans;

		$this->assertFalse( $scans->getCanScansExecute() );
		$this->assertTrue( ( new ScansBlockedCheck() )->isBlocked() );
		$this->assertNotSame( '', $scans->getStartBlockedMessage() );
		$this->assertSame( 1, $this->requests );
	}

	/**
	 * The test is an HTTP request that can wait out a timeout, and the check runs on every Shield page.
	 */
	public function test_the_connection_is_tested_only_once_a_scan_is_overdue_and_then_not_again_for_a_while() :void {
		$this->installedAgo( 60 );
		( new ScansBlockedCheck() )->isBlocked();
		$this->assertSame( 0, $this->requests );

		$this->installedAgo( ScansBlockedCheck::FIRST_SCAN_ALLOWANCE + 60 );
		$this->assertTrue( ( new ScansBlockedCheck() )->isBlocked() );
		$this->assertTrue( ( new ScansBlockedCheck() )->isBlocked() );
		$this->assertSame( 1, $this->requests );
	}

	public function test_it_is_ignored_like_any_other_todo() :void {
		$this->installedAgo( ScansBlockedCheck::FIRST_SCAN_ALLOWANCE + 60 );
		$this->requireController()->opts->optSet( MaintenanceIssueStateProvider::OPT_KEY, [
			ScansBlocked::SLUG => [ MaintenanceIssueStateProvider::SINGLETON_TOKEN ],
		] )->store();

		$this->assertTrue( ( new MaintenanceIssueStateProvider() )->canBeIgnored( ScansBlocked::SLUG ) );
		$this->assertSame( [ 0, 1 ], $this->counts() );
		$this->assertNotContains( ScansBlocked::SLUG, $this->attentionKeys() );
	}

	private function clearScans() :void {
		Services::WpDb()->doSql( \sprintf( 'DELETE FROM `%s`', self::con()->db_con->scans->getTable() ) );
	}

	private function installedAgo( int $seconds ) :void {
		RuntimeTestState::restoreOptions( [ 'installation_time' => \time() - $seconds ], true );
	}

	private function forgetConnectionTest() :void {
		\delete_transient( $this->requireController()->prefix( ScansBlockedCheck::LOOPBACK_TRANSIENT, '_' ) );
	}

	/**
	 * @return array{int,int} how many are waiting to be done, and how many are ignored
	 */
	private function counts() :array {
		$state = ( new MaintenanceIssueStateProvider() )->buildStates()[ ScansBlocked::SLUG ];
		return [ $state[ 'count' ], $state[ 'ignored_count' ] ];
	}

	/**
	 * @return list<string>
	 */
	private function attentionKeys() :array {
		return \array_column( ( new BuildAttentionItems() )->build()[ 'items' ], 'key' );
	}
}
