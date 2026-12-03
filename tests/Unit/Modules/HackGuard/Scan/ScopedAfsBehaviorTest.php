<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\HackGuard\Scan;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Controller\Afs;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\{
	BuildScanItems,
	ScanActionVO
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState,
	WrittenFixtureFiles
};
use FernleafSystems\Wordpress\Services\Core\{
	Fs,
	Plugins,
	Themes
};
use FernleafSystems\Wordpress\Services\Core\VOs\Assets\WpPluginVo;

class ScopedAfsBehaviorTest extends BaseUnitTest {

	use WrittenFixtureFiles;

	private array $servicesSnapshot = [];

	protected function setUp() :void {
		parent::setUp();
		$this->servicesSnapshot = ServicesState::snapshot();
		Functions\when( 'esc_sql' )->alias( static fn( string $value ) :string => \str_replace( "'", "\\'", $value ) );
		Functions\when( 'path_join' )->alias( fn( string $a, string $b ) :string => $this->normalizePath( \rtrim( $a, '/\\' ).'/'.\ltrim( $b, '/\\' ) ) );
		Functions\when( 'trailingslashit' )->alias( fn( string $path ) :string => \rtrim( $this->normalizePath( $path ), '/' ).'/' );
		Functions\when( 'wp_normalize_path' )->alias( fn( string $path ) :string => $this->normalizePath( $path ) );
	}

	protected function tearDown() :void {
		ServicesState::restore( $this->servicesSnapshot );
		PluginControllerInstaller::reset();
		$this->removeWrittenFixtureFiles();
		parent::tearDown();
	}

	public function test_scoped_afs_build_returns_only_the_requested_single_file_plugin() :void {
		$pluginFile = 'single-file.php';
		$pluginPath = $this->normalizePath( WP_PLUGIN_DIR.'/'.$pluginFile );
		$this->writeFile( $pluginPath, "<?php\n" );
		$this->writeFile( $this->normalizePath( WP_PLUGIN_DIR.'/other.php' ), "<?php\n" );

		ServicesState::installItems( [
			'service_wpfs'      => new class extends Fs {
				public function isAccessibleFile( string $file ) :bool {
					return \is_file( $file ) && \is_readable( $file );
				}
			},
			'service_wpplugins' => new class( $pluginFile ) extends Plugins {
				private string $pluginFile;

				public function __construct( string $pluginFile ) {
					$this->pluginFile = $pluginFile;
				}

				public function getPluginAsVo( string $file, bool $reload = false ) :?WpPluginVo {
					unset( $reload );
					return $file === $this->pluginFile ? new ScopedAfsPluginVo( $file ) : null;
				}
			},
			'service_wpthemes'  => new class extends Themes {
				public function getCurrent() {
					return new class {
						public function get_stylesheet_directory() :string {
							return \str_replace( '\\', '/', WP_CONTENT_DIR.'/themes/current-theme' );
						}
					};
				}
			},
		] );

		$this->installController();

		$action = new ScanActionVO();
		$action->scan = 'afs';
		$action->scope_type = 'plugin';
		$action->scope_key = $pluginFile;
		$action->file_exts = [ 'php' ];
		$progressTicks = 0;
		$action->progress_callback = static function () use ( &$progressTicks ) :void {
			$progressTicks++;
		};

		$items = ( new BuildScanItems() )
			->setScanActionVO( $action )
			->run();

		$this->assertSame( [ \base64_encode( $pluginPath ) ], $items );
		$this->assertGreaterThan( 0, $progressTicks );
	}

	public function test_core_scope_builds_wordpress_core_roots() :void {
		$this->installController();

		$action = new ScanActionVO();
		$action->scan = 'afs';
		$action->scope_type = 'core';
		$action->scope_key = 'core';

		$method = new \ReflectionMethod( BuildScanItems::class, 'buildScopedRootDirs' );
		$method->setAccessible( true );
		$rootDirs = $method->invoke( new BuildScanItems(), $action );

		$this->assertRootDirDepth( 1, ABSPATH, $rootDirs );
		$this->assertRootDirDepth( 0, path_join( ABSPATH, WPINC ), $rootDirs );
		$this->assertRootDirDepth( 0, path_join( ABSPATH, 'wp-admin' ), $rootDirs );
	}

	public function test_core_scope_builds_wp_roots_only_when_wproot_area_is_disabled() :void {
		$rootDirs = $this->buildCoreScopedRootDirs( [ 'wp' ] );

		$this->assertArrayNotHasKey( ABSPATH, $rootDirs );
		$this->assertRootDirDepth( 0, path_join( ABSPATH, WPINC ), $rootDirs );
		$this->assertRootDirDepth( 0, path_join( ABSPATH, 'wp-admin' ), $rootDirs );
	}

	public function test_core_scope_builds_wproot_only_when_wp_area_is_disabled() :void {
		$rootDirs = $this->buildCoreScopedRootDirs( [ 'wproot' ] );

		$this->assertSame( [ ABSPATH => 1 ], $rootDirs );
	}

