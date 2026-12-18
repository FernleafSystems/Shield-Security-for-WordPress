<?php declare( strict_types=1 );

namespace FernleafSystems\ShieldPlatform\Tooling\Testing;

use FernleafSystems\ShieldPlatform\Tooling\Process\ProcessRunner;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

class LocalSiteManager {

	private const DB_SERVICE_NAME = 'db';
	private const WORDPRESS_SERVICE_NAME = 'wordpress';
	private const WPCLI_SERVICE_NAME = 'wp-cli';
	private const DB_ROOT_PASSWORD = 'testpass';
	private const BROWSER_FIXTURE_ENDPOINT_SOURCE = 'tests/browser/support/shield-browser-fixtures.php';
	private const BROWSER_FIXTURE_ENDPOINT_TARGET = '/var/www/html/wp-content/mu-plugins/shield-browser-fixtures.php';
	private const BROWSER_FIXTURE_TOKEN_FILE = '/var/www/html/wp-content/.shield-browser-fixture-token';
	private const BROWSER_LANE_READY_MARKER = '/var/www/html/wp-content/.shield-browser-lane-ready.json';
	private const BROWSER_LANE_READY_SCHEMA_VERSION = 3;
	private const BROWSER_LANE_READY_TTL_SECONDS = 24*60*60;
	private const BROWSER_FIXTURE_CONTRACT = 'shield-browser-fixture-v1';
	private const SHARED_DATABASE_RUN_ID = 'browser-shared-reusable';
	private const SHARED_DATABASE_EXPIRES_AT = '2037-12-31T23:59:59+00:00';
	private const WORDPRESS_IMAGES_CHECKED_FILE = 'wordpress-images-checked';
	private const WORDPRESS_IMAGES_CHECK_INTERVAL_SECONDS = 24*60*60;

	private ProcessRunner $processRunner;

	private TestingEnvironmentResolver $environmentResolver;

	private DockerComposeExecutor $dockerComposeExecutor;

	private LocalSiteProbe $probe;

	private LocalSiteRuntimeRefresher $runtimeRefresher;

	private SourceSetupCacheCoordinator $setupCacheCoordinator;

	private SourceGeneratedConfigReadiness $generatedConfigReadiness;

	private LocalSiteDefinition $definition;

	private BrowserTestLanePool $lanePool;

	private string $runId = '';

	/** @var array<string,string>|null */
	private ?array $localSiteLabelEnvironment = null;

	public function __construct(
		LocalSiteDefinition $definition,
		?ProcessRunner $processRunner = null,
		?TestingEnvironmentResolver $environmentResolver = null,
		?DockerComposeExecutor $dockerComposeExecutor = null,
		?LocalSiteProbe $probe = null,
		?LocalSiteRuntimeRefresher $runtimeRefresher = null,
		?SourceSetupCacheCoordinator $setupCacheCoordinator = null,
		?SourceGeneratedConfigReadiness $generatedConfigReadiness = null,
		?BrowserTestLanePool $lanePool = null
	) {
		$this->definition = $definition;
		$this->lanePool = $lanePool ?? new BrowserTestLanePool();
		$this->processRunner = $processRunner ?? new ProcessRunner();
		$this->environmentResolver = $environmentResolver ?? new TestingEnvironmentResolver( $this->processRunner );
		$this->dockerComposeExecutor = $dockerComposeExecutor ?? new DockerComposeExecutor( $this->processRunner );
		$this->probe = $probe ?? new LocalSiteProbe();
		$this->runtimeRefresher = $runtimeRefresher ?? new LocalSiteRuntimeRefresher( $this->processRunner );
		$this->setupCacheCoordinator = $setupCacheCoordinator ?? new SourceSetupCacheCoordinator();
		$this->generatedConfigReadiness = $generatedConfigReadiness
			?? new SourceGeneratedConfigReadiness( $this->processRunner, $this->setupCacheCoordinator );
	}

	public function definition() :LocalSiteDefinition {
		return $this->definition;
	}

	public function up( string $rootDir ) :int {
		$this->ensureReady( $rootDir, false, false );
		return 0;
	}

	public function down( string $rootDir ) :int {
		return $this->dockerComposeExecutor->run(
			$rootDir,
			$this->buildComposeFiles(),
			[ 'down', '--remove-orphans' ],
			$this->buildRuntimeEnvOverrides( $rootDir )
		);
	}

	/**
	 * @param string[] $wpCliArgs
	 */
	public function wp( string $rootDir, array $wpCliArgs ) :int {
		$this->runPreflightChecks( $rootDir, false );
		$this->ensureReadyAfterPreflight( $rootDir, null );

		return $this->processRunner->runForExitCode(
			$this->buildWpCliCommand( $wpCliArgs ),
			$rootDir,
			null,
			$this->buildRuntimeEnvOverrides( $rootDir )
		);
	}

	/**
	 * @param string[] $wpCliArgs
	 * @return array{stdout:string,stderr:string}
	 */
	public function wpCapture( string $rootDir, array $wpCliArgs ) :array {
		$this->runPreflightChecks( $rootDir, false );

		$stdout = '';
		$stderr = '';
		$preflightCollector = static function ( string $type, string $buffer ) use ( &$stderr ) :void {
			$stderr .= $buffer;
		};
		$collector = static function ( string $type, string $buffer ) use ( &$stdout, &$stderr ) :void {
			if ( $type === Process::ERR ) {
				$stderr .= $buffer;
			}
			else {
				$stdout .= $buffer;
			}
		};

		$this->ensureReadyAfterPreflight( $rootDir, $preflightCollector );

		$process = $this->processRunner->run(
			$this->buildWpCliCommand( $wpCliArgs ),
			$rootDir,
			$collector,
			$this->buildRuntimeEnvOverrides( $rootDir )
		);
		$exitCode = $process->getExitCode() ?? 1;
		if ( $exitCode !== 0 ) {
			$message = \sprintf( 'WP-CLI command failed with exit code %d.', $exitCode );
			$errorOutput = \trim( $stderr );
			if ( $errorOutput !== '' ) {
				$message .= ' '.$errorOutput;
			}
			throw new \RuntimeException( $message );
		}

		return [
			'stdout' => $stdout,
			'stderr' => $stderr,
		];
	}

