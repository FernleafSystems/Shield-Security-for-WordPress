<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Controller\Database;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Database\ApplyDeclaredTableIndices;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ActivityLogsMeta\Ops\Handler as ActivityLogsMetaHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState
};
use FernleafSystems\Wordpress\Services\Core\Db;

require_once \dirname( __DIR__, 3 ).'/bootstrap/worpdrive/Wpdb.php';

class ApplyDeclaredTableIndicesTest extends BaseUnitTest {

	private array $servicesSnapshot = [];

	private ApplyDeclaredTableIndicesWpDb $wpDb;

	protected function setUp() :void {
		parent::setUp();
		$this->servicesSnapshot = ServicesState::snapshot();
		$this->wpDb = new ApplyDeclaredTableIndicesWpDb();
		ServicesState::mergeItems( [ 'service_wpdb' => $this->wpDb ] );

		$indices = [
			[ 'key_name' => 'log_ref_meta_key', 'columns' => [ 'log_ref', 'meta_key' ] ],
			[ 'key_name' => 'meta_value_key', 'columns' => [ 'meta_value', 'meta_key' ], 'lengths' => [ 'meta_value' => 100 ] ],
		];
		$handlers = [
			'activity_logs'      => $this->handler( 'at_logs', [ [ 'key_name' => 'event_slug', 'columns' => [ 'event_slug' ] ] ] ),
			'activity_logs_meta' => $this->handler( 'at_meta', $indices ),
			'req_logs'           => $this->handler( 'req_logs', [ [ 'key_name' => 'created_at', 'columns' => [ 'created_at' ] ] ] ),
		];

		/** @var Controller $controller */
		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		$controller->cfg = (object)[ 'properties' => [ 'slug_parent' => 'icwp', 'slug_plugin' => 'wpsf' ] ];
		$controller->db_con = new class( $handlers ) {

			private array $handlers;

			public function __construct( array $handlers ) {
				$this->handlers = $handlers;
			}

			public function getHandlers() :array {
				return $this->handlers;
			}
		};
		PluginControllerInstaller::install( $controller );
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		ServicesState::restore( $this->servicesSnapshot );
		parent::tearDown();
	}

	public function test_adds_missing_indices_to_existing_log_tables_with_a_short_lock_wait() :void {
		$this->wpDb->tables = [
			'wp_icwp_wpsf_at_meta' => [ 'PRIMARY', 'log_ref', 'LOG_REF_META_KEY' ],
			'wp_icwp_wpsf_req_logs' => [ 'PRIMARY' ],
		];

		( new ApplyDeclaredTableIndices() )->all();

		$this->assertSame( [
			'SET SESSION lock_wait_timeout=5',
			'CREATE INDEX `meta_value_key` ON `wp_icwp_wpsf_at_meta` (`meta_value`(100),`meta_key`) ALGORITHM=INPLACE LOCK=NONE',
			'SET SESSION lock_wait_timeout=50',
			'SET SESSION lock_wait_timeout=5',
			'CREATE INDEX `created_at` ON `wp_icwp_wpsf_req_logs` (`created_at`) ALGORITHM=INPLACE LOCK=NONE',
			'SET SESSION lock_wait_timeout=50',
		], $this->wpDb->statements );
		$this->assertSame( [ true ], \array_unique( $this->wpDb->suppressedDuringStatements ) );
		$this->assertFalse( $this->wpDb->suppress_errors );
	}

	public function test_a_failed_build_stops_that_table_and_restores_the_lock_wait() :void {
		$this->wpDb->tables = [ 'wp_icwp_wpsf_at_meta' => [ 'PRIMARY' ] ];
		$this->wpDb->failOn = 'CREATE INDEX `log_ref_meta_key`';

		( new ApplyDeclaredTableIndices() )->all();

		$this->assertSame( [
			'SET SESSION lock_wait_timeout=5',
			'CREATE INDEX `log_ref_meta_key` ON `wp_icwp_wpsf_at_meta` (`log_ref`,`meta_key`) ALGORITHM=INPLACE LOCK=NONE',
			'SET SESSION lock_wait_timeout=50',
		], $this->wpDb->statements );
	}

	public function test_builds_nothing_when_the_lock_wait_cannot_be_shortened() :void {
		$this->wpDb->tables = [ 'wp_icwp_wpsf_at_meta' => [ 'PRIMARY' ] ];
		$this->wpDb->failOn = 'SET SESSION lock_wait_timeout=5';

		( new ApplyDeclaredTableIndices() )->all();

		$this->assertSame( [ 'SET SESSION lock_wait_timeout=5' ], $this->wpDb->statements );
	}

	public function test_builds_nothing_on_a_galera_cluster() :void {
		$this->wpDb->tables = [ 'wp_icwp_wpsf_at_meta' => [ 'PRIMARY' ] ];
		$this->wpDb->wsrepOn = 'ON';

		( new ApplyDeclaredTableIndices() )->all();

		$this->assertSame( [], $this->wpDb->statements );
	}

	private function handler( string $slug, array $indices ) :array {
		return [
			'slug'          => $slug,
			'handler_class' => ActivityLogsMetaHandler::class,
			'def'           => [
				'slug'        => $slug,
				'cols_custom' => [],
				'indices'     => $indices,
			],
		];
	}
}

class ApplyDeclaredTableIndicesWpDb extends Db {

	/** @var array<string, list<string>> existing tables => their index names */
	public array $tables = [];

	public string $wsrepOn = '';

	/** a statement starting with this fails */
	public string $failOn = '';

	/** every statement run, in order */
	public array $statements = [];

	/** whether WordPress error reporting was suppressed as each statement ran */
	public array $suppressedDuringStatements = [];

	public bool $suppress_errors = false;

	private ?\wpdb $fakeWpdb = null;

	public function getPrefix( bool $siteBase = true ) :string {
		return 'wp_';
	}

	public function loadWpdb() :\wpdb {
		if ( $this->fakeWpdb === null ) {
			$this->fakeWpdb = new class( $this ) extends \wpdb {

				private ApplyDeclaredTableIndicesWpDb $db;

				public function __construct( ApplyDeclaredTableIndicesWpDb $db ) {
					$this->db = $db;
				}

				public function suppress_errors( $suppress = true ) {
					$was = $this->db->suppress_errors;
					$this->db->suppress_errors = (bool)$suppress;
					return $was;
				}
			};
		}
		return $this->fakeWpdb;
	}

	public function tableExists( string $table ) :bool {
		return isset( $this->tables[ $table ] );
	}

	public function selectRow( string $query, $format = 'ARRAY_A' ) {
		return $this->wsrepOn === '' ? null : [ 'Variable_name' => 'wsrep_on', 'Value' => $this->wsrepOn ];
	}

	public function selectCustom( $query, $format = 'ARRAY_A' ) {
		\preg_match( '#^SHOW INDEX FROM `(.+)`$#', $query, $m );
		return \array_map( fn( string $name ) => [ 'Key_name' => $name ], $this->tables[ $m[ 1 ] ] );
	}

	public function getVar( $sql ) {
		return '50';
	}

	public function doSql( string $sql ) {
		$this->statements[] = $sql;
		$this->suppressedDuringStatements[] = $this->suppress_errors;
		return $this->failOn !== '' && \str_starts_with( $sql, $this->failOn ) ? false : true;
	}
}