	/**
	 * The plan's gate is getFileScanAreas(), through the option's per-choice access: an area outside the plan
	 * isn't scanned however it was chosen.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'providerAreaEntitlement' )]
	public function test_areas_are_scanned_only_when_the_plan_allows_them( array $allowedAreas, array $expected ) :void {
		$this->installController( [ 'opts' => new class( $allowedAreas ) {
			private array $allowedAreas;

			public function __construct( array $allowedAreas ) {
				$this->allowedAreas = $allowedAreas;
			}

			public function optGet( string $key ) :array {
				unset( $key );
				return [ 'wp', 'malware_php', 'wpcontent', 'wproot' ];
			}

			public function optIs( string $key, $value ) :bool {
				return $key === 'enable_core_file_integrity_scan' && $value === 'Y';
			}

			public function optValueHasAccess( string $key, string $valueKey ) :bool {
				return $key === 'file_scan_areas' && \in_array( $valueKey, $this->allowedAreas, true );
			}
		} ] );
		$afs = new Afs();

		$this->assertSame( $expected, [
			'wp'          => $afs->isScanEnabledWpCore(),
			'malware_php' => $afs->isEnabledMalwareScanPHP(),
			'wpcontent'   => $afs->isScanEnabledWpContent(),
			'wproot'      => $afs->isScanEnabledWpRoot(),
		] );
	}

	public static function providerAreaEntitlement() :array {
		return [
			'core only'  => [
				[ 'wp' ],
				[ 'wp' => true, 'malware_php' => false, 'wpcontent' => false, 'wproot' => false ],
			],
			'all areas'  => [
				[ 'wp', 'malware_php', 'wpcontent', 'wproot' ],
				[ 'wp' => true, 'malware_php' => true, 'wpcontent' => true, 'wproot' => true ],
			],
			'no malware' => [
				[ 'wp', 'wpcontent', 'wproot' ],
				[ 'wp' => true, 'malware_php' => false, 'wpcontent' => true, 'wproot' => true ],
			],
		];
	}

	private function buildCoreScopedRootDirs( array $scanAreas ) :array {
		$this->installController( [], $scanAreas );

		$action = new ScanActionVO();
		$action->scan = 'afs';
		$action->scope_type = 'core';
		$action->scope_key = 'core';

		$method = new \ReflectionMethod( BuildScanItems::class, 'buildScopedRootDirs' );
		$method->setAccessible( true );
		return $method->invoke( new BuildScanItems(), $action );
	}

	private function assertRootDirDepth( int $expectedDepth, string $path, array $rootDirs ) :void {
		$this->assertArrayHasKey( $path, $rootDirs );
		$this->assertSame( $expectedDepth, $rootDirs[ $path ] );
	}

	private function installController(
		array $overrides = [],
		array $fileScanAreas = [ 'plugins', 'themes', 'wp', 'wpcontent', 'wproot', 'malware_php' ]
	) :void {
		/** @var Controller $controller */
		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		$controller->root_file = WP_PLUGIN_DIR.'/shield/shield.php';
		$controller->cfg = (object)[
			'configuration' => new class {
				public function def( string $key ) :array {
					unset( $key );
					return [];
				}
			},
		];
		$controller->opts = new class {
			public function optGet( string $key ) :array {
				unset( $key );
				return [];
			}
		};
		$controller->comps = (object)[
			'license' => new class {
				public function hasValidWorkingLicense() :bool {
					return true;
				}
			},
			'opts_lookup' => new class {
				public function isScanAutoFilterResults() :bool {
					return false;
				}
			},
			'scans' => new class( $fileScanAreas ) {
				private array $fileScanAreas;

				public function __construct( array $fileScanAreas ) {
					$this->fileScanAreas = $fileScanAreas;
				}

				public function AFS() :object {
					return new class( $this->fileScanAreas ) {
						private array $fileScanAreas;

						public function __construct( array $fileScanAreas ) {
							$this->fileScanAreas = $fileScanAreas;
						}

						public function getFileScanAreas() :array {
							return $this->fileScanAreas;
						}

						public function isScanEnabledWpCore() :bool {
							return \in_array( 'wp', $this->fileScanAreas, true );
						}

						public function isScanEnabledWpRoot() :bool {
							return \in_array( 'wproot', $this->fileScanAreas, true );
						}
					};
				}
			},
		];

		foreach ( $overrides as $property => $value ) {
			$controller->{$property} = $value;
		}

		PluginControllerInstaller::install( $controller );
	}

	private function normalizePath( string $path ) :string {
		return \str_replace( '\\', '/', $path );
	}

	private function writeFile( string $path, string $content ) :void {
		$path = $this->normalizePath( $path );
		$dir = \dirname( $path );
		if ( !\is_dir( $dir ) ) {
			@mkdir( $dir, 0777, true );
		}
		\file_put_contents( $path, $content );
		$this->trackWrittenFixtureFile( $path );
	}
}

class ScopedAfsPluginVo extends WpPluginVo {

	public string $file;

	public function __construct( string $file ) {
		$this->file = $file;
	}

	public function getInstallDir() :string {
		return \str_replace( '\\', '/', \rtrim( \dirname( WP_PLUGIN_DIR.'/'.$this->file ), '/\\' ) ).'/';
	}
}
