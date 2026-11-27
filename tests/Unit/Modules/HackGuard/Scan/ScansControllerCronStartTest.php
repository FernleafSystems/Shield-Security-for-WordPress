<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\HackGuard\Scan;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\ScansController;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\StartScansResult;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ErrorLogCapture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState
};
use FernleafSystems\Wordpress\Services\Core\General;

class ScansControllerCronStartTest extends BaseUnitTest {

	private array $servicesSnapshot = [];
	private ErrorLogCapture $errorLog;

	protected function setUp() :void {
		parent::setUp();
		$this->errorLog = ErrorLogCapture::start();
		$this->servicesSnapshot = ServicesState::snapshot();
		Functions\when( '__' )->returnArg();
		CronScansControllerTestDouble::$canExecute = true;
		CronScansControllerTestDouble::$isWpCli = false;
		ServicesState::installItems( [
			'service_wpgeneral' => new class extends General {
				public function getIfAutoUpdatesInstalled() :bool {
					return false;
				}

				public function isWpCli() :bool {
					return CronScansControllerTestDouble::$isWpCli;
				}
			},
		] );
	}

	protected function tearDown() :void {
		ServicesState::restore( $this->servicesSnapshot );
		PluginControllerInstaller::reset();
		$this->errorLog->stop();
		parent::tearDown();
	}

	public function test_run_cron_delegates_all_scan_controllers_to_central_start() :void {
		$state = $this->installController();
		$scans = new CronScansControllerTestDouble();

		$scans->runCron();

		$this->assertSame( [ $state->scanCons ], $scans->startCalls );
		$this->assertSame( [ [ 'key' => 'is_scan_cron', 'value' => true ] ], $state->opts->sets );
		$this->assertSame( 1, $state->opts->stores );
		$this->assertSame( [], $this->errorLog->messages() );
	}

	public function test_run_cron_logs_nothing_when_all_requested_scans_are_already_active() :void {
		$state = $this->installController(
			StartScansResult::fromRequested( [ 'afs', 'apc', 'wpv' ] )
				->addResumed( 'afs', 501 )
				->addResumed( 'apc', 502 )
				->addResumed( 'wpv', 503 )
		);
		$scans = new CronScansControllerTestDouble();

		$scans->runCron();

		$this->assertSame( [ $state->scanCons ], $scans->startCalls );
		$this->assertSame( [], $this->errorLog->messages() );
	}

	public function test_run_cron_still_logs_real_start_failures() :void {
		$this->installController(
			StartScansResult::fromRequested( [ 'afs', 'apc', 'wpv' ] )
				->addFailure( 'wpv', StartScansResult::REASON_CREATE_FAILED )
		);
		$scans = new CronScansControllerTestDouble();

		$scans->runCron();

		$this->assertSame( [ 'Shield scan start failures: wpv:create_failed' ], $this->errorLog->messages() );
	}

	public function test_run_cron_skips_scans_when_the_site_cannot_run_them() :void {
		$state = $this->installController();
		CronScansControllerTestDouble::$canExecute = false;
		$scans = new CronScansControllerTestDouble();

		$scans->runCron();

		$this->assertSame( [], $scans->startCalls );
		$this->assertSame( [], $state->opts->sets );
		$this->assertCount( 1, $this->errorLog->messages() );
	}

	/**
	 * WP-CLI processes the scans itself, so a cron run from it needn't connect to the site.
	 */
	public function test_run_cron_from_wp_cli_starts_scans_even_when_the_site_cannot_run_them() :void {
		$state = $this->installController();
		CronScansControllerTestDouble::$canExecute = false;
		CronScansControllerTestDouble::$isWpCli = true;
		$scans = new CronScansControllerTestDouble();

		$scans->runCron();

		$this->assertSame( [ $state->scanCons ], $scans->startCalls );
		$this->assertSame( [], $this->errorLog->messages() );
	}

	private function installController( ?StartScansResult $startResult = null ) :object {
		$opts = new CronStartTestOptions();
		$scanCons = [
			new CronStartTestScanCon( 'afs' ),
			new CronStartTestScanCon( 'apc' ),
			new CronStartTestScanCon( 'wpv' ),
		];

		/** @var Controller $controller */
		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		$controller->opts = $opts;
		$controller->labels = (object)[
			'Name' => 'Shield',
		];

		PluginControllerInstaller::install( $controller );
		CronScansControllerTestDouble::$scanCons = $scanCons;
		CronScansControllerTestDouble::$startResult = $startResult;
		return (object)[
			'opts'     => $opts,
			'scanCons' => $scanCons,
		];
	}
}

class CronScansControllerTestDouble extends ScansController {

	public static array $scanCons = [];
	public static ?StartScansResult $startResult = null;
	public static bool $canExecute = true;
	public static bool $isWpCli = false;

	public array $startCalls = [];

	public function getAllScanCons() :array {
		return self::$scanCons;
	}

	public function getCanScansExecute() :bool {
		return self::$canExecute;
	}

	public function getReasonsScansCantExecute() :array {
		return self::$canExecute ? [] : [ 'reason_not_call_self' ];
	}

	public function startNewScans( array $scans, bool $resetIgnored = false ) :StartScansResult {
		unset( $resetIgnored );
		$this->startCalls[] = $scans;
		return self::$startResult ?? StartScansResult::fromRequested( [ 'afs', 'apc', 'wpv' ] )
											  ->addStarted( 'afs', 31 )
											  ->addStarted( 'apc', 32 )
											  ->addStarted( 'wpv', 33 );
	}
}

class CronStartTestOptions {

	public array $sets = [];

	public int $stores = 0;

	public function optSet( string $key, $value ) :self {
		$this->sets[] = [
			'key'   => $key,
			'value' => $value,
		];
		return $this;
	}

	public function store() :self {
		$this->stores++;
		return $this;
	}
}

class CronStartTestScanCon {

	private string $slug;

	public function __construct( string $slug ) {
		$this->slug = $slug;
	}

	public function getSlug() :string {
		return $this->slug;
	}
}
