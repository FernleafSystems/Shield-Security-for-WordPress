<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Controller\Plugin;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	CompiledStore,
	RuleSetStore
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Database\DbCon;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Email\NotificationEmail;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginDelete;
use FernleafSystems\Wordpress\Plugin\Shield\Events\ConsolidateAllEvents;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\ScansBlockedCheck;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TempDirLifecycleTrait;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState,
	UnitTestControllerFactory
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\CacheStore\{
	CacheStoreTestDb,
	CacheStoreTestFs,
	CacheStoreTestRequest,
	CacheStoreWordPressFunctions
};
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\CacheDirHandler;
use FernleafSystems\Wordpress\Services\Core\General;

class PluginDeleteTest extends BaseUnitTest {

	use CacheStoreWordPressFunctions;
	use TempDirLifecycleTrait;

	private CacheStoreTestDb $db;

	private CacheStoreTestFs $fs;

	private array $servicesSnapshot = [];
	private array $deletedTransients = [];
	private array $deletedOptions = [];
	private array $deletedUserMetaForAll = [];

	protected function setUp() :void {
		parent::setUp();
		$this->deletedTransients = [];
		$this->deletedOptions = [];
		$this->deletedUserMetaForAll = [];
		Functions\when( 'delete_transient' )->alias( function ( string $key ) :bool {
			$this->deletedTransients[] = $key;
			return true;
		} );
		Functions\when( 'delete_option' )->alias( function ( string $key ) :bool {
			$this->deletedOptions[] = $key;
			return true;
		} );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'delete_metadata' )->alias(
			function ( string $type, int $objectID, string $key, $value, bool $deleteAll ) :bool {
				if ( $type === 'user' && $objectID === 0 && $deleteAll ) {
					$this->deletedUserMetaForAll[] = $key;
				}
				return true;
			}
		);
		$this->servicesSnapshot = ServicesState::snapshot();
		$this->db = new CacheStoreTestDb( 'wp_install_a_' );
		$this->fs = new CacheStoreTestFs();
		$this->registerCacheStoreWordPressFunctions( $this->fs, $this->makeTempDir( 'fallback' ) );

