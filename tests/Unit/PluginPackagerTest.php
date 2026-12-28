<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit;

use FernleafSystems\ShieldPlatform\Tooling\PluginPackager\PluginPackager;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TempDirLifecycleTrait;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Filesystem\Path;

/**
 * Unit tests for PluginPackager.
 * Focus: Test orchestrator logic that remains in PluginPackager after extraction.
 */
class PluginPackagerTest extends TestCase {

	use TempDirLifecycleTrait;

	private string $projectRoot;

	protected function setUp() :void {
		parent::setUp();
		$this->projectRoot = dirname( dirname( __DIR__ ) );
	}

	protected function tearDown() :void {
		$this->cleanupTrackedTempDirs();
		parent::tearDown();
	}

	private function invokePrivateMethod( object $object, string $methodName, array $args = [] ) {
		$reflection = new ReflectionClass( $object );
		$method = $reflection->getMethod( $methodName );
		$method->setAccessible( true );
		return $method->invokeArgs( $object, $args );
	}

	private function createPackager( ?string $projectRoot = null ) :PluginPackager {
		return new PluginPackager( $projectRoot ?? $this->projectRoot, function ( string $message ) {} );
	}

	// =========================================================================
	// resolveOutputDirectory() - Required parameter validation
	// =========================================================================

	#[\PHPUnit\Framework\Attributes\DataProvider( 'providerInvalidOutputDirectory' )]
	public function testOutputDirectoryRequired( $input ) :void {
		$packager = $this->createPackager();

		$this->expectException( \RuntimeException::class );
		$this->invokePrivateMethod( $packager, 'resolveOutputDirectory', [ $input ] );
	}

	public static function providerInvalidOutputDirectory() :array {
		return [
			'empty string' => [ '' ],
			'null'         => [ null ],
			'whitespace'   => [ '   ' ],
			'quotes only'  => [ '""' ],
		];
	}

	public function testResolveOutputDirectoryCanonicalisesExistingExternalTarget() :void {
		$projectRoot = $this->createTrackedTempDir( 'shield-packager-project-' );
		$target = $this->createTrackedTempDir( 'shield-packager-output-' );
		$packager = $this->createPackager( Path::join( $projectRoot, '.' ) );

		$resolved = $this->invokePrivateMethod( $packager, 'resolveOutputDirectory', [ $target ] );

		$this->assertSame( Path::normalize( (string)\realpath( $target ) ), $resolved );
	}

	public function testResolveOutputDirectoryResolvesNewExternalChildFromNearestRealParent() :void {
		$projectRoot = $this->createTrackedTempDir( 'shield-packager-project-' );
		$parent = $this->createTrackedTempDir( 'shield-packager-output-parent-' );
		$target = Path::join( $parent, 'new-package', 'child' );
		$packager = $this->createPackager( $projectRoot );

		$resolved = $this->invokePrivateMethod( $packager, 'resolveOutputDirectory', [ $target ] );

		$this->assertSame( Path::join( Path::normalize( (string)\realpath( $parent ) ), 'new-package', 'child' ), $resolved );
	}

	public function testResolveOutputDirectoryKeepsInternalTemporaryOutputSupported() :void {
		$projectRoot = $this->createTrackedTempDir( 'shield-packager-project-' );
		$packager = $this->createPackager( $projectRoot );

		$resolved = $this->invokePrivateMethod( $packager, 'resolveOutputDirectory', [ 'tmp/package' ] );

		$this->assertSame( Path::join( Path::normalize( (string)\realpath( $projectRoot ) ), 'tmp', 'package' ), $resolved );
	}

	// =========================================================================
	// resolveOptions() - Option defaults and overrides
	// =========================================================================

	public function testResolveOptionsIncludesPackageDependencyBuildByDefault() :void {
		$packager = $this->createPackager();
		$options = $this->invokePrivateMethod( $packager, 'resolveOptions', [ [] ] );

		$this->assertArrayHasKey( 'package_dependency_build', $options );
		$this->assertTrue( $options[ 'package_dependency_build' ] );
	}

