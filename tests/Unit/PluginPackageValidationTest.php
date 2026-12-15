<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit;

use FernleafSystems\ShieldPlatform\Tooling\PluginPackager\ProcessorComponentReferenceVerifier;
use FernleafSystems\ShieldPlatform\Tooling\PluginPackager\TwigTemplateReferenceVerifier;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\PluginPathsTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

/**
 * Tests to validate the plugin package structure after build
 */
class PluginPackageValidationTest extends TestCase {

	use PluginPathsTrait;

	/**
	 * @var string The path to the packaged plugin (set via environment variable)
	 */
	private string $packagePath;

	protected function setUp() :void {
		parent::setUp();
		
		$packageMode = $this->isTestingPackage();
		$this->packagePath = $this->getPluginRoot();
		
		if ( !$packageMode ) {
			$this->markTestSkipped( 'Package validation runs only when SHIELD_PACKAGE_PATH points to a built package.' );
		}
		
		if ( !is_dir( $this->packagePath ) ) {
			$this->markTestSkipped( 'Package directory not found: ' . $this->packagePath );
		}
	}

	/**
	 * Test that development files are NOT included in the package
	 */
	public function testDevelopmentFilesExcluded() :void {
		$excludedItems = [
			'.github',
			'tests',
			'tests/fixtures/runtime',
			'tests/fixtures/popular-plugin-compat',
			'tests/fixtures/upgrade-public',
			'tests/docker/docker-compose.upgrade-public.yml',
			'tests/Unit/PopularPluginsCompatibilityManifestTest.php',
			'tests/Unit/PopularPluginsCompatibilityTestLaneTest.php',
			'tests/Unit/PackageRuntimeLogScannerTest.php',
			'tests/Unit/PublicUpgradeArtifactsTest.php',
			'tests/Unit/PublicUpgradePackageZipMetadataReaderTest.php',
			'tests/Unit/PublicUpgradePackageZipResolverTest.php',
			'tests/Unit/PublicUpgradeTestLaneTest.php',
			'tests/Unit/PublicUpgradeUpdateProviderFixtureTest.php',
			'test-results',
			'infrastructure/src/Tooling/Cli/Command/TestPopularPluginsCommand.php',
			'infrastructure/src/Tooling/Cli/Command/TestUpgradePublicCommand.php',
			'infrastructure/src/Tooling/Testing/PackageRuntimeTestFailureException.php',
			'infrastructure/src/Tooling/Testing/PackageRuntimeLogScanner.php',
			'infrastructure/src/Tooling/Testing/PopularPluginsBaselineFailureException.php',
			'infrastructure/src/Tooling/Testing/PopularPluginsCompatibilityArtifacts.php',
			'infrastructure/src/Tooling/Testing/PopularPluginsCompatibilityTestLane.php',
			'infrastructure/src/Tooling/Testing/PublicUpgradeArtifacts.php',
			'infrastructure/src/Tooling/Testing/PublicUpgradePackageZipMetadata.php',
			'infrastructure/src/Tooling/Testing/PublicUpgradePackageZipMetadataReader.php',
			'infrastructure/src/Tooling/Testing/PublicUpgradePackageZipResolver.php',
			'infrastructure/src/Tooling/Testing/PublicUpgradeTestFailureException.php',
			'infrastructure/src/Tooling/Testing/PublicUpgradeTestLane.php',
			'infrastructure/src/Tooling/Testing/PublicUpgradeVersionGateException.php',
			'infrastructure/src/Tooling/Testing/WordPressPackageRuntimeArtifacts.php',
			'infrastructure/src/Tooling/Testing/WordPressPackageRuntimeHarness.php',
			'tmp/popular-plugin-compat',
			'tmp/upgrade-public',
			'bin/patch-plugin-core-api-exception.php',
			'bin/install-wp-tests.sh',
			'playwright.config.js',
			'phpstan-baseline.neon',
			'phpstan.neon.dist',
			'phpstan.package.neon.dist',
			'phpstan.tooling.neon.dist',
			'phpunit.xml',
			'plugin_'.'autoload.php',
			'composer.lock',
			'vendor/bin',
			'vendor/monolog',
			'vendor/twig',
			'vendor_prefixed/autoload-files.php',
		];

		foreach ( $excludedItems as $item ) {
			$path = Path::join( $this->packagePath, $item );
			$this->assertFileDoesNotExist(
				$path,
				"Development file/directory should not be in package: $item"
			);
		}
	}

	public function testPackagedCrawlerVerificationToleratesDisabledDnsFunctions() :void {
		$script = <<<'PHP'
require 'vendor/autoload.php';
use FernleafSystems\Wordpress\Services\Utilities\Net\DNS;
echo json_encode( [
	DNS::MissingVerificationFunctions( 4 ),
	DNS::MissingVerificationFunctions( 6 ),
	DNS::ForwardAll( 'crawler.invalid', 4 ),
	DNS::ForwardAll( 'crawler.invalid', 6 ),
	DNS::Reverse( '192.0.2.1' ),
] );
PHP;
		$process = new Process( [
			\PHP_BINARY, '-d', 'disable_functions=gethostbynamel,gethostbyname,gethostbyaddr,dns_get_record', '-r', $script,
		], $this->packagePath );
		$process->mustRun();
		$this->assertSame( [
			[ 'gethostbyaddr', 'gethostbynamel' ],
			[ 'gethostbyaddr', 'dns_get_record' ],
			[], [], '',
		], \json_decode( $process->getOutput(), true ) );
	}

