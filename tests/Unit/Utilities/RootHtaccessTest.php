<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Utilities;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState
};
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\RootHtaccess;
use FernleafSystems\Wordpress\Services\Core\General;

class RootHtaccessTest extends BaseUnitTest {

	private array $actions = [];
	private array $servicesSnapshot = [];
	private RootHtaccessGeneralStub $general;

	protected function setUp() :void {
		parent::setUp();
		$this->servicesSnapshot = ServicesState::snapshot();
		Functions\when( 'add_action' )->alias( function ( string $hook ) :bool {
			$this->actions[] = $hook;
			return true;
		} );

		$this->general = new RootHtaccessGeneralStub();
		ServicesState::installItems( [ 'service_wpgeneral' => $this->general ] );
		PluginControllerInstaller::install( new class extends Controller {
			public function __construct() {
			}

			public function prefix( string $suffix = '', string $glue = '-' ) :string {
				return 'shield'.( $suffix === '' ? '' : $glue.$suffix );
			}
		} );
	}

	protected function tearDown() :void {
		ServicesState::restore( $this->servicesSnapshot );
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_request_that_is_not_cron_reads_no_transient_and_adds_no_hooks() :void {
		$this->general->cron = false;

		( new RootHtaccess() )->execute();

		$this->assertSame( 0, $this->general->transientReads );
		$this->assertSame( [], $this->actions );
	}

	public function test_cron_with_no_recent_check_adds_the_cron_hooks() :void {
		$this->general->cron = true;

		( new RootHtaccess() )->execute();

		$this->assertSame( 1, $this->general->transientReads );
		$this->assertContains( 'shield-daily_cron', $this->actions );
	}

	public function test_cron_after_a_recent_check_adds_no_hooks() :void {
		$this->general->cron = true;
		$this->general->transient = 1;

		( new RootHtaccess() )->execute();

		$this->assertSame( [], $this->actions );
	}
}

class RootHtaccessGeneralStub extends General {

	public bool $cron = false;

	/** @var mixed */
	public $transient = false;

	public int $transientReads = 0;

	public function isCron() :bool {
		return $this->cron;
	}

	public function canUseTransients() :bool {
		return true;
	}

	public function getTransient( $sKey ) {
		$this->transientReads++;
		return $this->transient;
	}
}
