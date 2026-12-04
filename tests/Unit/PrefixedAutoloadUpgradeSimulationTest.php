<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit;

use FernleafSystems\ShieldPlatform\Tooling\PluginPackager\PostStraussCleanup;
use FernleafSystems\ShieldPlatform\Tooling\PluginPackager\SafeDirectoryRemover;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TempDirLifecycleTrait;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TempPathJoinTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

/**
 * Updates a plugin and loads its vendor_prefixed/autoload.php again in the same PHP process, as happens when a site
 * manager updates Shield and reactivates it in one request. Uses real Composer-generated autoloaders from two builds
 * whose loader class names differ, as they do between Shield releases.
 */
class PrefixedAutoloadUpgradeSimulationTest extends TestCase {

	use TempPathJoinTrait;
	use TempDirLifecycleTrait;

	private string $projectRoot;

	private string $tempDir;

	protected function setUp() :void {
		parent::setUp();
		$this->projectRoot = \dirname( \dirname( __DIR__ ) );
		$this->tempDir = $this->createTrackedTempDir( 'shield-prefixed-autoload-upgrade-' );
	}

	protected function tearDown() :void {
		$this->cleanupTrackedTempDirs();
		parent::tearDown();
	}

	public function testUpdateInSameRequestFailsWhenNewBuildIsNotGuarded() :void {
		$site = $this->copyBuild( 'build-one', 'site', false );
		$next = $this->copyBuild( 'build-two', 'next', false );

		$process = $this->runProbe( $site, $next );

		$this->assertNotSame( 0, $process->getExitCode(), $process->getOutput() );
		$this->assertStringContainsString(
			'ComposerAutoloaderInitFixtureBuildTwo',
			$process->getOutput().$process->getErrorOutput()
		);
	}

	public function testUpdateInSameRequestLoadsNewBuildWhenItIsGuarded() :void {
		$site = $this->copyBuild( 'build-one', 'site', false );
		$next = $this->copyBuild( 'build-two', 'next', true );

		$report = $this->probeReport( $site, $next );

		$this->assertSame( [ 'ComposerAutoloaderInitFixtureBuildOne' ], $report[ 'first' ][ 'loader_classes' ] );
		$this->assertSame(
			[ 'ComposerAutoloaderInitFixtureBuildOne', 'ComposerAutoloaderInitFixtureBuildTwo' ],
			$report[ 'second' ][ 'loader_classes' ]
		);
		$this->assertFalse( $report[ 'second' ][ 'same_loader_object' ] );
		$this->assertSame( 'build-one', $report[ 'second' ][ 'alpha_build' ], 'A class loaded before the update stays loaded.' );
		$this->assertSame(
			'build-two',
			$report[ 'second' ][ 'gamma_build' ],
			'A class only the new build\'s loader can find loads, so that loader is registered.'
		);
		$this->assertSame( 'helper', $report[ 'second' ][ 'helper' ] );
	}

	public function testUpdateInSameRequestBetweenGuardedBuildsLoadsNewBuild() :void {
		$site = $this->copyBuild( 'build-one', 'site', true );
		$next = $this->copyBuild( 'build-two', 'next', true );

		$report = $this->probeReport( $site, $next );

		$this->assertSame(
			[ 'ComposerAutoloaderInitFixtureBuildOne', 'ComposerAutoloaderInitFixtureBuildTwo' ],
			$report[ 'second' ][ 'loader_classes' ]
		);
		$this->assertSame( 'build-two', $report[ 'second' ][ 'gamma_build' ] );
		$this->assertSame( 'helper', $report[ 'second' ][ 'helper' ] );
	}

	public function testLoadingGuardedBuildAgainReturnsTheSameLoader() :void {
		$site = $this->copyBuild( 'build-one', 'site', true );

		$report = $this->probeReport( $site, null );

		$this->assertSame( [ 'ComposerAutoloaderInitFixtureBuildOne' ], $report[ 'first' ][ 'loader_classes' ] );
		$this->assertSame( 'build-one', $report[ 'first' ][ 'alpha_build' ] );
		$this->assertSame( 'helper', $report[ 'first' ][ 'helper' ] );
		$this->assertSame( [ 'ComposerAutoloaderInitFixtureBuildOne' ], $report[ 'second' ][ 'loader_classes' ] );
		$this->assertTrue( $report[ 'second' ][ 'same_loader_object' ] );
	}

	private function copyBuild( string $build, string $as, bool $guarded ) :string {
		$dir = $this->tempPath( $as );
		( new Filesystem() )->mirror(
			Path::join( $this->projectRoot, 'tests/fixtures/prefixed-autoload-upgrade', $build ),
			$dir
		);
		if ( $guarded ) {
			( new PostStraussCleanup( new SafeDirectoryRemover( $this->tempDir ), static function () :void {} ) )
				->makePrefixedAutoloadSafeForInPlaceUpgrade( $dir );
		}
		return $dir;
	}

	private function runProbe( string $site, ?string $next ) :Process {
		$args = [
			\PHP_BINARY,
			'-d',
			'display_errors=stderr',
			'-d',
			'opcache.enable_cli=0',
			Path::join( $this->projectRoot, 'tests/fixtures/prefixed-autoload-upgrade/update_probe.php' ),
			'--site='.$site,
		];
		if ( $next !== null ) {
			$args[] = '--next='.$next;
		}
		$process = new Process( $args, $this->projectRoot );
		$process->run();
		return $process;
	}

	private function probeReport( string $site, ?string $next ) :array {
		$process = $this->runProbe( $site, $next );
		$this->assertSame(
			0,
			$process->getExitCode(),
			"Probe exited unexpectedly.\nSTDOUT:\n".$process->getOutput()."\nSTDERR:\n".$process->getErrorOutput()
		);
		$report = \json_decode( \trim( $process->getOutput() ), true );
		$this->assertIsArray( $report, "Probe did not emit JSON.\nSTDOUT:\n".$process->getOutput() );
		return $report;
	}
}