	/**
	 * WordPress.org's Plugin Check expects composer.json alongside a Composer vendor directory.
	 */
	public function testComposerJsonShippedWithVendor() :void {
		$this->assertDirectoryExists( Path::join( $this->packagePath, 'vendor' ) );
		$this->assertFileExists( Path::join( $this->packagePath, 'composer.json' ) );
	}

	/**
	 * Test that the main plugin file has correct header
	 */
	public function testPluginHeaderValid() :void {
		$pluginFile = Path::join( $this->packagePath, 'icwp-wpsf.php' );
		$this->assertFileExists( $pluginFile );
		
		$content = file_get_contents( $pluginFile );
		
		// Check for required plugin headers
		$this->assertStringContainsString( 'Plugin Name:', $content );
		$this->assertStringContainsString( 'Version:', $content );
		$this->assertStringContainsString( 'Description:', $content );
		$this->assertStringContainsString( 'Author:', $content );
	}

	public function testPackagedMetadataVersionsAreConsistent() :void {
		$pluginJsonFile = Path::join( $this->packagePath, 'plugin.json' );
		$pluginFile = Path::join( $this->packagePath, 'icwp-wpsf.php' );
		$readmeFile = Path::join( $this->packagePath, 'readme.txt' );

		$this->assertFileExists( $pluginJsonFile );
		$this->assertFileExists( $pluginFile );
		$this->assertFileExists( $readmeFile );

		$pluginJson = json_decode( (string)file_get_contents( $pluginJsonFile ), true );
		$this->assertIsArray( $pluginJson );
		$this->assertArrayHasKey( 'properties', $pluginJson );
		$this->assertIsArray( $pluginJson[ 'properties' ] );
		$this->assertArrayHasKey( 'version', $pluginJson[ 'properties' ] );
		$configVersion = $pluginJson[ 'properties' ][ 'version' ];
		$this->assertIsString( $configVersion );
		$this->assertNotSame( '', trim( $configVersion ) );

		$pluginHeader = (string)file_get_contents( $pluginFile );
		$readme = (string)file_get_contents( $readmeFile );

		$this->assertMatchesRegularExpression(
			'/^\s*\*\s*Version:\s*'.preg_quote( $configVersion, '/' ).'\s*$/m',
			$pluginHeader
		);
		$this->assertMatchesRegularExpression(
			'/^Stable tag:\s*'.preg_quote( $configVersion, '/' ).'\s*$/m',
			$readme
		);
	}

	public function testPackagedTwigStaticReferencesResolve() :void {
		$templateRoot = $this->getPluginFilePath( 'templates/twig' );
		$this->assertFileExistsWithDebug( $templateRoot, 'Package should include Twig templates.' );
		$this->assertDirectoryExists( $templateRoot );

		$verifier = new TwigTemplateReferenceVerifier();
		$missingReferences = $verifier->findMissingReferences( $templateRoot );

		$this->assertSame(
			[],
			$missingReferences,
			'Packaged Twig static references should resolve: '.$verifier->formatMissingReferences( $missingReferences )
		);
	}

	public function testPackagedProcessorComponentReferencesAreMapped() :void {
		$processor = $this->getPluginFilePath( 'src/Modules/Plugin/Processor.php' );
		$componentLoader = $this->getPluginFilePath( 'src/Components/ComponentLoader.php' );
		$this->assertFileExistsWithDebug( $processor, 'Package should include Processor.php.' );
		$this->assertFileExistsWithDebug( $componentLoader, 'Package should include ComponentLoader.php.' );

		$verifier = new ProcessorComponentReferenceVerifier();
		$missingKeys = $verifier->findMissingComponentKeys( $processor, $componentLoader );

		$this->assertSame(
			[],
			$missingKeys,
			'Packaged Processor component references should be mapped: '.$verifier->formatMissingKeys( $missingKeys )
		);
	}

	public function testPackagedComponentLoaderMappedClassFilesExist() :void {
		$componentLoader = $this->getPluginFilePath( 'src/Components/ComponentLoader.php' );
		$this->assertFileExistsWithDebug( $componentLoader, 'Package should include ComponentLoader.php.' );

		$verifier = new ProcessorComponentReferenceVerifier();
		$missingClassFiles = $verifier->findMissingComponentClassFiles( $componentLoader, $this->packagePath );

		$this->assertSame(
			[],
			$missingClassFiles,
			'Packaged ComponentLoader mapped class files should exist: '.$verifier->formatMissingClassFiles( $missingClassFiles )
		);
	}

	/**
	 * Test package file permissions (when applicable)
	 */
	public function testFilePermissions() :void {
		// Skip on Windows
		if ( PHP_OS_FAMILY === 'Windows' ) {
			$this->markTestSkipped( 'File permission tests not applicable on Windows' );
		}
		
		$mainPluginFile = Path::join( $this->packagePath, 'icwp-wpsf.php' );
		if ( file_exists( $mainPluginFile ) ) {
			$perms = fileperms( $mainPluginFile );
			$this->assertTrue(
				($perms & 0644) === 0644,
				'Main plugin file should be readable'
			);
		}
	}
}