	public function reset( string $rootDir, bool $requirePlaywright = false, ?callable $onOutput = null ) :int {
		$this->runPreflightChecks( $rootDir, $requirePlaywright );

		if ( $this->definition->usesSharedDatabase() ) {
			$this->ensureSharedDatabaseReady( $rootDir, $onOutput );
		}

		$exitCode = $this->dockerComposeExecutor->run(
			$rootDir,
			$this->buildComposeFiles(),
			[ 'down', '-v', '--remove-orphans' ],
			$this->buildRuntimeEnvOverrides( $rootDir ),
			$onOutput
		);
		if ( $exitCode !== 0 ) {
			throw new \RuntimeException( $this->diagnoseCommandFailure(
				'Browser lane reset failed while removing lane WordPress containers and volumes.',
				$this->buildComposeCommandForExecution( $this->buildComposeFiles(), [ 'down', '-v', '--remove-orphans' ] ),
				$exitCode
			) );
		}
		$this->localSiteLabelEnvironment = null;
		if ( $this->definition->usesSharedDatabase() ) {
			$this->resetSharedDatabase( $rootDir );
		}
		$this->ensureReadyAfterPreflight( $rootDir, $onOutput, $this->definition->usesSharedDatabase() );
		return 0;
	}

	public function prepareBrowserLane(
		string $rootDir,
		string $mode,
		bool $requirePlaywright,
		string $fixtureToken,
		?callable $onOutput = null,
		?array $hostManifest = null,
		array $browserLabelEnv = []
	) :int {
		if ( $mode !== 'clean' && $mode !== 'warm' ) {
			throw new \InvalidArgumentException( 'Browser lane mode must be "clean" or "warm".' );
		}

		$this->runPreflightChecks( $rootDir, $requirePlaywright );
		if ( $this->definition->usesSharedDatabase() ) {
			$this->ensureSharedDatabaseReady( $rootDir, $onOutput );
		}
		$this->updateWordPressImagesWhenDue( $rootDir, $browserLabelEnv, $onOutput );

		if ( $mode === 'warm' && !$this->laneHasItsImageWordPress( $rootDir, $browserLabelEnv ) ) {
			$this->writeProgress( 'Browser lane: '.$this->definition->label().' has an older WordPress than its image; rebuilding', $onOutput );
			$mode = 'clean';
		}

		if ( $mode === 'clean' ) {
			$exitCode = $this->dockerComposeExecutor->run(
				$rootDir,
				$this->buildComposeFiles(),
				[ 'down', '-v', '--remove-orphans' ],
				$this->buildRuntimeEnvOverrides( $rootDir, $browserLabelEnv ),
				$onOutput
			);
			if ( $exitCode !== 0 ) {
				throw new \RuntimeException( $this->diagnoseCommandFailure(
					'Browser lane reset failed while removing lane WordPress containers and volumes.',
					$this->buildComposeCommandForExecution( $this->buildComposeFiles(), [ 'down', '-v', '--remove-orphans' ] ),
					$exitCode
				) );
			}
			if ( $this->definition->usesSharedDatabase() ) {
				$this->resetSharedDatabase( $rootDir );
			}
			$this->ensureReadyAfterPreflight( $rootDir, $onOutput, true, $fixtureToken, true, $hostManifest, $browserLabelEnv );
			return 0;
		}

		if ( $this->definition->usesSharedDatabase() ) {
			$this->ensureSharedDatabaseSchema( $rootDir );
		}
		$this->ensureReadyAfterPreflight( $rootDir, $onOutput, true, $fixtureToken, false, $hostManifest, $browserLabelEnv );
		return 0;
	}

	/**
	 * @return array{site_url:string,site_healthy:bool,port_open:bool,admin_user:string,lane_key:string,compose_project:string,db_name:string}
	 */
	public function status( string $rootDir ) :array {
		$this->environmentResolver->assertDockerReady( $rootDir );

		return [
			'site_url' => $this->definition->siteUrl(),
			'site_healthy' => $this->isSiteHealthy(),
			'port_open' => $this->probe->isTcpPortOpen( $this->definition->siteHost(), $this->definition->sitePort() ),
			'admin_user' => $this->definition->adminUser(),
			'lane_key' => $this->definition->key(),
			'compose_project' => $this->definition->composeProjectName(),
			'db_name' => $this->definition->dbName(),
		];
	}

	public function ensureReady( string $rootDir, bool $requirePlaywright, bool $forceProvision = true ) :void {
		$this->runPreflightChecks( $rootDir, $requirePlaywright );
		$this->ensureReadyAfterPreflight( $rootDir, null, false, null, $forceProvision );
	}

	/**
	 * @param callable|null $onOutput Receives (string $type, string $buffer)
	 */
	private function ensureReadyAfterPreflight(
		string $rootDir,
		?callable $onOutput = null,
		bool $sharedDatabaseAlreadyReady = false,
		?string $fixtureToken = null,
		bool $forceProvision = true,
		?array $hostManifest = null,
		array $browserLabelEnv = []
	) :void {
		if ( $this->definition->usesSharedDatabase() && !$sharedDatabaseAlreadyReady ) {
			$this->ensureSharedDatabaseReady( $rootDir, $onOutput );
		}

		$envOverrides = $this->buildRuntimeEnvOverrides( $rootDir, $browserLabelEnv );
		$composeFiles = $this->buildComposeFiles();
		$site = $this->resolveOrStartWordpressContainer( $rootDir, $composeFiles, $envOverrides, $onOutput );
		$containerId = $site[ 'container_id' ];

		$this->refreshRuntimeAndAssertHealthy( $rootDir, $containerId, $onOutput, $hostManifest );
		if ( $fixtureToken !== null ) {
			$this->installBrowserFixtureEndpoint( $rootDir, $containerId, $fixtureToken, $onOutput );
		}
		if ( !$forceProvision && $site[ 'reused' ] && !$this->definition->usesSharedDatabase() ) {
			return;
		}
		if (
			!$forceProvision
			&& $this->isBrowserLaneReady( $rootDir, $containerId, $fixtureToken, $hostManifest )
			&& $this->isSiteHealthy()
		) {
			return;
		}
		$this->provisionBaselineAndAssertHealthy( $rootDir, $envOverrides, $onOutput );
		if ( $fixtureToken !== null ) {
			$this->writeBrowserLaneReadyMarker( $rootDir, $containerId, $fixtureToken, $hostManifest );
		}
	}