	public function testResolveOptionsAllowsDisablingPackageDependencyBuild() :void {
		$packager = $this->createPackager();
		$options = $this->invokePrivateMethod( $packager, 'resolveOptions', [
			[ 'package_dependency_build' => false ],
		] );

		$this->assertFalse( $options[ 'package_dependency_build' ] );
	}

	public function testResolveOptionsIgnoresLegacyComposerOptionKeys() :void {
		$packager = $this->createPackager();
		$options = $this->invokePrivateMethod( $packager, 'resolveOptions', [
			[
				'composer_root' => false,
				'composer_lib'  => false,
			],
		] );

		$this->assertTrue( $options[ 'composer_install' ] );
		$this->assertArrayNotHasKey( 'composer_root', $options );
		$this->assertArrayNotHasKey( 'composer_lib', $options );
	}

	public function testUpdatePackageFilesSyncsReadmeAndHeaderFromPluginJson() :void {
		$packager = $this->createPackager();
		$tempDir = $this->createTrackedTempDir( 'shield-packager-test-' );

		file_put_contents(
			Path::join( $tempDir, 'plugin.json' ),
			json_encode( [ 'properties' => [ 'version' => '9.8.7' ] ], JSON_PRETTY_PRINT )
		);
		file_put_contents( Path::join( $tempDir, 'readme.txt' ), "Stable tag: 1.0.0\n" );
		file_put_contents(
			Path::join( $tempDir, 'icwp-wpsf.php' ),
			"<?php\n/*\n * Plugin Name: Test\n * Version: 1.0.0\n */\n"
		);

		$this->invokePrivateMethod( $packager, 'updatePackageFiles', [ $tempDir ] );

		$readme = (string)file_get_contents( Path::join( $tempDir, 'readme.txt' ) );
		$pluginHeader = (string)file_get_contents( Path::join( $tempDir, 'icwp-wpsf.php' ) );

		$this->assertStringContainsString( 'Stable tag: 9.8.7', $readme );
		$this->assertStringContainsString( '* Version: 9.8.7', $pluginHeader );
	}

	public function testUpdatePackageFilesFailsWhenPluginJsonVersionMissing() :void {
		$packager = $this->createPackager();
		$tempDir = $this->createTrackedTempDir( 'shield-packager-test-' );

		file_put_contents( Path::join( $tempDir, 'plugin.json' ), json_encode( [ 'properties' => [] ], JSON_PRETTY_PRINT ) );
		file_put_contents( Path::join( $tempDir, 'readme.txt' ), "Stable tag: 1.0.0\n" );
		file_put_contents(
			Path::join( $tempDir, 'icwp-wpsf.php' ),
			"<?php\n/*\n * Plugin Name: Test\n * Version: 1.0.0\n */\n"
		);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'properties.version missing' );

