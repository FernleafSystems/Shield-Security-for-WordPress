<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Scans\Afs;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Controller\Afs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\ScansController;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\NoiseRulesFixture;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\{
	BuildScanAction,
	ScanActionVO
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginControllerInstaller;

class BuildScanActionCoverageTest extends BaseUnitTest {

	protected function setUp() :void {
		parent::setUp();
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => $value );
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_coverage_family_contract_is_exact_and_ordered() :void {
		$this->assertSame( [
			'core_integrity',
			'plugin_integrity',
			'theme_integrity',
			'wproot_unidentified',
			'wpcontent_unidentified',
			'malware',
		], ScanActionVO::COVERAGE_FAMILIES );
	}

	/**
	 * @param array<string,bool> $enabled
	 * @param list<string> $expected
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provideScopeCoverage' )]
	public function test_build_derives_ordered_coverage_from_scope_and_enabled_scanners(
		string $scopeType,
		array $enabled,
		array $expected
	) :void {
		$fixture = new NoiseRulesFixture();
		$this->installController( $enabled, $fixture );
		$requests = 0;
		$body = $fixture->signed();
		Functions\when( 'wp_remote_get' )->alias( static function () use ( &$requests, $body ) {
			$requests++;
			return [ 'body' => $body ];
		} );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $response ) => $response[ 'body' ] );
		delete_option( NoiseRulesFixture::OPTION );
		$action = new ScanActionVO();
		$action->scope_type = $scopeType;
		$action->created_at = 1;

		( new CoverageOnlyBuildScanAction() )
			->setScanActionVO( $action )
			->build();

		$this->assertSame( $expected, $action->coverage_families );
		$refresh = $enabled[ 'malware' ] || $enabled[ 'wpcontent' ];
		$this->assertSame( $refresh ? 1 : 0, $requests );
		$this->assertSame( $refresh ? $body : false, get_option( NoiseRulesFixture::OPTION ) );
	}

	#[\PHPUnit\Framework\Attributes\TestWith( [ false ] )]
	#[\PHPUnit\Framework\Attributes\TestWith( [ true ] )]
	public function test_scan_setup_continues_offline_with_only_the_previously_cached_rules( bool $hasCache ) :void {
		$fixture = new NoiseRulesFixture();
		$this->installController( self::provideScopeCoverage()[ 'full' ][ 1 ], $fixture );
		delete_option( NoiseRulesFixture::OPTION );
		$cached = $hasCache ? $fixture->signed() : false;
		if ( $hasCache ) {
			update_option( NoiseRulesFixture::OPTION, $cached );
		}
		$attempts = 0;
		Functions\when( 'wp_remote_get' )->alias( static function () use ( &$attempts ) {
			$attempts++;
			throw new \RuntimeException( 'Transport failed' );
		} );
		$action = new ScanActionVO();
		$action->scope_type = 'full';
		$action->created_at = 1;
		( new CoverageOnlyBuildScanAction() )->setScanActionVO( $action )->build();
		$this->assertSame( 1, $attempts );
		$this->assertSame( $cached, get_option( NoiseRulesFixture::OPTION ) );
		$this->assertSame( $hasCache, $fixture->client()->forFile( 'test.php' )->matches( 'SHIELD_TEST_MALWARE_MARKER' ) );
	}

	public static function provideScopeCoverage() :array {
		$all = [
			'core'      => true,
			'plugin'    => true,
			'theme'     => true,
			'wproot'    => true,
			'wpcontent' => true,
			'malware'   => true,
		];

		return [
			'full' => [
				'full',
				$all,
				ScanActionVO::COVERAGE_FAMILIES,
			],
			'plugin' => [
				'plugin',
				$all,
				[
					ScanActionVO::COVERAGE_FAMILY_PLUGIN_INTEGRITY,
					ScanActionVO::COVERAGE_FAMILY_MALWARE,
				],
			],
			'theme' => [
				'theme',
				$all,
				[
					ScanActionVO::COVERAGE_FAMILY_THEME_INTEGRITY,
					ScanActionVO::COVERAGE_FAMILY_MALWARE,
				],
			],
			'core' => [
				'core',
				$all,
				[
					ScanActionVO::COVERAGE_FAMILY_CORE_INTEGRITY,
				],
			],
			'no enabled family' => [
				'full',
				\array_fill_keys( \array_keys( $all ), false ),
				[],
			],
			'disabled families omitted in stable order' => [
				'full',
				\array_merge( $all, [
					'plugin'  => false,
					'wproot'  => false,
					'malware' => false,
				] ),
				[
					ScanActionVO::COVERAGE_FAMILY_CORE_INTEGRITY,
					ScanActionVO::COVERAGE_FAMILY_THEME_INTEGRITY,
					ScanActionVO::COVERAGE_FAMILY_WPCONTENT_UNIDENTIFIED,
				],
			],
		];
	}

	/**
	 * @param array<string,bool> $enabled
	 */
	private function installController( array $enabled, NoiseRulesFixture $fixture ) :void {
		/** @var Controller $controller */
		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		$controller->cfg = new class {
			public object $configuration;

			public function __construct() {
				$this->configuration = $this;
			}

			public function version() :string {
				return 'test';
			}

			public function def( string $key ) :array {
				return [ 'php' ];
			}
		};
		$afs = $this->createStub( Afs::class );
		$afs->method( 'isScanEnabledWpCore' )->willReturn( $enabled[ 'core' ] );
		$afs->method( 'isScanEnabledPlugins' )->willReturn( $enabled[ 'plugin' ] );
		$afs->method( 'isScanEnabledThemes' )->willReturn( $enabled[ 'theme' ] );
		$afs->method( 'isScanEnabledWpRoot' )->willReturn( $enabled[ 'wproot' ] );
		$afs->method( 'isScanEnabledWpContent' )->willReturn( $enabled[ 'wpcontent' ] );
		$afs->method( 'isEnabledMalwareScanPHP' )->willReturn( $enabled[ 'malware' ] );
		$scans = $this->getMockBuilder( ScansController::class )
					  ->onlyMethods( [ 'AFS', 'newNoiseRules' ] )
					  ->getMock();
		$scans->method( 'AFS' )->willReturn( $afs );
		$scans->method( 'newNoiseRules' )->willReturn( $fixture->client() );
		$controller->comps = (object)[ 'scans' => $scans ];

		PluginControllerInstaller::install( $controller );
	}
}

class CoverageOnlyBuildScanAction extends BuildScanAction {

	protected function buildScanItems() {
	}
}