	/**
	 * @return array<string,string|false>
	 */
	private function buildRuntimeEnvOverrides( string $rootDir, array $browserLabelEnv = [] ) :array {
		$envOverrides = $this->environmentResolver->buildDockerProcessEnvOverrides(
			$this->definition->composeProjectName(),
			true
		);
		$envOverrides['PHP_VERSION'] = $this->environmentResolver->resolvePhpVersion( $rootDir );
		$envOverrides['SHIELD_LOCAL_SITE_DB_NAME'] = $this->definition->dbName();
		$envOverrides['SHIELD_LOCAL_SITE_DB_HOST'] = $this->definition->dbHost();
		$envOverrides['SHIELD_LOCAL_SITE_PORT'] = (string)$this->definition->sitePort();
		$envOverrides['SHIELD_LOCAL_SITE_PROFILE'] = $this->definition->key();
		return \array_merge( $envOverrides, $this->siteLabelEnvironment( $rootDir, $envOverrides, $browserLabelEnv ) );
	}

	/**
	 * @return string[]
	 */
	private function buildComposeFiles() :array {
		return [
			$this->definition->composeFile(),
		];
	}

	/**
	 * @return string[]
	 */
	private function buildProvisionCommand() :array {
		$command = [
			'docker',
			'compose',
			'-f',
			$this->definition->composeFile(),
			'run',
			'--rm',
			'-T',
		];
		foreach ( $this->buildProvisionEnvironmentVariables() as $name => $value ) {
			$command[] = '-e';
			$command[] = $name.'='.$value;
		}
		$command = \array_merge( $command, [
			self::WPCLI_SERVICE_NAME,
			'sh',
			'/var/www/html/wp-content/plugins/wp-simple-firewall/tests/docker/provision-local-site.sh',
		] );

		return $command;
	}

	/**
	 * @return array<string,string>
	 */
	private function buildProvisionEnvironmentVariables() :array {
		return [
			'SHIELD_LOCAL_SITE_URL' => $this->definition->siteUrl(),
			'SHIELD_LOCAL_SITE_TITLE' => $this->definition->siteTitle(),
			'SHIELD_LOCAL_SITE_PROFILE' => $this->definition->key(),
			'SHIELD_LOCAL_SITE_ADMIN_USER' => $this->definition->adminUser(),
			'SHIELD_LOCAL_SITE_ADMIN_PASSWORD' => $this->definition->adminPassword(),
			'SHIELD_LOCAL_SITE_ADMIN_EMAIL' => $this->definition->adminEmail(),
		];
	}

	/**
	 * @param string[] $wpCliArgs
	 * @return string[]
	 */
	private function buildWpCliCommand( array $wpCliArgs ) :array {
		$command = [
			'docker',
			'compose',
			'-f',
			$this->definition->composeFile(),
			'run',
			'--rm',
			'-T',
			self::WPCLI_SERVICE_NAME,
			'wp',
		];
		$command = \array_merge( $command, $wpCliArgs );

		if ( !\in_array( '--allow-root', $wpCliArgs, true ) ) {
			$command[] = '--allow-root';
		}

		return $command;
	}

	private function runPreflightChecks( string $rootDir, bool $requirePlaywright ) :void {
		$this->environmentResolver->assertDockerReady( $rootDir );

		$checks = [
			Path::join( $rootDir, 'vendor', 'autoload.php' )
				=> "Composer dependencies are missing. Run 'composer install'.",
			Path::join( $rootDir, 'assets', 'dist' )
				=> "Compiled assets are missing. Run 'npm install --no-audit --no-fund' and 'npm run build'.",
			Path::join( $rootDir, 'icwp-wpsf.php' )
				=> 'Plugin root file icwp-wpsf.php is missing.',
		];

		if ( $requirePlaywright ) {
			$checks[ Path::join( $rootDir, 'node_modules', '@playwright', 'test', 'cli.js' ) ]
				= "Playwright is not installed. Run 'npm install --no-audit --no-fund' and 'npm run playwright:install'.";
		}

		foreach ( $checks as $path => $message ) {
			if ( !\file_exists( $path ) ) {
				throw new \RuntimeException( $message );
			}
		}

		$this->generatedConfigReadiness->ensureReady( $rootDir, null, 'local site tooling' );
	}

	private function isSiteHealthy() :bool {
		return $this->probe->isHttpReady( $this->definition->siteUrl().'/wp-admin/' );
	}

	/**
	 * @param callable|null $onOutput Receives (string $type, string $buffer)
	 */
	private function ensureSharedDatabaseReady( string $rootDir, ?callable $onOutput = null ) :void {
		$this->lanePool->withSharedServicesLock( function () use ( $rootDir, $onOutput ) :void {
			$composeFiles = [ $this->definition->sharedDatabaseComposeFile() ];
			$envOverrides = $this->buildSharedDatabaseEnvOverrides( $rootDir );

			// Other lanes may be using a running service, and another checkout's Compose file must not recreate it.
			if ( !$this->isSharedDatabaseRunning( $rootDir ) ) {
				$exitCode = $this->dockerComposeExecutor->run(
					$rootDir,
					$composeFiles,
					$this->buildDatabaseUpCommand(),
					$envOverrides,
					$onOutput
				);
				if ( $exitCode !== 0 ) {
					throw new \RuntimeException( $this->diagnoseCommandFailure(
						'Failed to start the shared browser MySQL service.',
						$this->buildComposeCommandForExecution( $composeFiles, $this->buildDatabaseUpCommand() ),
						$exitCode
					) );
				}
			}

			$this->waitForSharedDatabaseHealthy( $rootDir, $envOverrides, $composeFiles );
		} );
	}

