<?php declare( strict_types=1 );

namespace FernleafSystems\ShieldPlatform\Tooling\PluginPackager;

use FernleafSystems\ShieldPlatform\Tooling\ConfigMerger;
use Symfony\Component\Filesystem\Exception\InvalidArgumentException;
use Symfony\Component\Filesystem\Path;

/**
 * Orchestrates plugin packaging by coordinating specialized components.
 */
class PluginPackager {

	private string $projectRoot;

	private string $straussVersion = '';

	private ?string $straussForkRepo = null;

	private ?string $straussForkBranch = null;

	/** @var callable */
	private $logger;

	private CommandRunner $commandRunner;

	private SafeDirectoryRemover $directoryRemover;

	private PluginFileCopier $fileCopier;

	private VersionUpdater $versionUpdater;

	private PostStraussCleanup $postStraussCleanup;

	private LegacyPathCompatibilityPlan $legacyPathCompatibilityPlan;

	private LegacyPathDuplicator $legacyPathDuplicator;

	private PackageVerifier $packageVerifier;

	public function __construct( ?string $projectRoot = null, ?callable $logger = null ) {
		$root = $projectRoot ?? $this->detectProjectRoot();
		$realRoot = $root === '' ? false : \realpath( $root );
		if ( $realRoot === false || !\is_dir( $realRoot ) ) {
			throw new \RuntimeException( 'Unable to determine project root.' );
		}
		$this->projectRoot = Path::normalize( $realRoot );
		$this->logger = $logger ?? static function ( string $message ) :void {
			echo $message.PHP_EOL;
		};

		// Initialize extracted dependencies
		$this->commandRunner = new CommandRunner( $this->projectRoot, $this->logger );
		$this->directoryRemover = new SafeDirectoryRemover( $this->projectRoot );
		$this->fileCopier = new PluginFileCopier( $this->projectRoot, $this->logger );
		$this->versionUpdater = new VersionUpdater( $this->projectRoot, $this->logger );
		$this->postStraussCleanup = new PostStraussCleanup( $this->directoryRemover, $this->logger );
		$this->legacyPathCompatibilityPlan = LegacyPathCompatibilityPlan::current();
		$this->legacyPathDuplicator = new LegacyPathDuplicator( $this->legacyPathCompatibilityPlan, $this->logger );
		$this->packageVerifier = new PackageVerifier( $this->legacyPathCompatibilityPlan, $this->logger );
	}

