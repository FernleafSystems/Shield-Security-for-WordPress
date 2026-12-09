<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Tables\SearchPanes;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\Traffic\BuildSearchPanesData;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState
};
use FernleafSystems\Wordpress\Services\Core\Db;

class TrafficSearchPanesDistinctTest extends BaseUnitTest {

	private array $servicesSnapshot = [];

	private TrafficSearchPanesWpDb $wpDb;

	protected function setUp() :void {
		parent::setUp();
		$this->servicesSnapshot = ServicesState::snapshot();
		$this->wpDb = new TrafficSearchPanesWpDb();
		ServicesState::mergeItems( [ 'service_wpdb' => $this->wpDb ] );

		/** @var Controller $controller */
		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		$controller->db_con = (object)[
			'req_logs' => new class {
				public function getTableSchema() :object {
					return (object)[ 'table' => 'wp_req_logs' ];
				}
			},
		];
		PluginControllerInstaller::install( $controller );
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		ServicesState::restore( $this->servicesSnapshot );
		parent::tearDown();
	}

	public function test_collects_type_and_code_together_and_users_separately() :void {
		$this->wpDb->typeCodeRows = [
			[ 'type' => 'H', 'code' => '200' ],
			[ 'type' => 'H', 'code' => '404' ],
			[ 'type' => 'R', 'code' => '200' ],
		];
		$this->wpDb->uidRows = [ [ 'uid' => '0' ], [ 'uid' => '3' ], [ 'uid' => '12' ] ];

		$builder = $this->builder();
		$expected = [
			'type' => [ 'H', 'R' ],
			'code' => [ '200', '404' ],
			'uid'  => [ '0', '3', '12' ],
		];
		$this->assertSame( $expected, $builder->exposeDistinct() );
		$this->assertSame( $expected, $builder->exposeDistinct() );
		$this->assertCount( 2, $this->wpDb->queries );
	}

	public function test_empty_table_gives_empty_lists() :void {
		$this->assertSame(
			[ 'type' => [], 'code' => [], 'uid' => [] ],
			$this->builder()->exposeDistinct()
		);
	}

	private function builder() :object {
		return new class extends BuildSearchPanesData {
			public function exposeDistinct() :array {
				return $this->getDistinctQueryResult();
			}
		};
	}
}

class TrafficSearchPanesWpDb extends Db {

	public array $typeCodeRows = [];

	public array $uidRows = [];

	public array $queries = [];

	public function selectCustom( $query, $format = 'ARRAY_A' ) {
		$this->queries[] = $query;
		if ( $query === 'SELECT DISTINCT `type`, `code` FROM `wp_req_logs`' ) {
			return $this->typeCodeRows;
		}
		if ( $query === 'SELECT DISTINCT `uid` FROM `wp_req_logs`' ) {
			return $this->uidRows;
		}
		throw new \LogicException( 'Unexpected query: '.$query );
	}
}