	private function isSharedDatabaseRunning( string $rootDir ) :bool {
		$process = $this->processRunner->run(
			[ 'docker', 'container', 'inspect', '--format', '{{.State.Running}}', LocalSiteDefinitions::BROWSER_DB_CONTAINER_NAME ],
			$rootDir,
			static function () :void {
			}
		);
		return ( $process->getExitCode() ?? 1 ) === 0 && \trim( $process->getOutput() ) === 'true';
	}

	/**
	 * @return array<string,string|false>
	 */
	private function buildSharedDatabaseEnvOverrides( string $rootDir ) :array {
		$envOverrides = $this->environmentResolver->buildDockerProcessEnvOverrides(
			$this->definition->sharedDatabaseComposeProjectName(),
			true
		);
		$envOverrides['PHP_VERSION'] = $this->environmentResolver->resolvePhpVersion( $rootDir );
		return \array_merge( $envOverrides, $this->sharedDatabaseLabelEnvironment() );
	}

	/**
	 * @param array<string,string|false> $envOverrides
	 * @param string[] $composeFiles
	 */
	private function waitForSharedDatabaseHealthy( string $rootDir, array $envOverrides, array $composeFiles ) :void {
		$pingCommand = $this->buildMysqlPingCommand( $composeFiles );
		$selectOneCommand = $this->buildMysqlSelectOneCommand( $composeFiles );
		$lastCommand = $pingCommand;
		$lastProcess = null;
		$lastPhase = 'ping';
		$startedAt = \time();
		do {
			$pingProcess = $this->processRunner->run(
				$pingCommand,
				$rootDir,
				static function () :void {
				},
				$envOverrides
			);
			if ( ( $pingProcess->getExitCode() ?? 1 ) !== 0 ) {
				$lastCommand = $pingCommand;
				$lastProcess = $pingProcess;
				$lastPhase = 'ping';
				\usleep( 500000 );
				continue;
			}

			$selectOneProcess = $this->processRunner->run(
				$selectOneCommand,
				$rootDir,
				static function () :void {
				},
				$envOverrides
			);
			if ( ( $selectOneProcess->getExitCode() ?? 1 ) === 0 ) {
				return;
			}

			$lastCommand = $selectOneCommand;
			$lastProcess = $selectOneProcess;
			$lastPhase = 'sql';
			\usleep( 500000 );
		} while ( \time() - $startedAt < 60 );

		if ( !$lastProcess instanceof Process ) {
			throw new \RuntimeException( 'Shared browser MySQL readiness check did not run.' );
		}

		throw new \RuntimeException( $this->diagnoseCommandFailure(
			$lastPhase === 'sql'
				? 'Shared browser MySQL accepted ping but did not pass SELECT 1 within 60 seconds.'
				: 'Shared browser MySQL did not become healthy within 60 seconds.',
			$lastCommand,
			$lastProcess->getExitCode() ?? 1,
			$lastProcess->getOutput(),
			$lastProcess->getErrorOutput()
		) );
	}

	private function resetSharedDatabase( string $rootDir ) :void {
		$dbName = $this->definition->dbName();
		if ( \preg_match( '/^[a-z0-9_]+$/', $dbName ) !== 1 ) {
			throw new \RuntimeException( 'Unsafe browser lane database name: '.$dbName );
		}

		$composeFiles = [ $this->definition->sharedDatabaseComposeFile() ];
		$envOverrides = $this->buildSharedDatabaseEnvOverrides( $rootDir );
		$sql = \sprintf(
			'DROP DATABASE IF EXISTS `%1$s`; CREATE DATABASE `%1$s`;',
			$dbName
		);
		$command = \array_merge(
			$this->buildComposeCommandForExecution( $composeFiles, [ 'exec', '-T', self::DB_SERVICE_NAME ] ),
			$this->buildMysqlSqlCommand( $sql )
		);
		$process = $this->processRunner->run(
			$command,
			$rootDir,
			static function () :void {
			},
			$envOverrides
		);
		if ( ( $process->getExitCode() ?? 1 ) !== 0 ) {
			throw new \RuntimeException( $this->diagnoseCommandFailure(
				'Failed to recreate browser lane database '.$dbName.'.',
				$command,
				$process->getExitCode() ?? 1,
				$process->getOutput(),
				$process->getErrorOutput()
			) );
		}
	}

	private function ensureSharedDatabaseSchema( string $rootDir ) :void {
		$dbName = $this->definition->dbName();
		if ( \preg_match( '/^[a-z0-9_]+$/', $dbName ) !== 1 ) {
			throw new \RuntimeException( 'Unsafe browser lane database name: '.$dbName );
		}

		$composeFiles = [ $this->definition->sharedDatabaseComposeFile() ];
		$envOverrides = $this->buildSharedDatabaseEnvOverrides( $rootDir );
		$sql = \sprintf( 'CREATE DATABASE IF NOT EXISTS `%s`;', $dbName );
		$command = \array_merge(
			$this->buildComposeCommandForExecution( $composeFiles, [ 'exec', '-T', self::DB_SERVICE_NAME ] ),
			$this->buildMysqlSqlCommand( $sql )
		);
		$process = $this->processRunner->run(
			$command,
			$rootDir,
			static function () :void {
			},
			$envOverrides
		);
		if ( ( $process->getExitCode() ?? 1 ) !== 0 ) {
			throw new \RuntimeException( $this->diagnoseCommandFailure(
				'Failed to ensure browser lane database '.$dbName.'.',
				$command,
				$process->getExitCode() ?? 1,
				$process->getOutput(),
				$process->getErrorOutput()
			) );
		}
	}