		ServicesState::installItems( [
			'service_request'   => new CacheStoreTestRequest(),
			'service_wpdb'      => $this->db,
			'service_wpfs'      => $this->fs,
			'service_wpgeneral' => new class extends General {
				public function canUseTransients() :bool {
					return false;
				}
			},
		] );
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		ServicesState::restore( $this->servicesSnapshot );
		$this->cleanupTrackedTempDirs();
		parent::tearDown();
	}

	public function test_run_deletes_only_the_current_external_namespace() :void {
		$sharedParent = $this->makeTempDir( 'shared-parent' );
		$assetCoordinator = new PluginDeleteTestAssetCoordinator();
		$controller = $this->installController( $sharedParent, $assetCoordinator, new PluginDeleteTestSiteQuery() );

		$rootA = $controller->cache_dir_handler->dir();
		$this->assertMatchesRegularExpression( '#/shield-v2-[a-f0-9]{32}$#', $rootA );
		$this->assertSame( $sharedParent, $this->normaliseCacheStorePath( \dirname( $rootA ) ) );

		$this->db->setBasePrefix( 'wp_install_b_' );
		$rootB = ( new CacheDirHandler( '', $sharedParent ) )->dir();
		$this->assertMatchesRegularExpression( '#/shield-v2-[a-f0-9]{32}$#', $rootB );
		$this->assertNotSame( $rootA, $rootB );

		$unsuffixedRoot = $sharedParent.'/shield';
		$legacyRoot = $sharedParent.'/shield-first-example-com';
		foreach ( [ $unsuffixedRoot, $legacyRoot ] as $root ) {
			$this->mkdir( $root );
		}

		$preservedSentinels = [
			$sharedParent.'/parent-sentinel.txt',
			$rootB.'/sibling-sentinel.txt',
			$unsuffixedRoot.'/unsuffixed-sentinel.txt',
			$legacyRoot.'/legacy-sentinel.txt',
		];
		foreach ( $preservedSentinels as $sentinel ) {
			\file_put_contents( $sentinel, 'preserve' );
		}
		\file_put_contents( $rootA.'/current-sentinel.txt', 'delete' );

		$this->db->setBasePrefix( 'wp_install_a_' );
		$controller->cache_dir_handler = new CacheDirHandler( '', $sharedParent );

		( new PluginDelete() )->run();

		$this->assertNotEmpty( $this->db->droppedTables );
		$this->assertContains(
			$controller->prefix( ConsolidateAllEvents::GUARD_TRANSIENT ),
			$this->deletedTransients
		);
		$this->assertSame( 1, $assetCoordinator->deletions );
		$this->assertDirectoryDoesNotExist( $rootA );
		foreach ( [ $sharedParent, $rootB, $unsuffixedRoot, $legacyRoot ] as $preservedRoot ) {
			$this->assertDirectoryExists( $preservedRoot );
		}
		foreach ( $preservedSentinels as $sentinel ) {
			$this->assertFileExists( $sentinel );
		}
	}

	public function test_run_deletes_every_table_and_everything_kept_outside_them() :void {
		$siteQuery = new PluginDeleteTestSiteQuery();
		$controller = $this->installController(
			$this->makeTempDir( 'shared-parent' ),
			new PluginDeleteTestAssetCoordinator(),
			$siteQuery
		);

		( new PluginDelete() )->run();

		// Every table Shield has, so that one added later can't be left out.
		$this->assertCount( 1, $this->db->droppedTables );
		$this->assertEqualsCanonicalizing(
			\array_keys( DbCon::MAP ),
			\explode( '`,`', $this->db->droppedTables[ 0 ] )
		);
		$this->assertSame( 1, $siteQuery->deletions );
		$this->assertContains( $controller->prefix( 'sidebar_shortcuts' ), $this->deletedOptions );
		$this->assertContains( $controller->prefix( 'sidebar_shortcuts_synced' ), $this->deletedOptions );
		foreach ( [ 'importexport_client_observation', 'importexport_unassociated_rejection' ] as $observation ) {
			$this->assertContains( $controller->prefix( $observation, '_' ), $this->deletedOptions );
		}
		foreach ( [ RuleSetStore::OPTION, CompiledStore::OPTION ] as $ruleSet ) {
			$this->assertContains( $controller->prefix( $ruleSet ), $this->deletedOptions );
		}
		$this->assertSame(
			[ $controller->prefix( 'meta' ), $controller->prefix( 'meta-version' ) ],
			$this->deletedUserMetaForAll
		);
		$this->assertContains( $controller->prefix( ScansBlockedCheck::LOOPBACK_TRANSIENT, '_' ), $this->deletedTransients );
		$this->assertContains( NotificationEmail::FAILURES_TRANSIENT, $this->deletedTransients );
	}

	private function installController(
		string $sharedParent,
		PluginDeleteTestAssetCoordinator $assetCoordinator,
		PluginDeleteTestSiteQuery $siteQuery
	) :Controller {
		return UnitTestControllerFactory::install( null, null, (object)[
			'cfg'               => (object)[
				'paths'      => [
					'cache' => 'shield',
				],
				'properties' => [
					'slug_parent' => 'icwp',
					'slug_plugin' => 'wpsf',
				],
			],
			'labels'            => (object)[
				'Name' => 'Shield',
			],
			'opts'              => new class {
				public function delete() :void {
				}
			},
			'comps'             => (object)[
				'asset_coordinator' => $assetCoordinator,
				'site_query'        => $siteQuery,
			],
			'db_con'            => $this->newDbCon(),
			'cache_dir_handler' => new CacheDirHandler( '', $sharedParent ),
		] );
	}

	private function newDbCon() :object {
		$dbCon = new class extends \stdClass {
			public function reset() :void {
			}
		};

		foreach ( \array_keys( DbCon::MAP ) as $table ) {
			$dbCon->{$table} = new PluginDeleteTestDbHandler( $table );
		}

		return $dbCon;
	}

	private function makeTempDir( string $suffix ) :string {
		return $this->normaliseCacheStorePath(
			$this->createTrackedTempDir( 'cache-plugin-delete-'.$suffix.'-' )
		);
	}

	private function mkdir( string $dir ) :void {
		if ( !\is_dir( $dir ) ) {
			@\mkdir( $dir, 0777, true );
		}
	}
}

class PluginDeleteTestAssetCoordinator {

	public int $deletions = 0;

	public function deleteState() :void {
		$this->deletions++;
	}
}

class PluginDeleteTestSiteQuery {

	public int $deletions = 0;

	public function deleteState() :void {
		$this->deletions++;
	}
}

class PluginDeleteTestDbHandler {

	private string $table;

	public function __construct( string $table ) {
		$this->table = $table;
	}

	public static function GetTableReadyCache() :object {
		return new class {
			public function setReady( object $schema, bool $ready ) :void {
				unset( $schema, $ready );
			}
		};
	}

	public function getTableSchema() :object {
		return (object)[
			'table' => $this->table,
		];
	}
}
