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
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\ScansController;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\{
	Processing\FileScanOptimiser,
	ScanActionVO
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TempDirLifecycleTrait;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState,
	WrittenFixtureFiles
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\CacheStore\CacheStoreTestCacheDir;
use FernleafSystems\Wordpress\Services\Core\{
	Fs,
	Request
};

class ScansControllerDailyCronTest extends BaseUnitTest {

	use TempDirLifecycleTrait;
	use WrittenFixtureFiles;

	private array $servicesSnapshot = [];

	protected function setUp() :void {
		parent::setUp();
		$this->servicesSnapshot = ServicesState::snapshot();
		Functions\when( 'path_join' )->alias( fn( string $a, string $b ) :string => $this->normalisePath( \rtrim( $a, '/\\' ).'/'.\ltrim( $b, '/\\' ) ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) :string => \json_encode( $data ) );
		Functions\when( 'wp_normalize_path' )->alias( fn( string $path ) :string => $this->normalisePath( $path ) );
		Functions\when( 'untrailingslashit' )->alias( fn( string $path ) :string => \rtrim( $this->normalisePath( $path ), '/' ) );
	}

	protected function tearDown() :void {
		ServicesState::restore( $this->servicesSnapshot );
		PluginControllerInstaller::reset();
		$this->removeWrittenFixtureFiles();
		$this->cleanupTrackedTempDirs();
		parent::tearDown();
	}

	public function test_daily_cron_cleans_stale_optimiser_cache_on_non_sunday() :void {
		$cacheDir = $this->makeTempDir( 'cache' );
		$request = new ScansDailyCronRequest( gmmktime( 12, 0, 0, 4, 7, 2024 ) );
		$this->installEnvironment( $cacheDir, $request );
		$old = $this->writeFile( ABSPATH.'wp-content/uploads/cron-old.php', '<?php old_clean();' );
		$fresh = $this->writeFile( ABSPATH.'wp-content/uploads/cron-fresh.php', '<?php fresh_clean();' );
		$action = $this->newAction();
		$optimiser = new FileScanOptimiser();

		$optimiser->recordCleanMalwareVerdict( $old, $action );
		$request->now = gmmktime( 12, 0, 0, 4, 9, 2024 );
		$optimiser->recordCleanMalwareVerdict( $fresh, $action );
		$this->assertTrue( $optimiser->hasCleanMalwareVerdict( $old, $action ) );
		$this->assertTrue( $optimiser->hasCleanMalwareVerdict( $fresh, $action ) );

		$request->now = gmmktime( 12, 0, 0, 4, 15, 2024 );
		( new ScansController() )->runDailyCron();

		$this->assertFalse( $optimiser->hasCleanMalwareVerdict( $old, $action ) );
		$this->assertTrue( $optimiser->hasCleanMalwareVerdict( $fresh, $action ) );
	}

	public function test_first_scan_set_on_the_day_clocks_go_forward_keeps_its_start_hour() :void {
		// Noon in London on 31 March 2024: the clocks went from 01:00 to 02:00 that morning.
		ServicesState::installItems( [ 'service_request' => new ScansDailyCronRequest( gmmktime( 11, 0, 0, 3, 31, 2024 ) ) ] );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'Europe/London' ) );
		Functions\when( 'wp_rand' )->returnArg( 1 );

		// Starts at 01:01, which didn't exist on 31 March, so the first scan is 01:01 BST on 1 April.
		$this->assertSame( gmmktime( 0, 1, 0, 4, 1, 2024 ), ( new ScansController() )->getFirstRunTimestamp() );
	}

	private function installEnvironment( string $cacheDir, ScansDailyCronRequest $request ) :void {
		ServicesState::installItems( [
			'service_request' => $request,
			'service_wpfs'    => new ScansDailyCronFs(),
		] );

		/** @var Controller $controller */
		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		$controller->cache_dir_handler = new CacheStoreTestCacheDir( $cacheDir );
		PluginControllerInstaller::install( $controller );
	}

	private function newAction() :ScanActionVO {
		$action = new ScanActionVO();
		$action->scan = 'afs';
		$action->file_exts = [ 'php' ];
		$action->patterns_raw = [ 'bad_token' ];
		$action->patterns_iraw = [];
		$action->patterns_regex = [];
		$action->patterns_functions = [];
		$action->patterns_keywords = [];
		return $action;
	}

	private function writeFile( string $path, string $content ) :string {
		$path = $this->normalisePath( $path );
		if ( !\is_dir( \dirname( $path ) ) ) {
			@\mkdir( \dirname( $path ), 0777, true );
		}
		\file_put_contents( $path, $content );
		return $this->trackWrittenFixtureFile( $path );
	}

	private function makeTempDir( string $suffix ) :string {
		return $this->normalisePath( $this->createTrackedTempDir( 'shield-scans-daily-cron-'.$suffix.'-' ) );
	}

	private function normalisePath( string $path ) :string {
		return \str_replace( '\\', '/', $path );
	}
}

class ScansDailyCronRequest extends Request {
	public int $now;

	public function __construct( int $now ) {
		$this->now = $now;
	}

	public function ts( bool $update = true ) :int {
		unset( $update );
		return $this->now;
	}
}

class ScansDailyCronFs extends Fs {
	public function isAccessibleFile( string $file ) :bool {
		return \is_file( $file ) && \is_readable( $file );
	}

	public function getAllFilesInDir( $dir, $includeDirs = true ) {
		unset( $includeDirs );
		return \is_dir( $dir ) ? \array_map(
			static fn( \SplFileInfo $item ) :string => $item->getPathname(),
			\iterator_to_array( new \FilesystemIterator( $dir, \FilesystemIterator::SKIP_DOTS ) )
		) : [];
	}

	public function isDir( string $path ) :bool {
		return \is_dir( $path );
	}

	public function mkdir( $path ) {
		return \is_dir( $path ) || @\mkdir( $path, 0777, true );
	}

	public function deleteDir( $dir ) {
		return @\rmdir( $dir );
	}
}