	/**
	 * The WordPress images are tags that move to each new WordPress release, but Docker fetches a tag only when
	 * the machine has none. Checking for newer ones once a day keeps lanes on the WordPress that CI tests.
	 * @param array<string,string|false> $browserLabelEnv
	 */
	private function updateWordPressImagesWhenDue( string $rootDir, array $browserLabelEnv, ?callable $onOutput ) :void {
		$this->lanePool->withSharedServicesLock( function () use ( $rootDir, $browserLabelEnv, $onOutput ) :void {
			// The images are tagged by PHP version, so each version's are checked on their own.
			$checkedFile = Path::join(
				$this->lanePool->lockDir(),
				self::WORDPRESS_IMAGES_CHECKED_FILE.'-php'.$this->environmentResolver->resolvePhpVersion( $rootDir )
			);
			if ( \is_file( $checkedFile )
				 && \time() - (int)\filemtime( $checkedFile ) < self::WORDPRESS_IMAGES_CHECK_INTERVAL_SECONDS ) {
				return;
			}

			$exitCode = $this->dockerComposeExecutor->run(
				$rootDir,
				$this->buildComposeFiles(),
				[ 'pull', '--quiet', self::WORDPRESS_SERVICE_NAME, self::WPCLI_SERVICE_NAME ],
				$this->buildRuntimeEnvOverrides( $rootDir, $browserLabelEnv ),
				$onOutput
			);
			if ( $exitCode === 0 ) {
				\touch( $checkedFile );
			}
			else {
				$this->writeProgress( 'Browser lane: could not check for newer WordPress images; using the ones on this machine', $onOutput );
			}
		} );
	}

	/**
	 * A lane keeps its WordPress files in a volume, which the image fills only when it's new. So after the image
	 * moves to a new WordPress release, an existing lane still has the old one until it's rebuilt. A lane that
	 * doesn't exist yet has no WordPress, so it's built.
	 * @param array<string,string|false> $browserLabelEnv
	 */
	private function laneHasItsImageWordPress( string $rootDir, array $browserLabelEnv ) :bool {
		return $this->dockerComposeExecutor->run(
			$rootDir,
			$this->buildComposeFiles(),
			[
				'run',
				'--rm',
				'--no-deps',
				'-T',
				'--entrypoint',
				'cmp',
				self::WORDPRESS_SERVICE_NAME,
				'-s',
				'/usr/src/wordpress/wp-includes/version.php',
				'/var/www/html/wp-includes/version.php',
			],
			$this->buildRuntimeEnvOverrides( $rootDir, $browserLabelEnv ),
			static function () :void {},
			false
		) === 0;
	}

	/**
	 * @param string[] $composeFiles
	 * @param array<string,string|false> $envOverrides
	 * @return array{container_id:string,reused:bool}
	 */
	private function resolveOrStartWordpressContainer(
		string $rootDir,
		array $composeFiles,
		array $envOverrides,
		?callable $onOutput = null
	) :array {
		$containerId = $this->runtimeRefresher->resolveServiceContainerId(
			$rootDir,
			$composeFiles,
			self::WORDPRESS_SERVICE_NAME,
			$envOverrides
		);
		if ( $containerId !== '' ) {
			if ( !$this->isSiteHealthy() ) {
				throw new \RuntimeException(
					$this->definition->label().' is already running but unhealthy before runtime refresh. '
					.'URL: '.$this->definition->siteUrl().'/wp-admin/. '
					.'Port: '.$this->definition->sitePort().'. '
					.'Compose project: '.$this->definition->composeProjectName().'.'
				);
			}

			return [
				'container_id' => $containerId,
				'reused' => true,
			];
		}

		$this->assertSitePortIsAvailable();
		$this->startDockerServices( $rootDir, $composeFiles, $envOverrides, $onOutput );
		$this->waitForWordpressStartup();

		$containerId = $this->runtimeRefresher->resolveServiceContainerId(
			$rootDir,
			$composeFiles,
			self::WORDPRESS_SERVICE_NAME,
			$envOverrides
		);
		if ( $containerId === '' ) {
			throw new \RuntimeException( $this->definition->label().' WordPress container did not resolve after startup.' );
		}

		return [
			'container_id' => $containerId,
			'reused' => false,
		];
	}

	private function assertSitePortIsAvailable() :void {
		if ( $this->probe->isTcpPortOpen( $this->definition->siteHost(), $this->definition->sitePort() ) ) {
			throw new \RuntimeException(
				sprintf(
					'Port %d is already in use, but %s is not responding at %s.',
					$this->definition->sitePort(),
					$this->definition->label(),
					$this->definition->siteUrl()
				)
			);
		}
	}

	/**
	 * @param string[] $composeFiles
	 * @param array<string,string|false> $envOverrides
	 */
	private function startDockerServices(
		string $rootDir,
		array $composeFiles,
		array $envOverrides,
		?callable $onOutput = null
	) :void {
		$exitCode = $this->dockerComposeExecutor->run(
			$rootDir,
			$composeFiles,
			$this->buildSiteUpCommand(),
			$envOverrides,
			$onOutput
		);
		if ( $exitCode !== 0 ) {
			throw new \RuntimeException( $this->diagnoseCommandFailure(
				'Failed to start the '.$this->definition->label().' Docker services.',
				$this->buildComposeCommandForExecution(
					$composeFiles,
					$this->buildSiteUpCommand()
				),
				$exitCode
			) );
		}
	}

	/**
	 * @return string[]
	 */
	private function buildDatabaseUpCommand() :array {
		return [ 'up', '-d', '--wait', '--wait-timeout', '60', self::DB_SERVICE_NAME ];
	}

	/**
	 * @return string[]
	 */
	private function buildSiteUpCommand() :array {
		return $this->definition->usesSharedDatabase()
			? [ 'up', '-d', self::WORDPRESS_SERVICE_NAME ]
			: [ 'up', '-d', '--wait', '--wait-timeout', '60', self::DB_SERVICE_NAME, self::WORDPRESS_SERVICE_NAME ];
	}

	/**
	 * @param string[] $composeFiles
	 * @return string[]
	 */
	private function buildMysqlPingCommand( array $composeFiles ) :array {
		return \array_merge(
			$this->buildComposeCommandForExecution( $composeFiles, [ 'exec', '-T', self::DB_SERVICE_NAME ] ),
			[ 'mysqladmin', 'ping', '--protocol=tcp', '-h', '127.0.0.1', '-uroot', '-p'.self::DB_ROOT_PASSWORD, '--silent' ]
		);
	}

	/**
	 * @param string[] $composeFiles
	 * @return string[]
	 */
	private function buildMysqlSelectOneCommand( array $composeFiles ) :array {
		return \array_merge(
			$this->buildComposeCommandForExecution( $composeFiles, [ 'exec', '-T', self::DB_SERVICE_NAME ] ),
			$this->buildMysqlSqlCommand( 'SELECT 1' )
		);
	}