	/**
	 * @param array<string,mixed> $options
	 * @throws InvalidArgumentException
	 * @throws \InvalidArgumentException
	 */
	public function package( ?string $outputDir = null, array $options = [] ) :string {
		$options = $this->resolveOptions( $options );
		$this->straussVersion = $this->resolveStraussVersion( $options );
		$this->straussForkRepo = $options[ 'strauss_fork_repo' ] ?? null;
		$this->straussForkBranch = $options[ 'strauss_fork_branch' ] ?? null;
		$targetDir = $this->resolveOutputDirectory( $outputDir );
		$this->log( sprintf( 'Packaging Shield plugin to: %s', $targetDir ) );

		// Clean the target directory if it exists (unless skipped)
		if ( $options[ 'directory_clean' ] && is_dir( $targetDir ) ) {
			$this->log( sprintf( 'Cleaning existing package directory: %s', $targetDir ) );
			$this->directoryRemover->removeSafely( $targetDir );
		}

		$composerCommand = $this->commandRunner->getComposerCommand();
		if ( $options[ 'composer_install' ] ) {
			$this->commandRunner->run(
				\array_merge( $composerCommand, [
					'install',
					'--no-interaction',
					'--prefer-dist',
				] ),
				$this->projectRoot
			);
		}

		if ( $options[ 'npm_install' ] ) {
			$this->commandRunner->run(
				[ 'npm', 'ci', '--no-audit', '--no-fund' ],
				$this->projectRoot
			);
		}

		if ( $options[ 'npm_build' ] ) {
			$this->commandRunner->run(
				[ 'npm', 'run', 'build' ],
				$this->projectRoot
			);
		}

		// Update SOURCE spec file FIRST (if version options provided)
		// This ensures buildPluginJson() reads the correct version
		$this->updateSourceSpec( $options );

		// Copy files (skip if already in place via git archive)
		if ( !$options[ 'skip_copy' ] ) {
			$this->fileCopier->copy( $targetDir );
		}
		else {
			$this->log( 'Skipping file copy (--skip-copy enabled)' );
		}

		// Generate plugin.json from updated spec files
		$this->buildPluginJson( $targetDir );

		// Synchronize package version metadata after plugin.json generation.
		$this->updatePackageFiles( $targetDir );

		$requiredPrefixedPackages = [];
		if ( $options[ 'package_dependency_build' ] ) {
			$this->installComposerDependencies( $targetDir );
			$requiredPrefixedPackages = $this->readRequiredStraussPackages( $targetDir );

			// Run Strauss prefixing
			$straussProvider = new StraussBinaryProvider(
				$this->straussVersion,
				$this->straussForkRepo,
				$this->straussForkBranch,
				$this->commandRunner,
				$this->directoryRemover,
				$this->logger
			);
			$straussProvider->runPrefixing( $targetDir, $requiredPrefixedPackages );

			// Clean vendor files after successful Strauss prefixing.
			( new VendorCleaner( $this->logger ) )->clean( $targetDir );

			$this->postStraussCleanup->cleanPackageFiles( $targetDir, $this->straussForkRepo, $requiredPrefixedPackages );
			$this->postStraussCleanup->cleanAutoloadFiles( $targetDir, $requiredPrefixedPackages );
			$this->postStraussCleanup->makePrefixedAutoloadSafeForInPlaceUpgrade( $targetDir );
		}
		else {
			$this->log( 'Skipping package dependency build (--skip-package-dependency-build enabled)' );
		}

		$this->removePackagingOnlyFiles( $targetDir );

		// Create legacy path duplicates for upgrade compatibility
		$this->legacyPathDuplicator->createDuplicates( $targetDir );

		$this->packageVerifier->verify( $targetDir, $requiredPrefixedPackages );

		$this->log( sprintf( 'Package created at: %s', $targetDir ) );

		return $targetDir;
	}

	private function detectProjectRoot() :string {
		$root = realpath( __DIR__.'/../../../..' );
		return $root === false ? '' : $root;
	}

	private function resolveOutputDirectory( ?string $path ) :string {
		if ( $path === null || $path === '' ) {
			throw new \RuntimeException(
				'Output directory is required. Please specify --output=<directory> when packaging.'
			);
		}

		// Trim quotes and whitespace that might come from command-line parsing
		$path = trim( $path, " \t\n\r\0\x0B\"'" );

		// Check for empty after trimming
		if ( $path === '' ) {
			throw new \RuntimeException(
				'Output directory is required. Please specify --output=<directory> when packaging.'
			);
		}

		// Use Symfony Filesystem Path to normalize and check if absolute
		// Path::isAbsolute() handles Windows, Unix, and UNC paths correctly
		if ( !Path::isAbsolute( $path ) ) {
			// Relative path - prepend project root using Path::join for proper normalization
			$path = Path::join( $this->projectRoot, $path );
		}

		// Normalize the path using Symfony Filesystem (handles all edge cases)
		$resolved = Path::normalize( $path );

		// Try to resolve symlinks and get canonical path
		$realPath = \realpath( $resolved );
		if ( $realPath !== false ) {
			$resolved = Path::normalize( $realPath );
		}
		else {
			$missingParts = [];
			$parentDir = $resolved;
			while ( ( $realParent = \realpath( $parentDir ) ) === false ) {
				$nextParent = \dirname( $parentDir );
				if ( $nextParent === '' || $nextParent === $parentDir ) {
					break;
				}
				$missingParts[] = \basename( $parentDir );
				$parentDir = $nextParent;
			}

			if ( $realParent !== false ) {
				$resolved = Path::normalize( $realParent );
				foreach ( \array_reverse( $missingParts ) as $missingPart ) {
					$resolved = Path::join( $resolved, $missingPart );
				}
			}
		}

		return $resolved;
	}