		$this->invokePrivateMethod( $packager, 'updatePackageFiles', [ $tempDir ] );
	}

	public function testComposerInstallRequiresTheCopiedLockfile() :void {
		$tempDir = $this->createTrackedTempDir( 'shield-packager-test-' );
		file_put_contents( Path::join( $tempDir, 'composer.json' ), '{}' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'composer.lock' );
		$this->invokePrivateMethod( $this->createPackager(), 'installComposerDependencies', [ $tempDir ] );
	}

	public function testRemovePackagingOnlyFilesKeepsRuntimeFiles() :void {
		$packager = $this->createPackager();
		$tempDir = $this->createTrackedTempDir( 'shield-packager-test-' );

		mkdir( Path::join( $tempDir, 'bin' ) );
		file_put_contents( Path::join( $tempDir, 'composer.json' ), '{}' );
		file_put_contents( Path::join( $tempDir, 'composer.lock' ), '{}' );
		file_put_contents( Path::join( $tempDir, 'bin', 'patch-plugin-core-api-exception.php' ), '<?php' );
		file_put_contents( Path::join( $tempDir, 'bin', 'runtime-helper.php' ), '<?php' );
		file_put_contents( Path::join( $tempDir, 'icwp-wpsf.php' ), '<?php' );

		$this->invokePrivateMethod( $packager, 'removePackagingOnlyFiles', [ $tempDir ] );

		$this->assertFileExists( Path::join( $tempDir, 'composer.json' ) );
		$this->assertFileDoesNotExist( Path::join( $tempDir, 'composer.lock' ) );
		$this->assertFileDoesNotExist( Path::join( $tempDir, 'bin', 'patch-plugin-core-api-exception.php' ) );
		$this->assertFileExists( Path::join( $tempDir, 'bin', 'runtime-helper.php' ) );
		$this->assertFileExists( Path::join( $tempDir, 'icwp-wpsf.php' ) );
	}

	public function testCleanupFailsWhenTheLockfileCannotBeRemoved() :void {
		$tempDir = $this->createTrackedTempDir( 'shield-packager-test-' );
		mkdir( Path::join( $tempDir, 'composer.lock' ) );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'composer.lock' );
		$this->invokePrivateMethod( $this->createPackager(), 'removePackagingOnlyFiles', [ $tempDir ] );
	}

	public function testReadRequiredStraussPackagesParsesComposerConfig() :void {
		$packager = $this->createPackager();
		$tempDir = $this->createTrackedTempDir( 'shield-packager-test-' );

		file_put_contents(
			Path::join( $tempDir, 'composer.json' ),
			json_encode(
				[
					'extra' => [
						'strauss' => [
							'packages' => [
								' Monolog/Monolog ',
								"\ttwig/twig\t",
								'INVALID-PACKAGE',
								123,
								null,
							],
						],
					],
				],
				JSON_PRETTY_PRINT
			)
		);

		$packages = $this->invokePrivateMethod( $packager, 'readRequiredStraussPackages', [ $tempDir ] );

		$this->assertSame( [ 'monolog/monolog', 'twig/twig' ], $packages );
	}

	public function testReadRequiredStraussPackagesReturnsEmptyOnInvalidJson() :void {
		$packager = $this->createPackager();
		$tempDir = $this->createTrackedTempDir( 'shield-packager-test-' );
		file_put_contents( Path::join( $tempDir, 'composer.json' ), '{ invalid-json' );

		$packages = $this->invokePrivateMethod( $packager, 'readRequiredStraussPackages', [ $tempDir ] );
		$this->assertSame( [], $packages );
	}

	public function testReadRequiredStraussPackagesReturnsEmptyWhenStraussPackagesMissing() :void {
		$packager = $this->createPackager();
		$tempDir = $this->createTrackedTempDir( 'shield-packager-test-' );

		file_put_contents(
			Path::join( $tempDir, 'composer.json' ),
			json_encode(
				[
					'extra' => [
						'strauss' => [],
					],
				],
				JSON_PRETTY_PRINT
			)
		);

		$packages = $this->invokePrivateMethod( $packager, 'readRequiredStraussPackages', [ $tempDir ] );
		$this->assertSame( [], $packages );
	}

	public function testReadRequiredStraussPackagesReturnsEmptyWhenStraussPackagesNotArray() :void {
		$packager = $this->createPackager();
		$tempDir = $this->createTrackedTempDir( 'shield-packager-test-' );

		file_put_contents(
			Path::join( $tempDir, 'composer.json' ),
			json_encode(
				[
					'extra' => [
						'strauss' => [
							'packages' => 'monolog/monolog',
						],
					],
				],
				JSON_PRETTY_PRINT
			)
		);

		$packages = $this->invokePrivateMethod( $packager, 'readRequiredStraussPackages', [ $tempDir ] );
		$this->assertSame( [], $packages );
	}

	public function testReadRequiredStraussPackagesReturnsEmptyWithoutComposerFile() :void {
		$packager = $this->createPackager();
		$tempDir = $this->createTrackedTempDir( 'shield-packager-test-' );

		$packages = $this->invokePrivateMethod( $packager, 'readRequiredStraussPackages', [ $tempDir ] );
		$this->assertSame( [], $packages );
	}
}