	/**
	 * @return string[]
	 */
	private function buildMysqlSqlCommand( string $sql ) :array {
		return [ 'mysql', '--protocol=tcp', '-h', '127.0.0.1', '-uroot', '-p'.self::DB_ROOT_PASSWORD, '-e', $sql ];
	}

	private function waitForWordpressStartup() :void {
		if ( !$this->probe->waitForHttpReady( $this->definition->siteUrl().'/wp-login.php', 90 ) ) {
			throw new \RuntimeException(
				$this->definition->label().' did not serve wp-login.php within 90 seconds. '
				.'URL: '.$this->definition->siteUrl().'/wp-login.php. '
				.'Port: '.$this->definition->sitePort().'. '
				.'Compose project: '.$this->definition->composeProjectName().'.'
			);
		}
	}

	private function refreshRuntimeAndAssertHealthy(
		string $rootDir,
		string $containerId,
		?callable $onOutput = null,
		?array $hostManifest = null
	) :void {
		$this->runtimeRefresher->refresh( $rootDir, $containerId, $onOutput, $hostManifest );
		if ( !$this->probe->waitForHttpReady( $this->definition->siteUrl().'/wp-login.php', 30 ) ) {
			throw new \RuntimeException(
				$this->definition->label().' is unhealthy after runtime refresh. '
				.'URL: '.$this->definition->siteUrl().'/wp-login.php. '
				.'Port: '.$this->definition->sitePort().'. '
				.'Compose project: '.$this->definition->composeProjectName().'.'
			);
		}
	}

	/**
	 * @param array<string,string|false> $envOverrides
	 */
	private function provisionBaselineAndAssertHealthy(
		string $rootDir,
		array $envOverrides,
		?callable $onOutput = null
	) :void {
		$process = $this->processRunner->run(
			$this->buildProvisionCommand(),
			$rootDir,
			$onOutput,
			$envOverrides
		);
		if ( ( $process->getExitCode() ?? 1 ) !== 0 ) {
			throw new \RuntimeException(
				'Failed to provision the '.$this->definition->label().' baseline.'
				."\n".\trim( $process->getOutput()."\n".$process->getErrorOutput() )
			);
		}

		if ( !$this->isSiteHealthy() ) {
			throw new \RuntimeException(
				$this->definition->label().' is unhealthy after provisioning. '
				.'URL: '.$this->definition->siteUrl().'/wp-admin/. '
				.'Port: '.$this->definition->sitePort().'. '
				.'Database: '.$this->definition->dbName().'. '
				.'Compose project: '.$this->definition->composeProjectName().'.'
			);
		}
	}

	private function installBrowserFixtureEndpoint(
		string $rootDir,
		string $containerId,
		string $fixtureToken,
		?callable $onOutput = null
	) :void {
		$sourcePath = Path::join( $rootDir, self::BROWSER_FIXTURE_ENDPOINT_SOURCE );
		if ( !\is_file( $sourcePath ) ) {
			throw new \RuntimeException( 'Browser fixture endpoint source is missing: '.$sourcePath );
		}

		$this->writeProgress( 'Installing browser fixture endpoint', $onOutput );
		$this->processRunner->runOrThrow(
			[
				'docker',
				'cp',
				self::BROWSER_FIXTURE_ENDPOINT_SOURCE,
				$containerId.':/tmp/shield-browser-fixtures.php',
			],
			$rootDir,
			$onOutput
		);

		$script = <<<'PHP'
$endpointSource = '/tmp/shield-browser-fixtures.php';
$endpointTarget = getenv('SHIELD_BROWSER_FIXTURE_ENDPOINT_TARGET');
$tokenFile = getenv('SHIELD_BROWSER_FIXTURE_TOKEN_FILE');
$fixtureToken = getenv('SHIELD_BROWSER_FIXTURE_TOKEN');
if ( !is_string($endpointTarget) || $endpointTarget === '' || !is_string($tokenFile) || $tokenFile === '' || !is_string($fixtureToken) || $fixtureToken === '' ) {
	fwrite(STDERR, "missing browser fixture endpoint environment\n");
	exit(2);
}
if ( !is_file($endpointSource) ) {
	fwrite(STDERR, "fixture endpoint source missing\n");
	exit(3);
}
if ( !is_dir(dirname($endpointTarget)) && !mkdir(dirname($endpointTarget), 0777, true) && !is_dir(dirname($endpointTarget)) ) {
	fwrite(STDERR, "failed to create mu-plugins directory\n");
	exit(4);
}
if ( !copy($endpointSource, $endpointTarget) ) {
	fwrite(STDERR, "failed to install fixture endpoint\n");
	exit(5);
}
if ( file_put_contents($tokenFile, $fixtureToken) === false ) {
	fwrite(STDERR, "failed to write fixture token\n");
	exit(6);
}
PHP;
		$this->processRunner->runOrThrow(
			[
				'docker',
				'exec',
				'-e',
				'SHIELD_BROWSER_FIXTURE_ENDPOINT_TARGET='.self::BROWSER_FIXTURE_ENDPOINT_TARGET,
				'-e',
				'SHIELD_BROWSER_FIXTURE_TOKEN_FILE='.self::BROWSER_FIXTURE_TOKEN_FILE,
				'-e',
				'SHIELD_BROWSER_FIXTURE_TOKEN='.$fixtureToken,
				$containerId,
				'php',
				'-r',
				$script,
			],
			$rootDir,
			$onOutput
		);
	}