	private function log( string $message ) :void {
		( $this->logger )( $message );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function resolveOptions( array $options ) :array {
		$defaults = [
			'composer_install'         => true,
			'package_dependency_build' => true,
			'npm_install'              => true,
			'npm_build'                => true,
			'directory_clean'          => true,
			'skip_copy'                => false,
			'strauss_version'          => null,
			'strauss_fork_repo'        => null,
			'strauss_fork_branch'      => null,
			'version'                  => null,
			'release_timestamp'        => null,
			'build'                    => null,
		];
		return \array_replace( $defaults, \array_intersect_key( $options, $defaults ) );
	}

	private function resolveStraussVersion( array $options ) :string {
		$fromOptions = $options[ 'strauss_version' ] ?? null;
		if ( \is_string( $fromOptions ) && $fromOptions !== '' ) {
			return \ltrim( $fromOptions, "v \t\n\r\0\x0B" );
		}

		$env = \getenv( 'SHIELD_STRAUSS_VERSION' );
		if ( \is_string( $env ) && $env !== '' ) {
			return \ltrim( $env, "v \t\n\r\0\x0B" );
		}

		return StraussBinaryProvider::getFallbackVersion();
	}

	/**
	 * Generate plugin.json from spec files into the target package directory.
	 * Runs regardless of --skip-copy since plugin.json is gitignored and must be generated.
	 */
	private function buildPluginJson( string $targetDir ) :void {
		$specDir = Path::join( $this->projectRoot, 'plugin-spec' );
		$outputPath = Path::join( $targetDir, 'plugin.json' );

		$this->log( 'Generating plugin.json from plugin-spec/...' );
		( new ConfigMerger() )->mergeToFile( $specDir, $outputPath );
		$this->log( '  ✓ plugin.json generated' );
	}

	/**
	 * Update source plugin-spec/01_properties.json with version metadata.
	 * Must be called BEFORE buildPluginJson() so merged config has correct values.
	 *
	 * @param array<string, mixed> $options Package options including version, release_timestamp, build
	 * @throws \InvalidArgumentException
	 */
	private function updateSourceSpec( array $options ) :void {
		$versionOptions = [];

		if ( $options[ 'version' ] !== null ) {
			$versionOptions[ 'version' ] = $options[ 'version' ];

			// Auto-generate timestamp if version provided but timestamp not
			if ( $options[ 'release_timestamp' ] === null ) {
				$versionOptions[ 'release_timestamp' ] = \time();
			}
		}

		if ( $options[ 'release_timestamp' ] !== null ) {
			$versionOptions[ 'release_timestamp' ] = $options[ 'release_timestamp' ];
		}

		if ( $options[ 'build' ] !== null ) {
			if ( $options[ 'build' ] === 'auto' ) {
				$versionOptions[ 'build' ] = $this->versionUpdater->generateBuild();
			}
			else {
				$versionOptions[ 'build' ] = $options[ 'build' ];
			}
		}

		if ( !empty( $versionOptions ) ) {
			$this->log( 'Updating source spec files...' );
			$this->versionUpdater->updateSourceProperties( $versionOptions );
			$this->log( '  ✓ Source spec updated' );
		}
	}

	/**
	 * Synchronize package version metadata in readme.txt and icwp-wpsf.php from generated plugin.json.
	 */
	private function updatePackageFiles( string $targetDir ) :void {
		$derivedVersion = $this->readGeneratedPackageVersion( $targetDir );

		$this->log( sprintf( 'Synchronizing package version metadata to plugin.json version: %s', $derivedVersion ) );
		$this->versionUpdater->updateReadmeTxt( $targetDir, $derivedVersion );
		$this->versionUpdater->updatePluginHeader( $targetDir, $derivedVersion );
		$this->log( '  Package files synchronized' );
	}

	private function readGeneratedPackageVersion( string $targetDir ) :string {
		$pluginJsonPath = Path::join( $targetDir, 'plugin.json' );

		if ( !\file_exists( $pluginJsonPath ) ) {
			throw new \RuntimeException(
				sprintf( 'Cannot synchronize package files: plugin.json missing at %s', $pluginJsonPath )
			);
		}

		$content = \file_get_contents( $pluginJsonPath );
		if ( $content === false ) {
			throw new \RuntimeException(
				sprintf( 'Cannot synchronize package files: failed to read plugin.json at %s', $pluginJsonPath )
			);
		}

		$config = \json_decode( $content, true );
		if ( !\is_array( $config ) ) {
			throw new \RuntimeException(
				sprintf( 'Cannot synchronize package files: invalid plugin.json (%s)', \json_last_error_msg() )
			);
		}

		$version = $config[ 'properties' ][ 'version' ] ?? '';
		if ( !\is_string( $version ) || $version === '' ) {
			throw new \RuntimeException(
				sprintf( 'Cannot synchronize package files: plugin.json properties.version missing at %s', $pluginJsonPath )
			);
		}

		return $version;
	}

	/**
	 * Install composer dependencies in the package directory (production only).
	 *
	 * @throws \RuntimeException if composer install fails
	 */
	private function installComposerDependencies( string $targetDir ) :void {
		$this->log( 'Installing composer dependencies in package...' );

		foreach ( [ 'composer.json', 'composer.lock' ] as $file ) {
			$path = Path::join( $targetDir, $file );
			if ( !\is_file( $path ) ) {
				throw new \RuntimeException( sprintf( 'Cannot install dependencies. Missing package file: %s', $path ) );
			}
		}

		$composerCommand = $this->commandRunner->getComposerCommand();

		// Set unique autoloader suffix to prevent class name conflicts when both
		// source and package vendor autoloaders exist in the same PHP process
		// (e.g., Docker package testing where /app and /package are both mounted).
		$this->commandRunner->run(
			\array_merge( $composerCommand, [ 'config', 'autoloader-suffix', 'ShieldPackage' ] ),
			$targetDir
		);

		$this->commandRunner->run(
			\array_merge( $composerCommand, [
				'install',
				'--no-dev',
				'--no-interaction',
				'--prefer-dist',
				'--no-progress'
			] ),
			$targetDir
		);

		$this->log( '  ✓ Composer dependencies installed' );
		$this->log( '' );
	}

	/**
	 * Remove packaging-only files from the package directory.
	 * Called after all composer/Strauss operations are complete.
	 * These files are needed during packaging but not at runtime.
	 * composer.json stays: WordPress.org's Plugin Check expects it alongside a Composer vendor directory.
	 */
	private function removePackagingOnlyFiles( string $targetDir ) :void {
		$files = [
			'composer.lock',
			Path::join( 'bin', 'patch-plugin-core-api-exception.php' ),
		];
		foreach ( $files as $file ) {
			$path = Path::join( $targetDir, $file );
			if ( \file_exists( $path ) ) {
				if ( !@\unlink( $path ) ) {
					throw new \RuntimeException( sprintf( 'Failed to remove packaging-only file: %s', $path ) );
				}
				$this->log( \sprintf( '  Removed %s from package', $file ) );
			}
		}
	}

	/**
	 * @return string[] Package names in "vendor/package" format
	 */
	private function readRequiredStraussPackages( string $targetDir ) :array {
		$composerJson = Path::join( $targetDir, 'composer.json' );
		if ( !\file_exists( $composerJson ) ) {
			return [];
		}

		$content = \file_get_contents( $composerJson );
		if ( $content === false ) {
			return [];
		}

		$config = \json_decode( $content, true );
		if ( !\is_array( $config ) ) {
			return [];
		}

		$packages = $config[ 'extra' ][ 'strauss' ][ 'packages' ] ?? null;
		if ( !\is_array( $packages ) ) {
			return [];
		}

		return \array_values( \array_filter(
			\array_map(
				static function ( $package ) :?string {
					if ( !\is_string( $package ) ) {
						return null;
					}
					$normalized = \strtolower( \trim( $package ) );
					return \preg_match( '#^[a-z0-9_.-]+/[a-z0-9_.-]+$#', $normalized ) === 1 ? $normalized : null;
				},
				$packages
			),
			static fn( ?string $package ) :bool => $package !== null
		) );
	}
}