	private function isBrowserLaneReady(
		string $rootDir,
		string $containerId,
		?string $fixtureToken,
		?array $hostManifest
	) :bool {
		if ( $fixtureToken === null || $hostManifest === null ) {
			return false;
		}

		$script = 'echo is_file('.\var_export( self::BROWSER_LANE_READY_MARKER, true ).') ? file_get_contents('.\var_export( self::BROWSER_LANE_READY_MARKER, true ).') : "";';
		$process = $this->processRunner->run(
			[
				'docker',
				'exec',
				$containerId,
				'php',
				'-r',
				$script,
			],
			$rootDir,
			static function () :void {}
		);
		if ( ( $process->getExitCode() ?? 1 ) !== 0 ) {
			return false;
		}

		$decoded = \json_decode( \trim( $process->getOutput() ), true );
		if ( !\is_array( $decoded ) ) {
			return false;
		}

		return (int)( $decoded[ 'schema_version' ] ?? 0 ) === self::BROWSER_LANE_READY_SCHEMA_VERSION
			&& (string)( $decoded[ 'site_url' ] ?? '' ) === $this->definition->siteUrl()
			&& (string)( $decoded[ 'db_name' ] ?? '' ) === $this->definition->dbName()
			&& (string)( $decoded[ 'admin_user' ] ?? '' ) === $this->definition->adminUser()
			&& (string)( $decoded[ 'profile' ] ?? '' ) === $this->definition->key()
			&& (string)( $decoded[ 'fixture_contract' ] ?? '' ) === self::BROWSER_FIXTURE_CONTRACT
			&& (string)( $decoded[ 'fixture_token_sha256' ] ?? '' ) === \hash( 'sha256', $fixtureToken )
			&& (string)( $decoded[ 'runtime_manifest_hash' ] ?? '' ) === $this->runtimeManifestHash( $hostManifest )
			&& (int)( $decoded[ 'expires_at_unix' ] ?? 0 ) > \time();
	}

	private function writeBrowserLaneReadyMarker(
		string $rootDir,
		string $containerId,
		string $fixtureToken,
		?array $hostManifest
	) :void {
		$createdAt = \time();
		$marker = \json_encode( [
			'schema_version'        => self::BROWSER_LANE_READY_SCHEMA_VERSION,
			'site_url'              => $this->definition->siteUrl(),
			'db_name'               => $this->definition->dbName(),
			'admin_user'            => $this->definition->adminUser(),
			'profile'               => $this->definition->key(),
			'fixture_contract'      => self::BROWSER_FIXTURE_CONTRACT,
			'fixture_token_sha256'  => \hash( 'sha256', $fixtureToken ),
			'runtime_manifest_hash' => $hostManifest === null ? '' : $this->runtimeManifestHash( $hostManifest ),
			'created_at_unix'       => $createdAt,
			'expires_at_unix'       => $createdAt + self::BROWSER_LANE_READY_TTL_SECONDS,
		], \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR );

		$script = <<<'PHP'
$markerPath = getenv('SHIELD_BROWSER_READY_MARKER');
$markerJson = getenv('SHIELD_BROWSER_READY_JSON');
if ( !is_string($markerPath) || $markerPath === '' || !is_string($markerJson) || $markerJson === '' ) {
	fwrite(STDERR, "missing browser readiness environment\n");
	exit(2);
}
if ( file_put_contents($markerPath, $markerJson) === false ) {
	fwrite(STDERR, "failed to write browser readiness marker\n");
	exit(3);
}
PHP;
		$this->processRunner->runOrThrow(
			[
				'docker',
				'exec',
				'-e',
				'SHIELD_BROWSER_READY_MARKER='.self::BROWSER_LANE_READY_MARKER,
				'-e',
				'SHIELD_BROWSER_READY_JSON='.$marker,
				$containerId,
				'php',
				'-r',
				$script,
			],
			$rootDir
		);
	}

	/**
	 * @param array<string,mixed> $hostManifest
	 */
	private function runtimeManifestHash( array $hostManifest ) :string {
		return \hash( 'sha256', \json_encode( $hostManifest, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR ) );
	}

	/**
	 * @param array<string,string|false> $dockerEnvOverrides
	 * @param array<string,string|false> $browserLabelEnv
	 * @return array<string,string|false>
	 */
	private function siteLabelEnvironment( string $rootDir, array $dockerEnvOverrides, array $browserLabelEnv ) :array {
		if ( $browserLabelEnv !== [] ) {
			return $browserLabelEnv;
		}

		$policy = $this->siteCleanupPolicy();
		if ( !$this->definition->usesSharedDatabase() ) {
			if ( $this->localSiteLabelEnvironment === null ) {
				$this->localSiteLabelEnvironment = $this->storedLocalSiteLabelEnvironment(
					$rootDir,
					$dockerEnvOverrides,
					$policy
				) ?? $this->newLocalSiteLabelEnvironment( $policy );
			}
			return $this->localSiteLabelEnvironment;
		}

		$runId = $this->runtimeRunId( $policy );
		return $policy->labelEnvironment(
			$runId,
			DockerHarnessLabels::LIFECYCLE_REUSABLE,
			$this->definition->key(),
			\gmdate( \DATE_ATOM, \time() + 7*24*60*60 ),
			$runId,
			DockerHarnessLabels::LIFECYCLE_REUSABLE,
			\gmdate( \DATE_ATOM, \time() + 30*24*60*60 )
		);
	}

	/**
	 * @param array<string,string|false> $dockerEnvOverrides
	 * @return array<string,string>|null
	 */
	private function storedLocalSiteLabelEnvironment(
		string $rootDir,
		array $dockerEnvOverrides,
		DockerCleanupPolicy $policy
	) :?array {
		$projectName = $this->definition->composeProjectName();
		$process = $this->processRunner->run(
			[
				'docker',
				'inspect',
				'--format',
				'{{json .Labels}}',
				$projectName.'_site-wp',
				$projectName.'_default',
			],
			$rootDir,
			static function () :void {
			},
			$dockerEnvOverrides
		);
		if ( ( $process->getExitCode() ?? 1 ) !== 0 ) {
			return null;
		}

		$labelSets = \preg_split( '/\R+/', \trim( $process->getOutput() ) ) ?: [];
		if ( \count( $labelSets ) !== 2 ) {
			return null;
		}

		try {
			$volumeLabels = \json_decode( $labelSets[ 0 ], true, 512, \JSON_THROW_ON_ERROR );
			$networkLabels = \json_decode( $labelSets[ 1 ], true, 512, \JSON_THROW_ON_ERROR );
		}
		catch ( \JsonException $e ) {
			return null;
		}
		if ( !\is_array( $volumeLabels ) || !\is_array( $networkLabels )
			|| !$this->areReusableLocalSiteLabels( $volumeLabels, $policy )
			|| !$this->areReusableLocalSiteLabels( $networkLabels, $policy ) ) {
			return null;
		}

		return $policy->labelEnvironment(
			(string)$networkLabels[ DockerHarnessLabels::RUN_ID ],
			(string)$networkLabels[ DockerHarnessLabels::LIFECYCLE ],
			$this->definition->key(),
			(string)$networkLabels[ DockerHarnessLabels::EXPIRES_AT ],
			(string)$volumeLabels[ DockerHarnessLabels::RUN_ID ],
			(string)$volumeLabels[ DockerHarnessLabels::LIFECYCLE ],
			(string)$volumeLabels[ DockerHarnessLabels::EXPIRES_AT ]
		);
	}

	/**
	 * @param array<string,mixed> $labels
	 */
	private function areReusableLocalSiteLabels( array $labels, DockerCleanupPolicy $policy ) :bool {
		$expiresAt = (string)( $labels[ DockerHarnessLabels::EXPIRES_AT ] ?? '' );
		return (string)( $labels[ DockerHarnessLabels::HARNESS ] ?? '' ) === $policy->harnessLabelValue()
			&& (string)( $labels[ DockerHarnessLabels::LANE ] ?? '' ) === $this->definition->key()
			&& (string)( $labels[ DockerHarnessLabels::LIFECYCLE ] ?? '' ) === DockerHarnessLabels::LIFECYCLE_REUSABLE
			&& (string)( $labels[ DockerHarnessLabels::RUN_ID ] ?? '' ) !== ''
			&& $expiresAt !== ''
			&& ( \strtotime( $expiresAt ) ?: 0 ) > \time();
	}

	/**
	 * @return array<string,string>
	 */
	private function newLocalSiteLabelEnvironment( DockerCleanupPolicy $policy ) :array {
		$runId = $this->runtimeRunId( $policy );
		return $policy->labelEnvironment(
			$runId,
			DockerHarnessLabels::LIFECYCLE_REUSABLE,
			$this->definition->key(),
			\gmdate( \DATE_ATOM, \time() + 7*24*60*60 ),
			$runId,
			DockerHarnessLabels::LIFECYCLE_REUSABLE,
			\gmdate( \DATE_ATOM, \time() + 30*24*60*60 )
		);
	}

	/**
	 * Stable labels: per-run values would make Compose recreate the service under other running lanes.
	 * @return array<string,string>
	 */
	private function sharedDatabaseLabelEnvironment() :array {
		return DockerCleanupPolicy::browser( 1 )->labelEnvironment(
			self::SHARED_DATABASE_RUN_ID,
			DockerHarnessLabels::LIFECYCLE_REUSABLE,
			'shared',
			self::SHARED_DATABASE_EXPIRES_AT,
			self::SHARED_DATABASE_RUN_ID,
			DockerHarnessLabels::LIFECYCLE_REUSABLE,
			self::SHARED_DATABASE_EXPIRES_AT
		);
	}

	private function siteCleanupPolicy() :DockerCleanupPolicy {
		if ( $this->definition->usesSharedDatabase() ) {
			return DockerCleanupPolicy::browser( 1 );
		}

		return $this->definition->key() === 'test'
			? DockerCleanupPolicy::testSite()
			: DockerCleanupPolicy::devSite();
	}

	private function runtimeRunId( DockerCleanupPolicy $policy ) :string {
		if ( $this->runId === '' ) {
			$this->runId = 'shield-plugin-'.$policy->scope().'-'.\gmdate( 'YmdHis' ).'-'.\bin2hex( \random_bytes( 3 ) );
		}

		return $this->runId;
	}

	/**
	 * @param string[] $composeFiles
	 * @param string[] $subCommand
	 * @return string[]
	 */
	private function buildComposeCommandForExecution( array $composeFiles, array $subCommand ) :array {
		$command = [ 'docker', 'compose' ];
		foreach ( $composeFiles as $composeFile ) {
			$command[] = '-f';
			$command[] = $composeFile;
		}
		return \array_merge( $command, $subCommand );
	}

	/**
	 * @param string[] $command
	 */
	private function diagnoseCommandFailure(
		string $summary,
		array $command,
		int $exitCode,
		string $stdout = '',
		string $stderr = ''
	) :string {
		$message = $summary
			."\nLane key: ".$this->definition->key()
			."\nSite URL: ".$this->definition->siteUrl()
			."\nDatabase: ".$this->definition->dbName()
			."\nCompose project: ".$this->definition->composeProjectName()
			."\nExit code: ".$exitCode
			."\nCommand: ".$this->formatCommand( $command );
		if ( \trim( $stderr ) !== '' ) {
			$message .= "\nStderr: ".$this->trimDiagnosticBuffer( $stderr );
		}
		if ( \trim( $stdout ) !== '' ) {
			$message .= "\nStdout: ".$this->trimDiagnosticBuffer( $stdout );
		}
		$message .= "\nNext diagnostic: SHIELD_BROWSER_LANE_INDEX=".$this->extractLaneIndexForDiagnostic()
			.' php bin/shield test:site:status';

		return $message;
	}

	/**
	 * @param string[] $command
	 */
	private function formatCommand( array $command ) :string {
		return \implode( ' ', \array_map(
			static fn( string $part ) :string => \preg_match( '/\s/', $part ) === 1 ? '"'.$part.'"' : $part,
			$command
		) );
	}

	private function trimDiagnosticBuffer( string $buffer ) :string {
		$buffer = \trim( $buffer );
		if ( \strlen( $buffer ) <= 1200 ) {
			return $buffer;
		}
		return \substr( $buffer, 0, 1200 ).'...';
	}

	private function writeProgress( string $message, ?callable $onOutput = null ) :void {
		if ( $onOutput !== null ) {
			$onOutput( Process::OUT, $message.\PHP_EOL );
			return;
		}

		echo $message.\PHP_EOL;
	}

	private function extractLaneIndexForDiagnostic() :string {
		if ( \preg_match( '/browser-lane-(\d+)/', $this->definition->key(), $matches ) === 1 ) {
			return $matches[ 1 ];
		}
		return '1';
	}

}
