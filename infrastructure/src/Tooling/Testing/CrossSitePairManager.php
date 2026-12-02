<?php declare( strict_types=1 );

namespace FernleafSystems\ShieldPlatform\Tooling\Testing;

use FernleafSystems\ShieldPlatform\Tooling\Process\ProcessRunner;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

class CrossSitePairManager {

	private const COMPOSE_FILE = 'tests/docker/docker-compose.cross-site.yml';
	private const COMPOSE_PROJECT_NAME = 'shield-cross-site';
	private const DB_SERVICE_NAME = 'db';
	private const DB_ROOT_PASSWORD = 'testpass';
	private const MASTER = 'master';
	private const SLAVE = 'slave';
	private const MASTER_WORDPRESS_SERVICE = 'wordpress-master';
	private const SLAVE_WORDPRESS_SERVICE = 'wordpress-slave';
	private const MASTER_WPCLI_SERVICE = 'wp-cli-master';
	private const SLAVE_WPCLI_SERVICE = 'wp-cli-slave';
	private const MASTER_INTERNAL_URL = 'http://wordpress-master.shield-cross-site.example.com';
	private const SLAVE_INTERNAL_URL = 'http://wordpress-slave.shield-cross-site.example.com';
	private const MASTER_DB_NAME = 'shield_cross_site_master';
	private const SLAVE_DB_NAME = 'shield_cross_site_slave';
	private const MASTER_HOST_PORT = '8892';
	private const SLAVE_HOST_PORT = '8893';
	private const REUSABLE_DOCKER_RUN_ID = 'shield-plugin-cross-site-reusable';
	private const REUSABLE_DOCKER_EXPIRES_AT = '2037-12-31T23:59:59+00:00';
	private const HELPER_FILE = '/app/tests/Helpers/CrossSite/CrossSiteRuntime.php';
	private const PUBLIC_VERSION = '22.1.3';
	private const PLUGIN_SLUG = 'wp-simple-firewall';
	private const PLUGIN_FILE = 'wp-simple-firewall/icwp-wpsf.php';
	private const PUBLIC_IMPORT_FIXTURE = '/app/tests/fixtures/cross-site/public-22.1.3-import.json';
	private const PUBLIC_RUNTIME_FIXTURE = '/app/tests/fixtures/cross-site/public-22.1.3-runtime.php';
	private const PUBLIC_RUNTIME_TARGET = '/var/www/html/wp-content/mu-plugins/shield-cross-site-public-22.1.3-runtime.php';
	private const PUBLIC_RUNTIME_API_KEY = 'shield-cross-site-public-license-key';
	private const PUBLIC_RUNTIME_SITE_SECRET = '0123456789abcdef0123456789abcdef01234567';
	private const AUTOMATIC_CRON_BLOCKER_FIXTURE = '/app/tests/fixtures/cross-site/block-automatic-cron.php';
	private const AUTOMATIC_CRON_BLOCKER_TARGET = '/var/www/html/wp-content/mu-plugins/shield-cross-site-block-automatic-cron.php';
	private const B2_CALLBACK_OBSERVER_FIXTURE = '/app/tests/fixtures/cross-site/b2-callback-observer.php';
	private const B2_CALLBACK_OBSERVER_TARGET = '/var/www/html/wp-content/mu-plugins/shield-cross-site-b2-callback-observer.php';
	private const GROUP_C_QUEUE_FIXTURE = '/app/tests/fixtures/cross-site/group-c-queue.php';
	private const GROUP_C_QUEUE_TARGET = '/var/www/html/wp-content/mu-plugins/shield-cross-site-group-c-queue.php';
	private const EXPORT_SUCCESS_FAILURE_FIXTURE = '/app/tests/fixtures/cross-site/export-success-write-failure.php';
	private const EXPORT_SUCCESS_FAILURE_TARGET = '/var/www/html/wp-content/mu-plugins/shield-cross-site-export-success-write-failure.php';
	private const UPDATE_PROVIDER_FIXTURE = '/app/tests/fixtures/upgrade-public/update-provider.php';
	private const UPDATE_CONFIG_FIXTURE = '/app/tests/fixtures/upgrade-public/write-update-config.php';
	private const UPDATE_PACKAGE_DIR = '/var/www/html/wp-content/uploads/shield-cross-site-upgrade';
	private const UPDATE_PACKAGE_FILE = self::UPDATE_PACKAGE_DIR.'/wp-simple-firewall-current.zip';
	private const ARCHIVE_WORKSPACE = 'tmp/cross-site-test-lane/archive-workspace';
	private const SITE_ARTIFACTS = [
		self::AUTOMATIC_CRON_BLOCKER_TARGET,
		self::B2_CALLBACK_OBSERVER_TARGET,
		self::GROUP_C_QUEUE_TARGET,
		self::EXPORT_SUCCESS_FAILURE_TARGET,
		self::PUBLIC_RUNTIME_TARGET,
		'/var/www/html/wp-content/mu-plugins/shield-upgrade-test-update-provider.php',
		'/var/www/html/wp-content/shield-upgrade-test',
		self::UPDATE_PACKAGE_DIR,
		'/var/www/html/wp-content/plugins/wp-simple-firewall',
	];
	private const STATUS_ACTIVE = 'active';
	private const QUEUE_IDLE = 'idle';
	private const QUEUE_QUEUED = 'queued';
	private const QUEUE_WAITING_EXPORT = 'waiting_export';
	private const EXPORT_RESULT_SUCCESS = 'success';
	private const EXPORT_RESULT_TIMEOUT = 'export_timeout';
	private const WP_CLI_INVALID_CRON_EVENT = 'Invalid cron event';
	private const B2_CASES = [ 'B2-01', 'B2-02', 'B2-07', 'B2-09' ];
	private const E_CASES = [ 'E-01', 'E-02' ];

	private ProcessRunner $processRunner;

	private TestingEnvironmentResolver $environmentResolver;

	private DockerComposeExecutor $dockerComposeExecutor;

	private LocalSiteRuntimeRefresher $runtimeRefresher;

	private SourceSetupCacheCoordinator $setupCacheCoordinator;

	private PublicUpgradePackageZipResolver $packageZipResolver;

	private string $lastStage = 'not started';

	/** @var array<string,mixed> */
	private array $lastDiagnostics = [];

	public function __construct(
		?ProcessRunner $processRunner = null,
		?TestingEnvironmentResolver $environmentResolver = null,
		?DockerComposeExecutor $dockerComposeExecutor = null,
		?LocalSiteRuntimeRefresher $runtimeRefresher = null,
		?SourceSetupCacheCoordinator $setupCacheCoordinator = null,
		?PublicUpgradePackageZipResolver $packageZipResolver = null
	) {
		$this->processRunner = $processRunner ?? new ProcessRunner();
		$this->environmentResolver = $environmentResolver ?? new TestingEnvironmentResolver( $this->processRunner );
		$this->dockerComposeExecutor = $dockerComposeExecutor ?? new DockerComposeExecutor( $this->processRunner );
		$this->runtimeRefresher = $runtimeRefresher ?? new LocalSiteRuntimeRefresher( $this->processRunner );
		$this->setupCacheCoordinator = $setupCacheCoordinator ?? new SourceSetupCacheCoordinator();
		$this->packageZipResolver = $packageZipResolver ?? new PublicUpgradePackageZipResolver( $this->processRunner );
	}

	public function prepare( string $rootDir, bool $showSetupOutput = false ) :void {
		$this->lastDiagnostics = [];
		$onOutput = $this->setupOutputHandler( $showSetupOutput );
		$showDockerOutput = $showSetupOutput;

		$this->stage( 'preflight' );
		$this->runPreflightChecks( $rootDir, $onOutput );
		$envOverrides = $this->buildRuntimeEnvOverrides( $rootDir );
		$composeFiles = $this->buildComposeFiles();

		$this->stage( 'start cross-site database' );
		$exitCode = $this->dockerComposeExecutor->run(
			$rootDir,
			$composeFiles,
			$this->buildDatabaseUpCommand(),
			$envOverrides,
			$onOutput,
			$showDockerOutput
		);
		if ( $exitCode !== 0 ) {
			throw $this->composeFailureException(
				'Failed to start the cross-site Docker database service.',
				$this->buildDatabaseUpCommand(),
				$exitCode
			);
		}

		$this->stage( 'start cross-site services' );
		$exitCode = $this->dockerComposeExecutor->run(
			$rootDir,
			$composeFiles,
			[
				'up',
				'-d',
				self::MASTER_WORDPRESS_SERVICE,
				self::SLAVE_WORDPRESS_SERVICE,
			],
			$envOverrides,
			$onOutput,
			$showDockerOutput
		);
		if ( $exitCode !== 0 ) {
			throw $this->composeFailureException(
				'Failed to start the cross-site WordPress services.',
				[ 'up', '-d', self::MASTER_WORDPRESS_SERVICE, self::SLAVE_WORDPRESS_SERVICE ],
				$exitCode
			);
		}

	}

	public function preparePublicRuntimeScenario( string $rootDir, bool $showSetupOutput = false ) :void {
		$envOverrides = $this->buildRuntimeEnvOverrides( $rootDir );
		$onOutput = $this->setupOutputHandler( $showSetupOutput );

		$this->stage( 'remove stale public scenario inventory' );
		$this->removeAndAssertOwnedArtifacts( $rootDir );
		$this->stage( 'reset public scenario schemas' );
		$this->createDatabases( $rootDir, $envOverrides, $onOutput );
		$this->provisionSites( $rootDir, $envOverrides, $onOutput, true );
	}

	public function prepareCurrentRuntimeScenario( string $rootDir, bool $showSetupOutput = false ) :void {
		$envOverrides = $this->buildRuntimeEnvOverrides( $rootDir );
		$onOutput = $this->setupOutputHandler( $showSetupOutput );

		$this->stage( 'remove public scenario inventory' );
		$this->removeAndAssertOwnedArtifacts( $rootDir );
		$this->stage( 'reset current scenario schemas' );
		$this->createDatabases( $rootDir, $envOverrides, $onOutput );
		$this->refreshCheckoutRuntimeWithEnvironment( $rootDir, $envOverrides, $onOutput );
		$this->stage( 'install current automatic cron blocker fixture' );
		$this->installAutomaticCronBlockerFixture( $rootDir );
		$this->stage( 'install B2 callback observer fixture' );
		$this->installB2CallbackObserverFixture( $rootDir );
		$this->stage( 'install Group C queue fixture' );
		$this->installGroupCQueueFixture( $rootDir );
		$this->stage( 'install Group E export-success failure fixture' );
		$this->installExportSuccessFailureFixture( $rootDir );
	}

	public function cleanupRun( string $rootDir ) :void {
		$failures = [];
		try {
			$this->stage( 'remove final cross-site artifact inventory' );
			$this->removeAndAssertOwnedArtifacts( $rootDir );
		}
		catch ( \Throwable $exception ) {
			$failures[] = $exception;
		}
		try {
			$this->stage( 'drop final cross-site schemas' );
			$this->dropAndAssertOwnedDatabasesAbsent( $rootDir );
		}
		catch ( \Throwable $exception ) {
			$failures[] = $exception;
		}
		if ( $failures !== [] ) {
			throw new \RuntimeException(
				'Cross-site cleanup failed: '.\implode( ' | ', \array_map(
					static fn( \Throwable $exception ) :string => $exception->getMessage(),
					$failures
				) )
			);
		}
	}

	public function runPublicUpgradeScenario( string $rootDir ) :void {
		$archiveWorkspace = Path::join( $rootDir, self::ARCHIVE_WORKSPACE );
		$this->stage( 'build checkout package for public upgrade' );
		$artifacts = PublicUpgradeArtifacts::resolve( $rootDir, $archiveWorkspace );
		$artifacts->resetForRun();
		$metadata = $this->packageZipResolver->resolve( $rootDir, null, $artifacts );
		$this->assertUpgradePackageMetadata( $metadata );
		$this->lastDiagnostics[ 'public_upgrade_package' ] = [
			'path' => $metadata->zipPath(),
			'version' => $metadata->version(),
			'plugin_file' => $metadata->pluginFile(),
		];

		$this->stage( 'install public Shield on cross-site pair' );
		foreach ( [ self::MASTER, self::SLAVE ] as $site ) {
			$this->installPublicPlugin( $rootDir, $site );
		}

		$this->stage( 'install cross-site automatic cron blocker fixture' );
		$this->installAutomaticCronBlockerFixture( $rootDir );

		try {
			$this->stage( 'install public 22.1.3 runtime fixture' );
			$this->installPublicRuntimeFixture( $rootDir );

			$this->stage( 'connect public slave to master' );
			foreach ( [ self::MASTER, self::SLAVE ] as $site ) {
				$this->wpCapture( $rootDir, $site, [
					'shield',
					'pro-license',
					'--action=activate',
					'--api-key='.self::PUBLIC_RUNTIME_API_KEY,
					'--force',
				] );
			}
			$this->wpCapture( $rootDir, self::SLAVE, [
				'shield',
				'import',
				'--source='.self::MASTER_INTERNAL_URL,
				'--site-secret='.self::PUBLIC_RUNTIME_SITE_SECRET,
				'--slave=add',
				'--force',
			] );
			$this->lastDiagnostics[ 'public_connection_options' ] = $this->publicCliOptionsSnapshot( $rootDir, self::SLAVE );

			$this->stage( 'import public master fixture' );
			$this->wpCapture( $rootDir, self::MASTER, [
				'shield',
				'import',
				'--source='.self::PUBLIC_IMPORT_FIXTURE,
				'--force',
			] );

			$this->stage( 'set public master legacy sync value' );
			$this->setShieldOptionViaCli( $rootDir, self::MASTER, 'importexport_enable', 'Y' );
			$this->assertPublicCliOption( $rootDir, self::MASTER, 'importexport_enable', 'Y' );
			$this->lastDiagnostics[ 'public_master_legacy_value' ] = [
				'importexport_enable' => 'Y',
			];

			$this->stage( 'set distinct public slave options' );
			foreach ( [
				'display_plugin_badge' => 'disabled',
				'visitor_address_source' => 'AUTO_DETECT_IP',
				'enable_tracking' => 'N',
			] as $key => $value ) {
				$this->setShieldOptionViaCli( $rootDir, self::SLAVE, $key, $value );
				$this->assertPublicCliOption( $rootDir, self::SLAVE, $key, $value );
			}
			$this->lastDiagnostics[ 'public_pre_transfer_options' ] = [
				'display_plugin_badge' => 'disabled',
				'visitor_address_source' => 'AUTO_DETECT_IP',
				'enable_tracking' => 'N',
			];

			$this->stage( 'run public cross-site cron sync' );
			$this->runPublicCronSync( $rootDir );
			$this->assertPublicCliOption( $rootDir, self::SLAVE, 'display_plugin_badge', 'light' );
			$this->assertPublicCliOption( $rootDir, self::SLAVE, 'visitor_address_source', 'REMOTE_ADDR' );
			$this->assertPublicCliOption( $rootDir, self::SLAVE, 'enable_tracking', 'N' );
		}
		finally {
			$this->stage( 'remove public 22.1.3 runtime fixture' );
			$this->removePublicRuntimeFixture( $rootDir );
		}

		$this->stage( 'configure cross-site update provider' );
		$this->configureUpdateProvider( $rootDir, $metadata );

		$this->stage( 'update cross-site pair through WordPress' );
		$updates = [];
		foreach ( [ self::MASTER, self::SLAVE ] as $site ) {
			$result = $this->runPluginUpdate( $rootDir, $site );
			$this->assertPluginUpdateResult( $result, $metadata );
			$this->assertInstalledPluginVersion( $rootDir, $site, $metadata->version(), 'native update' );
			$updates[ $site ] = $result;
		}
		$this->lastDiagnostics[ 'public_upgrade_results' ] = $updates;

		$this->stage( 'process migrated master queue' );
		$this->runMasterSitesQueueEvent( $rootDir );

		$this->stage( 'capture migrated master state' );
		$migrationBeforeSlaveImport = $this->runHelper( $rootDir, self::MASTER, 'migration-state' );
		$queueBeforeSlaveImport = $this->runHelper( $rootDir, self::MASTER, 'queue-state' );
		$this->lastDiagnostics[ 'master_queue_after_notify_dispatch' ] = $queueBeforeSlaveImport;
		$this->assertPostNotifyDispatchQueueState( $queueBeforeSlaveImport );
		$this->assertPublicMigrationState( $migrationBeforeSlaveImport );

		$this->stage( 'reset current slave values before scheduled import' );
		foreach ( [
			'display_plugin_badge' => 'disabled',
			'visitor_address_source' => 'AUTO_DETECT_IP',
			'enable_tracking' => 'N',
		] as $key => $value ) {
			$this->setShieldOptionViaCli( $rootDir, self::SLAVE, $key, $value );
			$this->assertPublicCliOption( $rootDir, self::SLAVE, $key, $value );
		}
		$slaveBeforeImport = $this->publicSlaveSnapshot( $rootDir );
		$this->assertPublicSlaveOptions( $slaveBeforeImport, 'disabled', 'AUTO_DETECT_IP', 'N', 'before current import' );

		$this->stage( 'run scheduled migrated slave import' );
		$this->runScheduledCronEvent(
			$rootDir,
			self::SLAVE,
			(array)$slaveBeforeImport[ 'cron' ],
			'import_hook',
			'import_scheduled'
		);
		$queueAfterImport = $this->runHelper( $rootDir, self::MASTER, 'queue-state' );
		$this->assertPostExportQueueState( $queueAfterImport );
		$this->assertPublicQueueTransition( $queueBeforeSlaveImport, $queueAfterImport );

		$this->stage( 'assert scheduled import causality' );
		$migrationAfterSlaveImport = $this->runHelper( $rootDir, self::MASTER, 'migration-state' );
		$slaveAfterImport = $this->publicSlaveSnapshot( $rootDir );
		$this->assertPublicSlaveOptions( $slaveAfterImport, 'light', 'REMOTE_ADDR', 'N', 'after current import' );
		$this->assertMigrationStateUnchanged( $migrationBeforeSlaveImport, $migrationAfterSlaveImport );
		$this->lastDiagnostics[ 'public_migration' ] = [
			'before_slave_import' => $migrationBeforeSlaveImport,
			'after_slave_import' => $migrationAfterSlaveImport,
			'queue_before_slave_import' => $queueBeforeSlaveImport,
			'queue_after_slave_import' => $queueAfterImport,
			'slave_before_import' => $slaveBeforeImport,
			'slave_after_import' => $slaveAfterImport,
		];
		$this->assertExportsMatch( $rootDir, (array)( $migrationBeforeSlaveImport[ 'root_xfer_excluded' ] ?? [] ) );
	}

	public function runImportExportScenario( string $rootDir ) :void {
		$this->setupCurrentConnectedPair( $rootDir );
		$this->runCurrentImportExportExchange( $rootDir );

		$this->stage( 'verify Group C HTTP continuation and recovery' );
		$this->runGroupCQueueLifecycleEvidence( $rootDir );
	}

	public function runB2Case( string $rootDir, string $case ) :void {
		if ( !\in_array( $case, self::B2_CASES, true ) ) {
			throw new \InvalidArgumentException( 'Unsupported B2 cross-site case: '.$case );
		}

		$this->setupCurrentConnectedPair( $rootDir );
		if ( $case === 'B2-01' ) {
			$this->runB2HistoricalNoIdCase( $rootDir );
		}
		elseif ( $case === 'B2-02' ) {
			$this->runCurrentImportExportExchange( $rootDir );
		}
		elseif ( $case === 'B2-07' ) {
			$this->runB2ExpiredCallbackCase( $rootDir );
		}
		else {
			$this->runB2RetryAfterCooldownCase( $rootDir );
		}
	}

	public function runECase( string $rootDir, string $case ) :void {
		if ( !\in_array( $case, self::E_CASES, true ) ) {
			throw new \InvalidArgumentException( 'Unsupported Group E cross-site case: '.$case );
		}

		$this->setupCurrentConnectedPair( $rootDir );
		$this->runExportSuccessPersistenceCase( $rootDir, $case );
	}

	private function setupCurrentConnectedPair( string $rootDir ) :void {
		$this->stage( 'setup cross-site runtime state' );
		$this->runHelper( $rootDir, self::MASTER, 'setup', [ 'role' => self::MASTER ] );
		$this->runHelper( $rootDir, self::SLAVE, 'setup', [ 'role' => self::SLAVE ] );

		$this->stage( 'read master import secret' );
		$secret = (string)( $this->runHelper( $rootDir, self::MASTER, 'secret' )[ 'secret' ] ?? '' );
		if ( $secret === '' ) {
			throw new \RuntimeException( 'Master import/export secret was empty.' );
		}

		$this->stage( 'connect slave to master' );
		$this->wpCapture( $rootDir, self::SLAVE, [
			'shield',
			'import',
			'--source='.self::MASTER_INTERNAL_URL,
			'--site-secret='.$secret,
			'--slave=add',
			'--force',
		] );

		$this->stage( 'assert cross-site network state' );
		$network = [
			'master' => $this->runHelper( $rootDir, self::MASTER, 'state' ),
			'slave'  => $this->runHelper( $rootDir, self::SLAVE, 'state' ),
		];
		$masterState = $network[ 'master' ];
		$slaveState = $network[ 'slave' ];
		if ( !\is_array( $masterState )
			 || !\in_array( self::SLAVE_INTERNAL_URL, $masterState[ 'sync_site_urls' ] ?? [], true ) ) {
			throw new \RuntimeException( 'Master sync-sites registry does not contain the slave internal URL.' );
		}
		$this->assertRegistryContainsSlave( $masterState, 'after slave connection' );
		if ( !\is_array( $slaveState ) || ( $slaveState[ 'master_url' ] ?? '' ) !== self::MASTER_INTERNAL_URL ) {
			throw new \RuntimeException( 'Slave master URL was not set to the master internal URL.' );
		}
	}

	private function runCurrentImportExportExchange( string $rootDir ) :void {
		$this->stage( 'reset B2-02 callback observer' );
		$observer = $this->resetB2CallbackObserver( $rootDir, 'B2-02' );
		$b2Before = $this->b2Snapshots( $rootDir );
		$b2Before[ 'client' ][ 'callback_observer' ][ 'positive_control_count' ] =
			(int)$observer[ 'positive_control_count' ];

		$this->stage( 'apply master option corpus' );
		$corpus = $this->runHelper( $rootDir, self::MASTER, 'apply-corpus' );
		$this->lastDiagnostics[ 'corpus' ] = $this->summariseCorpusDiagnostics( $corpus );

		$this->stage( 'trigger master option-save notification' );
		$this->lastDiagnostics[ 'legacy_notify' ] = $this->runHelper( $rootDir, self::MASTER, 'run-notify-hook' );

		$this->stage( 'process master DB-backed site queue' );
		$this->processMasterSitesQueue( $rootDir );

		$this->stage( 'wait for slave import completion' );
		$queueAfterImport = $this->waitForSlaveImportCompletion( $rootDir );
		$this->assertPostExportQueueState( $queueAfterImport );

		$this->stage( 'compare exported option payloads' );
		$this->assertExportsMatch( $rootDir );

		$this->stage( 'assert B2-02 matching stored-ID exchange' );
		$b2Evidence = $this->buildB2StoredIdEvidence( $b2Before, $this->b2Snapshots( $rootDir ) );
		$this->lastDiagnostics[ 'b2_02' ] = $b2Evidence;
		$this->assertB2StoredIdExchange( $b2Evidence );
	}

	private function runExportSuccessPersistenceCase( string $rootDir, string $case ) :void {
		$this->stage( $case.' apply master option corpus' );
		$corpus = $this->runHelper( $rootDir, self::MASTER, 'apply-corpus' );
		$this->lastDiagnostics[ 'corpus' ] = $this->summariseCorpusDiagnostics( $corpus );

		$this->stage( $case.' trigger master notification' );
		$this->runHelper( $rootDir, self::MASTER, 'run-notify-hook' );
		$this->processMasterSitesQueue( $rootDir );

		$failureCount = $case === 'E-01' ? 2 : 1;
		$this->stage( $case.' configure export-success write failure' );
		$configured = $this->runHelper( $rootDir, self::MASTER, 'e-configure-export-success-failures', [
			'failures' => $failureCount,
		] );
		if ( empty( $configured[ 'active' ] )
			 || empty( $configured[ 'enabled' ] )
			 || (int)( $configured[ 'failure_limit' ] ?? -1 ) !== $failureCount ) {
			throw new \RuntimeException( $case.' could not configure the bounded master write failure.' );
		}

		$this->stage( $case.' run the scheduled client import' );
		$slaveCron = $this->runHelper( $rootDir, self::SLAVE, 'cron-state' );
		$this->runScheduledCronEvent( $rootDir, self::SLAVE, $slaveCron, 'import_hook', 'import_scheduled' );

		$this->stage( $case.' prove client settings application' );
		$this->assertExportsMatch( $rootDir );
		$queueAfterImport = $this->runHelper( $rootDir, self::MASTER, 'queue-state' );
		$fixture = $this->runHelper( $rootDir, self::MASTER, 'e-export-success-fixture-state' );
		$this->lastDiagnostics[ \strtolower( \str_replace( '-', '_', $case ) ) ] = [
			'fixture' => $fixture,
			'queue_after_client_import' => $queueAfterImport,
		];

		if ( $case === 'E-02' ) {
			$this->assertPostExportQueueState( $queueAfterImport );
			if ( (int)( $fixture[ 'attempts' ] ?? -1 ) !== 2 ) {
				throw new \RuntimeException( 'E-02 did not perform exactly two export-success write attempts.' );
			}
			return;
		}

		$row = $this->findRegistryRow( (array)( $queueAfterImport[ 'rows' ] ?? [] ), self::SLAVE_INTERNAL_URL );
		if ( !\is_array( $row )
			 || ( $row[ 'queue_status' ] ?? '' ) !== self::QUEUE_WAITING_EXPORT
			 || (int)( $row[ 'last_export_success_at' ] ?? 0 ) >= (int)( $row[ 'last_export_request_at' ] ?? 0 )
			 || (int)( $row[ 'last_export_success_at' ] ?? 0 ) >= (int)( $row[ 'last_ping_success_at' ] ?? 0 ) ) {
			throw new \RuntimeException( 'E-01 did not preserve the waiting master row after persistent write failure.' );
		}

		$this->stage( 'E-01 expire grace and run existing timeout maintenance' );
		$recovery = $this->runHelper( $rootDir, self::MASTER, 'e-expire-export-wait', [
			'expected_url' => self::SLAVE_INTERNAL_URL,
		] );
		$this->lastDiagnostics[ 'e_01' ][ 'recovery' ] = $recovery;
		$before = (array)( $recovery[ 'before' ] ?? [] );
		$after = (array)( $recovery[ 'after' ] ?? [] );
		$recoveryQueue = (array)( $recovery[ 'queue' ] ?? [] );
		if ( ( $after[ 'queue_status' ] ?? '' ) !== self::QUEUE_QUEUED
			 || ( $after[ 'last_export_result_code' ] ?? '' ) !== self::EXPORT_RESULT_TIMEOUT
			 || (int)( $after[ 'expected_export_by' ] ?? -1 ) !== 0
			 || (int)( $after[ 'consecutive_failures' ] ?? 0 ) !== (int)( $before[ 'consecutive_failures' ] ?? 0 ) + 1
			 || (int)( $after[ 'next_ping_at' ] ?? 0 ) <= (int)( $after[ 'updated_at' ] ?? 0 )
			 || (int)( $after[ 'ping_attempts_total' ] ?? -1 ) !== (int)( $before[ 'ping_attempts_total' ] ?? -2 )
			 || (int)( $recoveryQueue[ 'due_count' ] ?? -1 ) !== 0 ) {
			throw new \RuntimeException( 'E-01 did not retain the existing timeout and first-backoff recovery.' );
		}
		if ( (int)( $fixture[ 'attempts' ] ?? -1 ) !== 2 ) {
			throw new \RuntimeException( 'E-01 did not perform exactly two bounded export-success write attempts.' );
		}
	}

	private function runB2HistoricalNoIdCase( string $rootDir ) :void {
		$this->stage( 'B2-01 prepare historical no-ID state' );
		$before = [
			'master' => $this->runHelper( $rootDir, self::MASTER, 'b2-prepare-master-row' ),
			'client' => $this->runHelper( $rootDir, self::SLAVE, 'b2-prepare-client' ),
		];

		$this->stage( 'B2-01 run production client pull' );
		$action = $this->runHelper( $rootDir, self::SLAVE, 'b2-pull' );
		$after = $this->b2Snapshots( $rootDir );
		$evidence = $this->buildB2Evidence( $before, $action, $after );
		$this->lastDiagnostics[ 'b2_01' ] = $evidence;
		$this->assertB2HistoricalNoId( $evidence );
	}

	private function runB2ExpiredCallbackCase( string $rootDir ) :void {
		$this->stage( 'B2-07 prepare historical no-ID state' );
		$this->runHelper( $rootDir, self::MASTER, 'b2-prepare-master-row' );
		$this->runHelper( $rootDir, self::SLAVE, 'b2-prepare-client' );

		$this->stage( 'B2-07 reset callback observer' );
		$observer = $this->resetB2CallbackObserver( $rootDir, 'B2-07' );
		$before = $this->b2Snapshots( $rootDir );
		$before[ 'client' ][ 'callback_observer' ][ 'positive_control_count' ] =
			(int)$observer[ 'positive_control_count' ];

		$this->stage( 'B2-07 send export request with expired callback eligibility' );
		$action = $this->runHelper( $rootDir, self::SLAVE, 'b2-expired-export-request' );
		$evidence = $this->buildB2ExpiredCallbackEvidence( $before, $action, $this->b2Snapshots( $rootDir ) );
		$this->lastDiagnostics[ 'b2_07' ] = $evidence;
		$this->assertB2ExpiredCallbackRejection( $evidence );
	}

	/** @return array<string,mixed> */
	private function resetB2CallbackObserver( string $rootDir, string $case ) :array {
		$observer = $this->runHelper( $rootDir, self::SLAVE, 'b2-reset-callback-observer' );
		if ( empty( $observer[ 'active' ] )
			 || (int)( $observer[ 'positive_control_count' ] ?? 0 ) !== 1
			 || (int)( $observer[ 'count' ] ?? -1 ) !== 0 ) {
			throw new \RuntimeException( $case.' callback observer was not active and reset.' );
		}
		return $observer;
	}

	private function runB2RetryAfterCooldownCase( string $rootDir ) :void {
		$this->stage( 'B2-09 prepare cleared callback cooldown' );
		$this->runHelper( $rootDir, self::MASTER, 'b2-prepare-retry-after-cooldown' );
		$this->runHelper( $rootDir, self::SLAVE, 'b2-prepare-client' );

		$this->stage( 'B2-09 reset callback observer' );
		$observer = $this->resetB2CallbackObserver( $rootDir, 'B2-09' );
		$before = $this->b2Snapshots( $rootDir );
		$before[ 'client' ][ 'callback_observer' ][ 'positive_control_count' ] =
			(int)$observer[ 'positive_control_count' ];

		$this->stage( 'B2-09 run Sync settings now production pull' );
		$action = $this->runHelper( $rootDir, self::SLAVE, 'b2-pull' );
		$evidence = $this->buildB2Evidence( $before, $action, $this->b2Snapshots( $rootDir ) );
		$evidence[ 'case' ] = 'B2-09';
		$evidence[ 'retry_action' ] = 'Sync settings now';
		$evidence[ 'callback_observer' ] = $this->buildB2CallbackObserverEvidence( $before, $evidence[ 'after' ] );
		$this->lastDiagnostics[ 'b2_09' ] = $evidence;
		$this->assertB2RetryAfterCooldown( $evidence );
	}

	/**
	 * @return array{master:array<string,mixed>,client:array<string,mixed>}
	 */
	private function b2Snapshots( string $rootDir ) :array {
		return [
			'master' => $this->runHelper( $rootDir, self::MASTER, 'b2-snapshot', [
				'role' => 'master',
				'expected_url' => self::SLAVE_INTERNAL_URL,
			] ),
			'client' => $this->runHelper( $rootDir, self::SLAVE, 'b2-snapshot', [
				'role' => 'client',
			] ),
		];
	}

	/**
	 * @param array{master:array<string,mixed>,client:array<string,mixed>} $before
	 * @param array<string,mixed> $action
	 * @param array{master:array<string,mixed>,client:array<string,mixed>} $after
	 * @return array<string,mixed>
	 */
	private function buildB2Evidence( array $before, array $action, array $after ) :array {
		$beforeAttempt = (int)( $before[ 'master' ][ 'row' ][ 'handshake_attempt_at' ] ?? 0 );
		$afterAttempt = (int)( $after[ 'master' ][ 'row' ][ 'handshake_attempt_at' ] ?? 0 );
		$verificationResult = (string)( $after[ 'master' ][ 'row' ][ 'verification' ][ 'result' ] ?? '' );
		$callbackBranchObserved = $afterAttempt > $beforeAttempt && \in_array( $verificationResult, [
			'verification_passed',
			'callback_transport_failure',
			'callback_invalid_response',
			'callback_did_not_confirm',
		], true );

		return [
			'case' => 'B2-01',
			'before' => $before,
			'action' => $action,
			'after' => $after,
			'callback_branch_observed' => $callbackBranchObserved,
		];
	}

	/** @param array<string,mixed> $evidence */
	private function assertB2HistoricalNoId( array $evidence, string $case = 'B2-01' ) :void {
		$this->assertB2ActiveAssociatedPrecondition( $evidence );
		if ( !empty( $evidence[ 'before' ][ 'master' ][ 'row' ][ 'stored_import_id_present' ] )
			 || empty( $evidence[ 'action' ][ 'success' ] )
			 || (int)( $evidence[ 'action' ][ 'duration_ms' ] ?? -1 ) < 0
			 || empty( $evidence[ 'callback_branch_observed' ] )
			 || empty( $evidence[ 'after' ][ 'master' ][ 'row' ][ 'stored_import_id_present' ] )
			 || (string)( $evidence[ 'after' ][ 'master' ][ 'row' ][ 'verification' ][ 'result' ] ?? '' ) !== 'verification_passed'
			 || (string)( $evidence[ 'after' ][ 'master' ][ 'row' ][ 'export' ][ 'result' ] ?? '' ) !== 'export_served'
			 || (string)( $evidence[ 'after' ][ 'client' ][ 'client_import' ][ 'result' ] ?? '' ) !== 'network_import_completed'
			 || (int)( $evidence[ 'after' ][ 'client' ][ 'client_import' ][ 'http_status' ] ?? 0 ) !== 403 ) {
			throw new \RuntimeException( $case.' historical no-ID exchange did not satisfy the current contract.' );
		}
	}

	/**
	 * @param array{master:array<string,mixed>,client:array<string,mixed>} $before
	 * @param array{master:array<string,mixed>,client:array<string,mixed>} $after
	 * @return array<string,mixed>
	 */
	private function buildB2StoredIdEvidence( array $before, array $after ) :array {
		$beforeAttempt = (int)( $before[ 'master' ][ 'row' ][ 'handshake_attempt_at' ] ?? 0 );
		$afterAttempt = (int)( $after[ 'master' ][ 'row' ][ 'handshake_attempt_at' ] ?? 0 );
		$handshakeAttemptUnchanged = $afterAttempt === $beforeAttempt;
		$verificationPassed = (string)( $after[ 'master' ][ 'row' ][ 'verification' ][ 'result' ] ?? '' )
			=== 'verification_passed';
		$beforeObserver = (array)( $before[ 'client' ][ 'callback_observer' ] ?? [] );
		$afterObserver = (array)( $after[ 'client' ][ 'callback_observer' ] ?? [] );
		$beforeCallbackCount = (int)( $beforeObserver[ 'count' ] ?? -1 );
		$afterCallbackCount = (int)( $afterObserver[ 'count' ] ?? -1 );

		return [
			'case' => 'B2-02',
			'before' => $before,
			'after' => $after,
			'stored_import_id_present' => !empty( $before[ 'master' ][ 'row' ][ 'stored_import_id_present' ] ),
			'submitted_import_id_present' => !empty( $before[ 'client' ][ 'local_import_id_present' ] ),
			'id_agreement_established' => $handshakeAttemptUnchanged && $verificationPassed,
			'handshake_attempt_unchanged' => $handshakeAttemptUnchanged,
			'callback_branch_observed' => $afterAttempt > $beforeAttempt,
			'callback_observer' => [
				'target_class' => 'client_handshake_confirm',
				'positive_control_count' => (int)( $beforeObserver[ 'positive_control_count' ] ?? 0 ),
				'active_before' => !empty( $beforeObserver[ 'active' ] ),
				'active_after' => !empty( $afterObserver[ 'active' ] ),
				'before_count' => $beforeCallbackCount,
				'after_count' => $afterCallbackCount,
				'observed_count' => $afterCallbackCount - $beforeCallbackCount,
			],
		];
	}

	/**
	 * @param array{master:array<string,mixed>,client:array<string,mixed>} $before
	 * @param array{master:array<string,mixed>,client:array<string,mixed>} $after
	 * @return array<string,mixed>
	 */
	private function buildB2CallbackObserverEvidence( array $before, array $after ) :array {
		$beforeObserver = (array)( $before[ 'client' ][ 'callback_observer' ] ?? [] );
		$afterObserver = (array)( $after[ 'client' ][ 'callback_observer' ] ?? [] );
		return [
			'target_class' => 'client_handshake_confirm',
			'positive_control_count' => (int)( $beforeObserver[ 'positive_control_count' ] ?? 0 ),
			'active_before' => !empty( $beforeObserver[ 'active' ] ),
			'active_after' => !empty( $afterObserver[ 'active' ] ),
			'observed_count' => (int)( $afterObserver[ 'count' ] ?? -1 )
				- (int)( $beforeObserver[ 'count' ] ?? -1 ),
		];
	}

	/** @param array<string,mixed> $evidence */
	private function assertB2StoredIdExchange( array $evidence ) :void {
		$this->assertB2ActiveAssociatedPrecondition( $evidence );
		$observer = (array)( $evidence[ 'callback_observer' ] ?? [] );
		if ( empty( $evidence[ 'stored_import_id_present' ] )
			 || empty( $evidence[ 'submitted_import_id_present' ] )
			 || empty( $evidence[ 'id_agreement_established' ] )
			 || empty( $evidence[ 'handshake_attempt_unchanged' ] )
			 || !empty( $evidence[ 'callback_branch_observed' ] )
			 || empty( $observer[ 'active_before' ] )
			 || empty( $observer[ 'active_after' ] )
			 || (int)( $observer[ 'positive_control_count' ] ?? 0 ) !== 1
			 || (int)( $observer[ 'before_count' ] ?? -1 ) !== 0
			 || (int)( $observer[ 'observed_count' ] ?? -1 ) !== 0
			 || (string)( $evidence[ 'before' ][ 'master' ][ 'row' ][ 'url' ] ?? '' ) !== self::SLAVE_INTERNAL_URL
			 || (string)( $evidence[ 'before' ][ 'client' ][ 'home_url' ] ?? '' ) !== self::SLAVE_INTERNAL_URL
			 || (string)( $evidence[ 'before' ][ 'client' ][ 'master_url' ] ?? '' ) !== self::MASTER_INTERNAL_URL
			 || (string)( $evidence[ 'after' ][ 'master' ][ 'row' ][ 'verification' ][ 'result' ] ?? '' ) !== 'verification_passed'
			 || (string)( $evidence[ 'after' ][ 'master' ][ 'row' ][ 'export' ][ 'result' ] ?? '' ) !== 'export_served'
			 || (string)( $evidence[ 'after' ][ 'client' ][ 'client_import' ][ 'result' ] ?? '' ) !== 'network_import_completed'
			 || (int)( $evidence[ 'after' ][ 'client' ][ 'client_import' ][ 'http_status' ] ?? 0 ) !== 403 ) {
			throw new \RuntimeException( 'B2-02 matching stored-ID exchange did not satisfy the current contract.' );
		}
	}

	/**
	 * @param array{master:array<string,mixed>,client:array<string,mixed>} $before
	 * @param array<string,mixed> $action
	 * @param array{master:array<string,mixed>,client:array<string,mixed>} $after
	 * @return array<string,mixed>
	 */
	private function buildB2ExpiredCallbackEvidence( array $before, array $action, array $after ) :array {
		$verification = (array)( $after[ 'master' ][ 'row' ][ 'verification' ] ?? [] );

		return [
			'case' => 'B2-07',
			'before' => $before,
			'action' => $action,
			'after' => $after,
			'callback_observer' => $this->buildB2CallbackObserverEvidence( $before, $after ),
			'callback_response' => [
				'class' => (string)( $verification[ 'result' ] ?? '' ),
				'http_status' => (int)( $verification[ 'http_status' ] ?? 0 ),
			],
			'export_completed' => (string)( $after[ 'master' ][ 'row' ][ 'export' ][ 'result' ] ?? '' ) === 'export_served',
			'client_import_completed' => (string)( $after[ 'client' ][ 'client_import' ][ 'result' ] ?? '' )
				=== 'network_import_completed',
		];
	}

	/** @param array<string,mixed> $evidence */
	private function assertB2ExpiredCallbackRejection( array $evidence ) :void {
		$this->assertB2ActiveAssociatedPrecondition( $evidence );
		$boundary = (array)( $evidence[ 'action' ][ 'send_boundary' ] ?? [] );
		$observer = (array)( $evidence[ 'callback_observer' ] ?? [] );
		$callback = (array)( $evidence[ 'callback_response' ] ?? [] );
		if ( !empty( $evidence[ 'before' ][ 'master' ][ 'row' ][ 'stored_import_id_present' ] )
			 || empty( $evidence[ 'action' ][ 'submitted_import_id_present' ] )
			 || !empty( $boundary[ 'handshake_eligible' ] )
			 || (int)( $boundary[ 'handshake_expires_at' ] ?? 0 ) > (int)( $boundary[ 'sent_at' ] ?? 0 )
			 || empty( $evidence[ 'action' ][ 'has_response' ] )
			 || (int)( $evidence[ 'action' ][ 'http_status' ] ?? 0 ) < 100
			 || (string)( $evidence[ 'action' ][ 'response_class' ] ?? '' ) !== 'non_json_response'
			 || empty( $observer[ 'active_before' ] )
			 || empty( $observer[ 'active_after' ] )
			 || (int)( $observer[ 'positive_control_count' ] ?? 0 ) !== 1
			 || (int)( $observer[ 'observed_count' ] ?? 0 ) !== 1
			 || (string)( $callback[ 'class' ] ?? '' ) !== 'callback_invalid_response'
			 || (int)( $callback[ 'http_status' ] ?? 0 ) < 100
			 || !empty( $evidence[ 'export_completed' ] )
			 || !empty( $evidence[ 'client_import_completed' ] ) ) {
			throw new \RuntimeException( 'B2-07 expired callback rejection did not satisfy the current contract.' );
		}
	}

	/** @param array<string,mixed> $evidence */
	private function assertB2RetryAfterCooldown( array $evidence ) :void {
		$this->assertB2HistoricalNoId( $evidence, 'B2-09' );
		$beforeRow = (array)( $evidence[ 'before' ][ 'master' ][ 'row' ] ?? [] );
		$observer = (array)( $evidence[ 'callback_observer' ] ?? [] );
		if ( (string)( $evidence[ 'retry_action' ] ?? '' ) !== 'Sync settings now'
			 || !empty( $beforeRow[ 'callback_cooldown_active' ] )
			 || (int)( $beforeRow[ 'handshake_attempt_at' ] ?? 0 ) <= 0
			 || (int)( $beforeRow[ 'callback_eligible_at' ] ?? 0 ) > (int)( $evidence[ 'before' ][ 'master' ][ 'observed_at' ] ?? 0 )
			 || empty( $observer[ 'active_before' ] )
			 || empty( $observer[ 'active_after' ] )
			 || (int)( $observer[ 'positive_control_count' ] ?? 0 ) !== 1
			 || (int)( $observer[ 'observed_count' ] ?? 0 ) !== 1 ) {
			throw new \RuntimeException( 'B2-09 retry after callback cooldown did not satisfy the current contract.' );
		}
	}

	/** @param array<string,mixed> $evidence */
	private function assertB2ActiveAssociatedPrecondition( array $evidence ) :void {
		$row = $evidence[ 'before' ][ 'master' ][ 'row' ] ?? [];
		if ( !\is_array( $row )
			 || empty( $row[ 'associated' ] )
			 || ( $row[ 'status' ] ?? '' ) !== self::STATUS_ACTIVE
			 || empty( $row[ 'not_deleted' ] )
			 || empty( $row[ 'trusted_target' ] ) ) {
			throw new \RuntimeException( 'B2 case did not start from an active trusted client row.' );
		}
	}

	public function lastStage() :string {
		return $this->lastStage;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function lastDiagnostics() :array {
		return $this->lastDiagnostics;
	}

	public function composeProjectName() :string {
		return self::COMPOSE_PROJECT_NAME;
	}

	public function masterInternalUrl() :string {
		return self::MASTER_INTERNAL_URL;
	}

	public function slaveInternalUrl() :string {
		return self::SLAVE_INTERNAL_URL;
	}

	public function masterDbName() :string {
		return self::MASTER_DB_NAME;
	}

	public function slaveDbName() :string {
		return self::SLAVE_DB_NAME;
	}

	private function removeAndAssertOwnedArtifacts( string $rootDir ) :void {
		$failures = [];
		foreach ( [ self::MASTER, self::SLAVE ] as $site ) {
			foreach ( self::SITE_ARTIFACTS as $artifact ) {
				try {
					$this->runSiteShell(
						$rootDir,
						$site,
						'rm -rf '.\escapeshellarg( $artifact )
						.' && test ! -e '.\escapeshellarg( $artifact )
					);
				}
				catch ( \Throwable $exception ) {
					$failures[] = $site.' '.$artifact.': '.$exception->getMessage();
				}
			}
		}

		$archiveWorkspace = Path::join( $rootDir, self::ARCHIVE_WORKSPACE );
		try {
			( new Filesystem() )->remove( $archiveWorkspace );
			if ( \file_exists( $archiveWorkspace ) || \is_link( $archiveWorkspace ) ) {
				throw new \RuntimeException( 'Archive workspace is still present: '.$archiveWorkspace );
			}
		}
		catch ( \Throwable $exception ) {
			$failures[] = 'archive workspace: '.$exception->getMessage();
		}

		if ( $failures !== [] ) {
			throw new \RuntimeException( 'Failed to remove and prove the owned artifact inventory: '.\implode( ' | ', $failures ) );
		}
	}

	private function dropAndAssertOwnedDatabasesAbsent( string $rootDir ) :void {
		$envOverrides = $this->buildRuntimeEnvOverrides( $rootDir );
		$onOutput = $this->setupOutputHandler( false );
		$this->waitForDatabaseReady( $rootDir, $envOverrides, $onOutput );

		$dropCommand = \array_merge(
			$this->buildComposeCommandForExecution( [ 'exec', '-T', self::DB_SERVICE_NAME ] ),
			$this->buildMysqlSqlCommand( $this->buildDropDatabasesSql() )
		);
		$this->runMysqlCommand( $rootDir, $dropCommand, $envOverrides, $onOutput, 'Failed to drop owned cross-site databases.' );

		$absenceCommand = \array_merge(
			$this->buildComposeCommandForExecution( [ 'exec', '-T', self::DB_SERVICE_NAME ] ),
			$this->buildMysqlSqlCommand( $this->buildDatabaseAbsenceSql() )
		);
		$output = $this->runMysqlCommand(
			$rootDir,
			$absenceCommand,
			$envOverrides,
			$onOutput,
			'Failed to verify owned cross-site database absence.'
		);
		if ( \trim( $output ) !== '' ) {
			throw new \RuntimeException( 'Owned cross-site databases remain after cleanup: '.\trim( $output ) );
		}
	}

	private function assertUpgradePackageMetadata( PublicUpgradePackageZipMetadata $metadata ) :void {
		if ( \version_compare( $metadata->version(), self::PUBLIC_VERSION, '<=' ) ) {
			throw new \RuntimeException(
				'Checkout package version '.$metadata->version().' must be greater than public version '.self::PUBLIC_VERSION.'.'
			);
		}
		if ( $metadata->pluginFile() !== self::PLUGIN_FILE ) {
			throw new \RuntimeException( 'Checkout package did not contain the expected Shield plugin artifact.' );
		}
	}

	private function assertInstalledPluginVersion(
		string $rootDir,
		string $site,
		string $expectedVersion,
		string $context
	) :void {
		$captured = $this->wpCapture( $rootDir, $site, [
			'plugin',
			'get',
			self::PLUGIN_SLUG,
			'--field=version',
		] );
		$actualVersion = \trim( $captured[ 'stdout' ] );
		if ( $actualVersion !== $expectedVersion ) {
			throw new \RuntimeException(
				'Shield version on '.$site.' after '.$context.' was '.$actualVersion.', expected '.$expectedVersion.'.'
			);
		}
	}

	private function installPublicPlugin( string $rootDir, string $site ) :void {
		$this->wpCapture( $rootDir, $site, [
			'plugin',
			'install',
			self::PLUGIN_SLUG,
			'--version='.self::PUBLIC_VERSION,
			'--activate',
			'--force',
		] );
		$this->assertInstalledPluginVersion( $rootDir, $site, self::PUBLIC_VERSION, 'public install' );
	}

	private function installAutomaticCronBlockerFixture( string $rootDir ) :void {
		foreach ( [ self::MASTER, self::SLAVE ] as $site ) {
			$this->runSiteShell(
				$rootDir,
				$site,
				'mkdir -p /var/www/html/wp-content/mu-plugins'
				.' && cp '.self::AUTOMATIC_CRON_BLOCKER_FIXTURE.' '.self::AUTOMATIC_CRON_BLOCKER_TARGET
			);
		}
	}

	private function installB2CallbackObserverFixture( string $rootDir ) :void {
		$this->runSiteShell(
			$rootDir,
			self::SLAVE,
			'mkdir -p /var/www/html/wp-content/mu-plugins'
			.' && cp '.self::B2_CALLBACK_OBSERVER_FIXTURE.' '.self::B2_CALLBACK_OBSERVER_TARGET
		);
	}

	private function installGroupCQueueFixture( string $rootDir ) :void {
		$this->runSiteShell(
			$rootDir,
			self::MASTER,
			'mkdir -p /var/www/html/wp-content/mu-plugins'
			.' && cp '.self::GROUP_C_QUEUE_FIXTURE.' '.self::GROUP_C_QUEUE_TARGET
		);
	}

	private function installExportSuccessFailureFixture( string $rootDir ) :void {
		$this->runSiteShell(
			$rootDir,
			self::MASTER,
			'mkdir -p /var/www/html/wp-content/mu-plugins'
			.' && cp '.self::EXPORT_SUCCESS_FAILURE_FIXTURE.' '.self::EXPORT_SUCCESS_FAILURE_TARGET
		);
	}

	private function installPublicRuntimeFixture( string $rootDir ) :void {
		foreach ( [ self::MASTER, self::SLAVE ] as $site ) {
			$this->runSiteShell(
				$rootDir,
				$site,
				'mkdir -p /var/www/html/wp-content/mu-plugins'
				.' && cp '.self::PUBLIC_RUNTIME_FIXTURE.' '.self::PUBLIC_RUNTIME_TARGET
			);
		}
	}

	private function removePublicRuntimeFixture( string $rootDir ) :void {
		foreach ( [ self::MASTER, self::SLAVE ] as $site ) {
			$this->runSiteShell( $rootDir, $site, 'rm -f '.self::PUBLIC_RUNTIME_TARGET );
		}
	}

	private function configureUpdateProvider(
		string $rootDir,
		PublicUpgradePackageZipMetadata $metadata
	) :void {
		$relativeZip = \str_replace( '\\', '/', Path::makeRelative( $metadata->zipPath(), $rootDir ) );
		if ( $relativeZip === '' || \strpos( $relativeZip, '../' ) === 0 ) {
			throw new \RuntimeException( 'Cross-site update package must be inside the repository workspace.' );
		}
		$sha256 = \hash_file( 'sha256', $metadata->zipPath() );
		if ( !\is_string( $sha256 ) || !\preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ) {
			throw new \RuntimeException( 'Could not calculate the cross-site update package identity.' );
		}
		$packageUrl = self::MASTER_INTERNAL_URL.'/wp-content/uploads/shield-cross-site-upgrade/wp-simple-firewall-current.zip';

		$publishedOutput = $this->runSiteShell(
			$rootDir,
			self::MASTER,
			'mkdir -p '.self::UPDATE_PACKAGE_DIR.' /var/www/html/wp-content/mu-plugins'
			.' && cp '.\escapeshellarg( '/app/'.$relativeZip ).' '.self::UPDATE_PACKAGE_FILE
			.' && cp '.self::UPDATE_PROVIDER_FIXTURE.' /var/www/html/wp-content/mu-plugins/shield-upgrade-test-update-provider.php'
			.' && sha256sum '.self::UPDATE_PACKAGE_FILE
		);
		if ( !\preg_match( '/^([a-f0-9]{64})\s+/mi', $publishedOutput, $matches )
			 || \strtolower( (string)$matches[ 1 ] ) !== $sha256 ) {
			throw new \RuntimeException( 'Published cross-site update package identity did not match the checkout archive.' );
		}
		$this->runSiteShell(
			$rootDir,
			self::SLAVE,
			'mkdir -p /var/www/html/wp-content/mu-plugins'
			.' && cp '.self::UPDATE_PROVIDER_FIXTURE.' /var/www/html/wp-content/mu-plugins/shield-upgrade-test-update-provider.php'
		);

		$config = \base64_encode( \json_encode( [
			'plugin'      => self::PLUGIN_FILE,
			'slug'        => self::PLUGIN_SLUG,
			'id'          => self::PLUGIN_SLUG,
			'new_version' => $metadata->version(),
			'package'     => $packageUrl,
			'package_sha256' => $sha256,
			'url'         => 'https://wordpress.org/plugins/'.self::PLUGIN_SLUG.'/',
		], \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR ) );
		$configuredIdentity = [];
		foreach ( [ self::MASTER, self::SLAVE ] as $site ) {
			$this->wpCapture( $rootDir, $site, [ 'eval-file', self::UPDATE_CONFIG_FIXTURE, $config ] );
			$configuredIdentity[ $site ] = [
				'package_url' => $packageUrl,
				'sha256' => $sha256,
			];
		}
		if ( \count( $configuredIdentity ) !== 2
			 || $configuredIdentity[ self::MASTER ] !== $configuredIdentity[ self::SLAVE ] ) {
			throw new \RuntimeException( 'Cross-site pair was not configured with one shared update artifact identity.' );
		}
		$this->lastDiagnostics[ 'public_upgrade_artifact_identity' ] = [
			'package_url' => $packageUrl,
			'sha256' => $sha256,
			'configured_sites' => $configuredIdentity,
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	private function runPluginUpdate( string $rootDir, string $site ) :array {
		$captured = $this->wpCapture( $rootDir, $site, [
			'plugin',
			'update',
			self::PLUGIN_SLUG,
			'--format=json',
		] );
		$decoded = \json_decode( \trim( $captured[ 'stdout' ] ), true );
		if ( !\is_array( $decoded ) ) {
			throw new \RuntimeException( 'Plugin update on '.$site.' did not return valid JSON.' );
		}
		if ( $this->isList( $decoded ) ) {
			$decoded = $decoded[ 0 ] ?? null;
		}
		if ( !\is_array( $decoded ) ) {
			throw new \RuntimeException( 'Plugin update on '.$site.' did not return a result row.' );
		}
		return $decoded;
	}

	/**
	 * @param array<string,mixed> $result
	 */
	private function assertPluginUpdateResult(
		array $result,
		PublicUpgradePackageZipMetadata $metadata
	) :void {
		if ( (string)( $result[ 'status' ] ?? '' ) !== 'Updated'
			 || (string)( $result[ 'old_version' ] ?? '' ) !== self::PUBLIC_VERSION
			 || (string)( $result[ 'new_version' ] ?? '' ) !== $metadata->version() ) {
			throw new \RuntimeException( 'Native Shield plugin update result did not match the public-to-checkout contract.' );
		}
	}

	/**
	 * @param array<string,mixed> $migration
	 */
	private function assertPublicMigrationState( array $migration ) :void {
		if ( empty( $migration[ 'migration_completed' ] ) ) {
			throw new \RuntimeException( 'Public master legacy-site migration was not recorded as complete.' );
		}
		if ( \array_values( (array)( $migration[ 'root_xfer_excluded' ] ?? [] ) ) !== [ 'enable_tracking' ] ) {
			throw new \RuntimeException( 'Public master root transfer exclusions did not survive the upgrade.' );
		}
		$profileableKeys = \array_values( \array_map( 'strval', (array)( $migration[ 'profileable_keys' ] ?? [] ) ) );
		foreach ( [ 'display_plugin_badge', 'visitor_address_source', 'enable_tracking' ] as $key ) {
			if ( !\in_array( $key, $profileableKeys, true ) ) {
				throw new \RuntimeException( 'Public master profileable option catalog did not contain '.$key.'.' );
			}
		}

		$defaultIDs = \array_values( \array_map( '\intval', (array)( $migration[ 'default_profile_ids' ] ?? [] ) ) );
		if ( \count( $defaultIDs ) !== 1 || $defaultIDs[ 0 ] <= 0 ) {
			throw new \RuntimeException( 'Public master migration did not create exactly one default profile.' );
		}
		$profiles = (array)( $migration[ 'profiles' ] ?? [] );
		$defaultProfile = null;
		foreach ( $profiles as $profile ) {
			if ( \is_array( $profile ) && (int)( $profile[ 'id' ] ?? 0 ) === $defaultIDs[ 0 ] ) {
				$defaultProfile = $profile;
				break;
			}
		}
		if ( \count( $profiles ) !== 1
			 || !\is_array( $defaultProfile )
			 || empty( $defaultProfile[ 'is_default' ] )
			 || (string)( $defaultProfile[ 'slug' ] ?? '' ) !== 'default'
			 || (string)( $defaultProfile[ 'label' ] ?? '' ) === ''
			 || !empty( $defaultProfile[ 'non_profileable_option_keys' ] ) ) {
			throw new \RuntimeException( 'Public master default profile migration invariants were not satisfied.' );
		}
		$options = (array)( $defaultProfile[ 'options' ] ?? [] );
		\ksort( $options );
		$profileableOptions = (array)( $migration[ 'profileable_options' ] ?? [] );
		\ksort( $profileableOptions );
		if ( (string)( $options[ 'display_plugin_badge' ] ?? '' ) !== 'light'
			 || (string)( $options[ 'visitor_address_source' ] ?? '' ) !== 'REMOTE_ADDR'
			 || (string)( $options[ 'enable_tracking' ] ?? '' ) !== 'Y'
			 || $options !== $profileableOptions
			 || \array_values( (array)( $defaultProfile[ 'excluded' ] ?? [] ) ) !== [ 'enable_tracking' ] ) {
			throw new \RuntimeException( 'Public master default profile did not preserve imported values and exclusions.' );
		}

		$registry = (array)( $migration[ 'active_registry' ] ?? [] );
		$row = null;
		foreach ( $registry as $candidate ) {
			if ( \is_array( $candidate ) && (string)( $candidate[ 'url' ] ?? '' ) === self::SLAVE_INTERNAL_URL ) {
				$row = $candidate;
				break;
			}
		}
		if ( \count( $registry ) !== 1
			 || !\is_array( $row )
			 || (string)( $row[ 'import_id' ] ?? '' ) === ''
			 || (string)( $row[ 'source' ] ?? '' ) !== 'legacy_option'
			 || (int)( $row[ 'profile_ref' ] ?? 0 ) !== $defaultIDs[ 0 ]
			 || empty( $row[ 'profile_resolves_to_default' ] ) ) {
			throw new \RuntimeException( 'Public master active slave registry did not migrate to the default profile.' );
		}
		if ( (string)( $migration[ 'master_sync_enabled' ] ?? '' ) !== 'Y'
			 || \array_values( (array)( $migration[ 'master_sync_urls' ] ?? [] ) ) !== [ self::SLAVE_INTERNAL_URL ] ) {
			throw new \RuntimeException( 'Public master sync state did not preserve the connected slave.' );
		}
	}

	private function runPublicCronSync( string $rootDir ) :void {
		$this->wpCapture( $rootDir, self::MASTER, [
			'cron',
			'event',
			'schedule',
			'icwp-wpsf-importexport_notify',
			'now',
		] );
		$notifyHook = $this->waitForScheduledCronHook( $rootDir, self::MASTER, 'importexport_notify' );
		$this->wpCapture( $rootDir, self::MASTER, [ 'cron', 'event', 'run', $notifyHook ] );

		$importHook = $this->waitForScheduledCronHook( $rootDir, self::SLAVE, 'importexport_updatenotified' );
		$this->wpCapture( $rootDir, self::SLAVE, [ 'cron', 'event', 'run', $importHook ] );
		$this->lastDiagnostics[ 'public_cron_sync' ] = [
			'notify_hook' => $notifyHook,
			'import_hook' => $importHook,
		];
	}

	private function waitForScheduledCronHook( string $rootDir, string $site, string $suffix ) :string {
		$startedAt = \time();
		do {
			$captured = $this->wpCapture( $rootDir, $site, [
				'cron',
				'event',
				'list',
				'--fields=hook',
				'--format=json',
			] );
			$events = \json_decode( \trim( $captured[ 'stdout' ] ), true );
			$hooks = [];
			foreach ( \is_array( $events ) ? $events : [] as $event ) {
				$hook = \is_array( $event ) ? (string)( $event[ 'hook' ] ?? '' ) : '';
				if ( $hook !== '' && \substr( $hook, -\strlen( $suffix ) ) === $suffix ) {
					$hooks[] = $hook;
				}
			}
			$hooks = \array_values( \array_unique( $hooks ) );
			if ( \count( $hooks ) === 1 ) {
				return $hooks[ 0 ];
			}
			if ( \count( $hooks ) > 1 ) {
				throw new \RuntimeException( 'Discovered multiple scheduled public cron hooks ending in '.$suffix.'.' );
			}
			\sleep( 1 );
		} while ( \time() - $startedAt < 30 );

		throw new \RuntimeException( 'No scheduled public cron hook ending in '.$suffix.' became available.' );
	}

	private function setShieldOptionViaCli( string $rootDir, string $site, string $key, string $value ) :void {
		$this->wpCapture( $rootDir, $site, [
			'shield',
			'opt-set',
			'--key='.$key,
			'--value='.$value,
		] );
	}

	private function assertPublicCliOption( string $rootDir, string $site, string $key, string $expected ) :void {
		if ( $this->readPublicCliOption( $rootDir, $site, $key ) !== $expected ) {
			throw new \RuntimeException( 'Public Shield option '.$key.' on '.$site.' did not equal '.$expected.'.' );
		}
	}

	/**
	 * @return array<string,string>
	 */
	private function publicCliOptionsSnapshot( string $rootDir, string $site ) :array {
		$snapshot = [];
		foreach ( [ 'display_plugin_badge', 'visitor_address_source', 'enable_tracking' ] as $key ) {
			$snapshot[ $key ] = $this->readPublicCliOption( $rootDir, $site, $key );
		}
		return $snapshot;
	}

	private function readPublicCliOption( string $rootDir, string $site, string $key ) :string {
		$captured = $this->wpCapture( $rootDir, $site, [ 'shield', 'opt-get', '--key='.$key ] );
		if ( !\preg_match( '/(?:^|\R)Current value:\s*(.*?)\s*$/m', \trim( $captured[ 'stdout' ] ), $matches ) ) {
			throw new \RuntimeException( 'Public Shield option '.$key.' on '.$site.' did not return a readable value.' );
		}
		return (string)$matches[ 1 ];
	}

	/**
	 * @return array<string,mixed>
	 */
	private function publicSlaveSnapshot( string $rootDir ) :array {
		$state = $this->runHelper( $rootDir, self::SLAVE, 'state' );
		$cron = $this->runHelper( $rootDir, self::SLAVE, 'cron-state' );
		$snapshot = [
			'state' => $state,
			'cron' => $cron,
			'options' => $this->publicCliOptionsSnapshot( $rootDir, self::SLAVE ),
		];

		if ( (string)( $state[ 'master_url' ] ?? '' ) !== self::MASTER_INTERNAL_URL
			 || (string)( $cron[ 'master_url' ] ?? '' ) !== self::MASTER_INTERNAL_URL
			 || (string)( $cron[ 'import_id' ] ?? '' ) === '' ) {
			throw new \RuntimeException( 'Public slave did not preserve its master URL and import ID through the upgrade.' );
		}
		return $snapshot;
	}

	/**
	 * @param array<string,mixed> $snapshot
	 */
	private function assertPublicSlaveOptions(
		array $snapshot,
		string $expectedBadge,
		string $expectedAddressSource,
		string $expectedTracking,
		string $context
	) :void {
		$options = (array)( $snapshot[ 'options' ] ?? [] );
		if ( (string)( $options[ 'display_plugin_badge' ] ?? '' ) !== $expectedBadge
			 || (string)( $options[ 'visitor_address_source' ] ?? '' ) !== $expectedAddressSource
			 || (string)( $options[ 'enable_tracking' ] ?? '' ) !== $expectedTracking ) {
			throw new \RuntimeException( 'Public slave option causality failed '.$context.'.' );
		}
	}

	private function assertMigrationStateUnchanged( array $before, array $after ) :void {
		$this->sortRecursive( $before );
		$this->sortRecursive( $after );
		if ( $before !== $after ) {
			throw new \RuntimeException( 'Scheduled slave import mutated the read-only master migration state.' );
		}
	}

	private function assertPublicQueueTransition( array $before, array $after ) :void {
		$beforeRow = $this->findRegistryRow( (array)( $before[ 'rows' ] ?? [] ), self::SLAVE_INTERNAL_URL );
		$afterRow = $this->findRegistryRow( (array)( $after[ 'rows' ] ?? [] ), self::SLAVE_INTERNAL_URL );
		if ( !\is_array( $beforeRow ) || !\is_array( $afterRow ) ) {
			throw new \RuntimeException( 'Public master queue transition lost the named slave row.' );
		}
		$beforeMeta = $beforeRow[ 'meta' ] ?? null;
		$afterMeta = $afterRow[ 'meta' ] ?? null;
		if ( !\is_array( $beforeMeta ) || !\is_array( $afterMeta ) ) {
			throw new \RuntimeException( 'Public master queue transition did not preserve registry metadata.' );
		}
		if ( \array_key_exists( 'export_served_at', $beforeMeta )
			&& ( !\is_int( $beforeMeta[ 'export_served_at' ] ) || $beforeMeta[ 'export_served_at' ] !== 0 ) ) {
			throw new \RuntimeException( 'Public master queue transition began with an invalid export-served marker.' );
		}
		if ( !isset( $afterMeta[ 'export_served_at' ] )
			 || !\is_int( $afterMeta[ 'export_served_at' ] )
			 || $afterMeta[ 'export_served_at' ] <= 0 ) {
			throw new \RuntimeException( 'Public master queue transition did not record a successful export-served marker.' );
		}
		unset(
			$beforeMeta[ 'export_served_at' ],
			$afterMeta[ 'export_served_at' ],
			$beforeMeta[ 'sync_observations' ],
			$afterMeta[ 'sync_observations' ]
		);
		$this->sortRecursive( $beforeMeta );
		$this->sortRecursive( $afterMeta );
		$beforeRow[ 'meta' ] = $beforeMeta;
		$afterRow[ 'meta' ] = $afterMeta;

		$allowed = [
			'queue_status',
			'next_ping_at',
			'last_ping_attempt_at',
			'last_ping_success_at',
			'last_ping_http_code',
			'last_ping_error',
			'last_export_request_at',
			'last_export_success_at',
			'last_export_result_code',
			'last_export_error',
			'consecutive_failures',
			'expected_export_by',
			'lock_until',
			'picked_at',
			'updated_at',
		];
		$beforeStable = \array_diff_key( $beforeRow, \array_flip( $allowed ) );
		$afterStable = \array_diff_key( $afterRow, \array_flip( $allowed ) );
		$this->sortRecursive( $beforeStable );
		$this->sortRecursive( $afterStable );
		if ( $beforeStable !== $afterStable ) {
			throw new \RuntimeException( 'Public master queue transition changed fields outside the approved queue lifecycle set.' );
		}
	}

	/**
	 * @param array<mixed> $value
	 */
	private function isList( array $value ) :bool {
		return $value === [] || \array_keys( $value ) === \range( 0, \count( $value ) - 1 );
	}

	/**
	 * @param array<string,mixed> $cronState
	 */
	private function runScheduledCronEvent(
		string $rootDir,
		string $site,
		array $cronState,
		string $hookKey,
		string $scheduledKey
	) :void {
		$hook = (string)( $cronState[ $hookKey ] ?? '' );
		if ( $hook === '' || empty( $cronState[ $scheduledKey ] ) ) {
			throw new \RuntimeException( 'Expected scheduled cross-site cron event was not discoverable: '.$hookKey );
		}
		$this->wpCapture( $rootDir, $site, [ 'cron', 'event', 'run', $hook ] );
	}

	private function processMasterSitesQueue( string $rootDir ) :void {
		$this->runMasterSitesQueueEvent( $rootDir );

		$queueAfter = $this->runHelper( $rootDir, self::MASTER, 'queue-state' );
		$this->lastDiagnostics[ 'master_queue_after_notify_dispatch' ] = $queueAfter;
		$this->assertPostNotifyDispatchQueueState( $queueAfter );
	}

	private function runMasterSitesQueueEvent( string $rootDir ) :void {
		$queue = $this->runHelper( $rootDir, self::MASTER, 'queue-state' );
		$this->lastDiagnostics[ 'master_queue_before' ] = $queue;
		$queueHook = (string)( $queue[ 'queue_hook' ] ?? '' );
		if ( empty( $queue[ 'due_count' ] ) ) {
			throw new \RuntimeException( 'Master DB-backed site queue had no due rows for the slave.' );
		}
		if ( empty( $queue[ 'queue_scheduled' ] ) || $queueHook === '' ) {
			throw new \RuntimeException( 'Master DB-backed site queue had due rows but no scheduled queue hook.' );
		}
		$this->wpCapture( $rootDir, self::MASTER, [ 'cron', 'event', 'run', $queueHook ] );
	}

	private function triggerWebCron( string $rootDir, string $defaultPort ) :void {
		$port = (string)( \getenv( 'SHIELD_CROSS_SITE_MASTER_PORT' ) ?: $defaultPort );
		$url = sprintf( 'http://127.0.0.1:%s/wp-cron.php', $port );
		$process = $this->processRunner->run(
			[
				'curl', '--fail', '--silent', '--show-error', '--max-time', '30',
				'--header', 'Host: wordpress-master.shield-cross-site.example.com',
				'--write-out', '%{http_code}', $url,
			],
			$rootDir,
			static function () :void {}
		);
		if ( ( $process->getExitCode() ?? 1 ) !== 0 ) {
			throw new \RuntimeException( 'The real HTTP wp-cron.php request failed: '.trim( $process->getErrorOutput() ) );
		}
		if ( \trim( $process->getOutput() ) !== '200' ) {
			throw new \RuntimeException( 'The real HTTP wp-cron.php request did not reach the canonical site.' );
		}
	}

	private function runGroupCQueueLifecycleEvidence( string $rootDir ) :void {
		$this->startGroupCQueueScenario( $rootDir, 'healthy' );
		$healthy = $this->waitForGroupCQueueState( $rootDir, 'healthy', 2 );
		if ( (int)( $healthy[ 'cron_entries' ] ?? 0 ) !== 1
			 || (int)( $healthy[ 'dispatch_attempts' ] ?? 0 ) !== 1
			 || !empty( $healthy[ 'dispatch_blocking' ] )
			 || (int)( $healthy[ 'ajax_entries' ] ?? 0 ) !== 1
			 || empty( $healthy[ 'future_event_observed' ] )
			 || (int)( $healthy[ 'queue_next' ] ?? 0 ) <= \time()
			 || (array)( $healthy[ 'attempt_counters' ] ?? [] ) !== [ 1, 1 ]
			 || $this->countGroupCStatus( $healthy, 'waiting_export' ) !== 2
			 || !empty( $healthy[ 'processor_running' ] ) ) {
			throw new \RuntimeException( 'Healthy Group C continuation did not produce one nonblocking successor from real cron and settle both rows.' );
		}
		$this->assertGroupCDispatchUrl( $healthy );

		$interrupted = $this->startGroupCQueueScenario( $rootDir, 'terminated' );
		if ( (int)( $interrupted[ 'cron_entries' ] ?? 0 ) !== 1
			 || (int)( $interrupted[ 'dispatch_attempts' ] ?? 0 ) !== 0
			 || (int)( $interrupted[ 'ajax_entries' ] ?? 0 ) !== 0
			 || (int)( $interrupted[ 'notification_starts' ] ?? 0 ) !== 1
			 || empty( $interrupted[ 'future_event_observed' ] )
			 || empty( $interrupted[ 'processor_running' ] )
			 || $this->countGroupCStatus( $interrupted, 'processing' ) !== 1
			 || (array)( $interrupted[ 'attempt_counters' ] ?? [] ) !== [ 1 ] ) {
			throw new \RuntimeException( 'Terminated Group C worker did not preserve its health event, marker, and processing row.' );
		}
		$this->runHelper( $rootDir, self::MASTER, 'advance-queue-event' );
		$this->triggerWebCron( $rootDir, self::MASTER_HOST_PORT );
		$beforeExpiry = $this->runHelper( $rootDir, self::MASTER, 'group-c-state', [ 'mode' => 'terminated' ] );
		if ( (int)( $beforeExpiry[ 'cron_entries' ] ?? 0 ) !== 2
			 || (int)( $beforeExpiry[ 'notification_starts' ] ?? 0 ) !== 1
			 || (int)( $beforeExpiry[ 'dispatch_attempts' ] ?? 0 ) !== 0
			 || (int)( $beforeExpiry[ 'ajax_entries' ] ?? 0 ) !== 0
			 || $this->countGroupCStatus( $beforeExpiry, 'processing' ) !== 1 ) {
			throw new \RuntimeException( 'Group C replayed an interrupted notification before marker/deadline expiry.' );
		}

		$this->runHelper( $rootDir, self::MASTER, 'group-c-recover' );
		$this->triggerWebCron( $rootDir, self::MASTER_HOST_PORT );
		$recovered = $this->waitForGroupCQueueState( $rootDir, 'terminated', 2 );
		if ( (int)( $recovered[ 'cron_entries' ] ?? 0 ) !== 3
			 || (int)( $recovered[ 'notification_starts' ] ?? 0 ) !== 3
			 || (int)( $recovered[ 'dispatch_attempts' ] ?? 0 ) !== 0
			 || (int)( $recovered[ 'ajax_entries' ] ?? 0 ) !== 0
			 || (array)( $recovered[ 'attempt_counters' ] ?? [] ) !== [ 1, 2, 1 ]
			 || $this->countGroupCStatus( $recovered, 'waiting_export' ) !== 2
			 || !empty( $recovered[ 'processor_running' ] ) ) {
			throw new \RuntimeException( 'Interrupted Group C recovery did not produce exactly one retry and one later-site send.' );
		}
		$this->lastDiagnostics[ 'group_c_queue_lifecycle' ] = [
			'healthy' => $healthy,
			'interrupted_recovery' => $recovered,
		];
	}

	private function assertGroupCDispatchUrl( array $state ) :void {
		$actual = \parse_url( (string)( $state[ 'dispatch_url' ] ?? '' ) );
		$expected = \parse_url( self::MASTER_INTERNAL_URL.'/wp-admin/admin-ajax.php' );
		if ( !\is_array( $actual ) || !\is_array( $expected ) ) {
			throw new \RuntimeException( 'Healthy Group C successor did not use a parseable admin-ajax.php URL.' );
		}

		foreach ( [ 'scheme', 'host', 'port', 'path' ] as $part ) {
			if ( (string)( $actual[ $part ] ?? '' ) !== (string)( $expected[ $part ] ?? '' ) ) {
				throw new \RuntimeException( 'Healthy Group C successor did not target the canonical master admin-ajax.php URL.' );
			}
		}

		\parse_str( (string)( $actual[ 'query' ] ?? '' ), $query );
		$expectedAction = \trim( (string)( $state[ 'expected_ajax_action' ] ?? '' ) );
		if ( $expectedAction === ''
			 || (string)( $query[ 'action' ] ?? '' ) !== $expectedAction
			 || \trim( (string)( $query[ 'nonce' ] ?? '' ) ) === '' ) {
			throw new \RuntimeException( 'Healthy Group C successor did not carry the exact processor action and a nonce.' );
		}
	}

	private function startGroupCQueueScenario( string $rootDir, string $mode ) :array {
		$setup = $this->runHelper( $rootDir, self::MASTER, 'group-c-setup', [ 'mode' => $mode ] );
		if ( \count( (array)( $setup[ 'rows' ] ?? [] ) ) !== 2 || (int)( $setup[ 'queue_next' ] ?? 0 ) <= 0 ) {
			throw new \RuntimeException( 'Group C fixture did not create two due rows and a production queue event for '.$mode.'.' );
		}
		$advanced = $this->runHelper( $rootDir, self::MASTER, 'advance-queue-event' );
		if ( (int)( $advanced[ 'original_timestamp' ] ?? 0 ) !== (int)$setup[ 'queue_next' ] ) {
			throw new \RuntimeException( 'Group C fixture replaced the production queue event before '.$mode.'.' );
		}
		if ( empty( $advanced[ 'cron_lock_cleared' ] ) ) {
			throw new \RuntimeException( 'Group C could not clear the test-owned cron lock before '.$mode.'.' );
		}
		$this->triggerWebCron( $rootDir, self::MASTER_HOST_PORT );
		return $this->runHelper( $rootDir, self::MASTER, 'group-c-state', [ 'mode' => $mode ] );
	}

	private function waitForGroupCQueueState( string $rootDir, string $mode, int $waitingCount ) :array {
		$startedAt = \microtime( true );
		do {
			$state = $this->runHelper( $rootDir, self::MASTER, 'group-c-state', [ 'mode' => $mode ] );
			$this->lastDiagnostics[ 'group_c_'.$mode.'_poll' ] = $state;
			if ( $this->countGroupCStatus( $state, 'waiting_export' ) === $waitingCount
				 && empty( $state[ 'processor_running' ] ) ) {
				return $state;
			}
			\usleep( 200000 );
		} while ( \microtime( true ) - $startedAt < 20.0 );
		throw new \RuntimeException( 'Timed out waiting for Group C '.$mode.' queue state: '.\json_encode( $state ) );
	}

	private function countGroupCStatus( array $state, string $status ) :int {
		return \count( \array_filter(
			(array)( $state[ 'rows' ] ?? [] ),
			static fn( array $row ) :bool => (string)( $row[ 'queue_status' ] ?? '' ) === $status
		) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function waitForSlaveImportCompletion( string $rootDir ) :array {
		$startedAt = \time();
		do {
			$lastQueueState = $this->runHelper( $rootDir, self::MASTER, 'queue-state' );
			$this->lastDiagnostics[ 'master_queue_after_import' ] = $lastQueueState;
			if ( $this->isPostExportQueueState( $lastQueueState ) ) {
				return $lastQueueState;
			}

			$slaveCron = $this->runHelper( $rootDir, self::SLAVE, 'cron-state' );
			$this->lastDiagnostics[ 'slave_cron' ] = $slaveCron;
			$importHook = (string)( $slaveCron[ 'import_hook' ] ?? '' );
			if ( !empty( $slaveCron[ 'import_scheduled' ] ) && $importHook !== '' ) {
				$captured = $this->wpCapture( $rootDir, self::SLAVE, [ 'cron', 'event', 'run', $importHook ], false );
				if ( $captured[ 'exit_code' ] !== 0 && !$this->isInvalidCronEventFailure( $captured ) ) {
					throw $this->wpCliFailureException( self::SLAVE, $captured );
				}
				continue;
			}

			if ( $this->isWaitingForSlaveExport( $lastQueueState ) ) {
				throw new \RuntimeException(
					'Slave import event was not scheduled after the master export became ready.'
				);
			}

			\sleep( 1 );
		} while ( \time() - $startedAt < 30 );

		throw new \RuntimeException( 'Slave import did not complete after master notification.' );
	}

	private function assertRegistryContainsSlave( array $state, string $context ) :void {
		$row = $this->findRegistryRow( (array)( $state[ 'registry' ] ?? [] ), self::SLAVE_INTERNAL_URL );
		if ( !\is_array( $row ) || ( $row[ 'status' ] ?? '' ) !== self::STATUS_ACTIVE ) {
			throw new \RuntimeException( 'Master registry does not contain the active slave URL '.$context.'.' );
		}
	}

	private function assertPostNotifyDispatchQueueState( array $queueState ) :void {
		$postExportFailure = $this->postExportQueueStateFailure( $queueState );
		if ( $postExportFailure === null ) {
			return;
		}

		$row = $this->findRegistryRow( (array)( $queueState[ 'rows' ] ?? [] ), self::SLAVE_INTERNAL_URL );
		if ( !\is_array( $row ) ) {
			throw new \RuntimeException( 'Master DB-backed site queue lost the slave registry row after notify dispatch.' );
		}
		if ( ( $row[ 'queue_status' ] ?? '' ) === self::QUEUE_IDLE ) {
			throw new \RuntimeException( $postExportFailure );
		}
		if ( ( $row[ 'queue_status' ] ?? '' ) !== self::QUEUE_WAITING_EXPORT ) {
			throw new \RuntimeException( 'Master DB-backed site queue did not wait for slave export after notify dispatch.' );
		}
		if ( (int)( $row[ 'last_ping_success_at' ] ?? 0 ) <= 0 ) {
			throw new \RuntimeException( 'Master DB-backed site queue did not record notify dispatch.' );
		}
		if ( (int)( $row[ 'last_export_success_at' ] ?? 0 ) > (int)( $row[ 'last_ping_success_at' ] ?? 0 ) ) {
			throw new \RuntimeException( 'Master DB-backed site queue counted notify dispatch as export sync success.' );
		}
	}

	private function assertPostExportQueueState( array $queueState ) :void {
		$failure = $this->postExportQueueStateFailure( $queueState );
		if ( $failure !== null ) {
			throw new \RuntimeException( $failure );
		}
	}

	private function isPostExportQueueState( array $queueState ) :bool {
		return $this->postExportQueueStateFailure( $queueState ) === null;
	}

	private function isWaitingForSlaveExport( array $queueState ) :bool {
		$row = $this->findRegistryRow( (array)( $queueState[ 'rows' ] ?? [] ), self::SLAVE_INTERNAL_URL );
		return \is_array( $row ) && ( $row[ 'queue_status' ] ?? '' ) === self::QUEUE_WAITING_EXPORT;
	}

	private function postExportQueueStateFailure( array $queueState ) :?string {
		$row = $this->findRegistryRow( (array)( $queueState[ 'rows' ] ?? [] ), self::SLAVE_INTERNAL_URL );
		if ( !\is_array( $row ) ) {
			return 'Master DB-backed site queue lost the slave registry row after slave import.';
		}
		if ( ( $row[ 'queue_status' ] ?? '' ) !== self::QUEUE_IDLE ) {
			return 'Master DB-backed site queue did not return the slave row to idle after export.';
		}
		if ( (int)( $row[ 'last_export_request_at' ] ?? 0 ) <= 0
			 || (int)( $row[ 'last_export_success_at' ] ?? 0 ) <= 0 ) {
			return 'Master DB-backed site queue did not record export request and success.';
		}
		if ( (int)( $row[ 'last_ping_success_at' ] ?? 0 ) <= 0 ) {
			return 'Master DB-backed site queue did not record notify dispatch before export.';
		}
		$pingHttpCode = (int)( $row[ 'last_ping_http_code' ] ?? 0 );
		if ( $pingHttpCode < 200 || $pingHttpCode >= 300 || (string)( $row[ 'last_ping_error' ] ?? '' ) !== '' ) {
			return 'Master DB-backed site queue did not retain a successful notify response.';
		}
		if ( (int)( $row[ 'last_export_success_at' ] ?? 0 ) <= (int)( $row[ 'last_ping_success_at' ] ?? 0 ) ) {
			return 'Master DB-backed site queue did not record a new export success after notify dispatch.';
		}
		if ( ( $row[ 'last_export_result_code' ] ?? '' ) !== self::EXPORT_RESULT_SUCCESS ) {
			return 'Master DB-backed site queue did not record export success result code.';
		}
		if ( (string)( $row[ 'last_export_error' ] ?? '' ) !== ''
			 || (int)( $row[ 'consecutive_failures' ] ?? -1 ) !== 0 ) {
			return 'Master DB-backed site queue retained failure evidence after export success.';
		}
		if ( (int)( $row[ 'next_ping_at' ] ?? 0 ) <= 0
			 || (int)( $row[ 'expected_export_by' ] ?? -1 ) !== 0
			 || (int)( $row[ 'lock_until' ] ?? -1 ) !== 0
			 || (int)( $row[ 'picked_at' ] ?? -1 ) !== 0
			 || (int)( $row[ 'updated_at' ] ?? 0 ) <= 0 ) {
			return 'Master DB-backed site queue did not settle its lifecycle fields after export success.';
		}
		return null;
	}

	/**
	 * @param array{stdout:string,stderr:string,exit_code:int} $captured
	 */
	private function isInvalidCronEventFailure( array $captured ) :bool {
		return \str_contains( $captured[ 'stderr' ].$captured[ 'stdout' ], self::WP_CLI_INVALID_CRON_EVENT );
	}

	private function findRegistryRow( array $rows, string $url ) :?array {
		foreach ( $rows as $row ) {
			if ( \is_array( $row ) && ( $row[ 'url' ] ?? '' ) === $url ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * @param string[] $additionalExclusions
	 */
	private function assertExportsMatch( string $rootDir, array $additionalExclusions = [] ) :void {
		$masterExport = $this->runHelper( $rootDir, self::MASTER, 'export-options' );
		$slaveExport = $this->runHelper( $rootDir, self::SLAVE, 'export-options' );
		$exceptions = $this->exportComparisonExclusions( $masterExport, $slaveExport, $additionalExclusions );

		$masterOptions = $this->withoutKeys( (array)( $masterExport[ 'options' ] ?? [] ), $exceptions );
		$slaveOptions = $this->withoutKeys( (array)( $slaveExport[ 'options' ] ?? [] ), $exceptions );
		$this->sortRecursive( $masterOptions );
		$this->sortRecursive( $slaveOptions );

		if ( $masterOptions === $slaveOptions ) {
			return;
		}

		$diff = $this->buildOptionsDiff( $masterOptions, $slaveOptions );
		$this->lastDiagnostics[ 'option_diff' ] = $diff;
		throw new \RuntimeException(
			\sprintf(
				'Cross-site option export mismatch. Differing keys: %d. First keys: %s',
				\count( $diff ),
				\implode( ', ', \array_slice( \array_keys( $diff ), 0, 10 ) )
			)
		);
	}

	/**
	 * @param array<string,mixed> $masterExport
	 * @param array<string,mixed> $slaveExport
	 * @return string[]
	 */
	private function exportComparisonExclusions( array $masterExport, array $slaveExport, array $additionalExclusions = [] ) :array {
		return \array_values( \array_unique( \array_merge(
			(array)( $masterExport[ 'local_state_exceptions' ] ?? [] ),
			(array)( $slaveExport[ 'local_state_exceptions' ] ?? [] ),
			(array)( $masterExport[ 'runtime_invariant_keys' ] ?? [] ),
			(array)( $slaveExport[ 'runtime_invariant_keys' ] ?? [] ),
			$additionalExclusions
		) ) );
	}

	/**
	 * @param array<string,mixed> $options
	 * @param string[]           $keys
	 * @return array<string,mixed>
	 */
	private function withoutKeys( array $options, array $keys ) :array {
		foreach ( $keys as $key ) {
			unset( $options[ (string)$key ] );
		}
		return $options;
	}

	/**
	 * @param array<string,mixed> $left
	 * @param array<string,mixed> $right
	 * @return array<string,array{master:mixed,slave:mixed}>
	 */
	private function buildOptionsDiff( array $left, array $right ) :array {
		$diff = [];
		foreach ( \array_unique( \array_merge( \array_keys( $left ), \array_keys( $right ) ) ) as $key ) {
			$leftExists = \array_key_exists( $key, $left );
			$rightExists = \array_key_exists( $key, $right );
			$leftValue = $leftExists ? $left[ $key ] : [ '__missing__' => true ];
			$rightValue = $rightExists ? $right[ $key ] : [ '__missing__' => true ];
			if ( !$leftExists || !$rightExists || \serialize( $leftValue ) !== \serialize( $rightValue ) ) {
				$diff[ $key ] = [
					'master' => $leftValue,
					'slave'  => $rightValue,
				];
			}
		}
		return $diff;
	}

	/**
	 * @param mixed $value
	 */
	private function sortRecursive( &$value ) :void {
		if ( !\is_array( $value ) ) {
			return;
		}
		foreach ( $value as &$item ) {
			$this->sortRecursive( $item );
		}
		unset( $item );
		\ksort( $value );
	}

	/**
	 * @return array<string,int|string[]>
	 */
	private function summariseCorpusDiagnostics( array $corpus ) :array {
		return [
			'applied_count' => \count( (array)( $corpus[ 'applied_keys' ] ?? [] ) ),
			'local_state_exceptions' => \array_values( (array)( $corpus[ 'local_state_exceptions' ] ?? [] ) ),
			'runtime_invariant_keys' => \array_values( (array)( $corpus[ 'runtime_invariant_keys' ] ?? [] ) ),
			'normalised_count' => \count( (array)( $corpus[ 'normalised_keys' ] ?? [] ) ),
		];
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	private function runHelper( string $rootDir, string $site, string $action, array $payload = [] ) :array {
		$encodedPayload = \base64_encode( \json_encode( $payload, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR ) );
		$captured = $this->wpCapture( $rootDir, $site, [
			'eval-file',
			self::HELPER_FILE,
			$action,
			$encodedPayload,
		], false );

		try {
			$decoded = $this->decodeHelperOutput( $captured[ 'stdout' ] );
		}
		catch ( \RuntimeException $exception ) {
			if ( $captured[ 'exit_code' ] !== 0 ) {
				throw $this->wpCliFailureException( $site, $captured );
			}
			throw $exception;
		}
		if ( empty( $decoded[ 'ok' ] ) ) {
			throw new \RuntimeException( (string)( $decoded[ 'error' ][ 'message' ] ?? 'Cross-site helper failed.' ) );
		}
		if ( $captured[ 'exit_code' ] !== 0 ) {
			throw $this->wpCliFailureException( $site, $captured );
		}

		$data = $decoded[ 'data' ] ?? [];
		if ( !\is_array( $data ) ) {
			throw new \RuntimeException( 'Cross-site helper returned a non-array data payload.' );
		}
		return $data;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function decodeHelperOutput( string $stdout ) :array {
		$lines = \array_reverse( \preg_split( '/\R/', \trim( $stdout ) ) ?: [] );
		foreach ( $lines as $line ) {
			$line = \trim( $line );
			if ( $line === '' || $line[ 0 ] !== '{' ) {
				continue;
			}
			$decoded = \json_decode( $line, true );
			if ( \is_array( $decoded ) ) {
				return $decoded;
			}
		}
		throw new \RuntimeException(
			'Cross-site helper did not return a JSON object. Output: '.$this->trimDiagnosticBuffer( $stdout )
		);
	}

	/**
	 * @param string[] $wpCliArgs
	 * @return array{stdout:string,stderr:string,exit_code:int}
	 */
	private function wpCapture( string $rootDir, string $site, array $wpCliArgs, bool $throwOnFailure = true ) :array {
		$captured = $this->wpCaptureRaw( $rootDir, $site, $wpCliArgs );
		if ( $throwOnFailure && $captured[ 'exit_code' ] !== 0 ) {
			throw $this->wpCliFailureException( $site, $captured );
		}

		return $captured;
	}

	/**
	 * @param string[] $wpCliArgs
	 * @return array{stdout:string,stderr:string,exit_code:int}
	 */
	private function wpCaptureRaw( string $rootDir, string $site, array $wpCliArgs ) :array {
		$stdout = '';
		$stderr = '';
		$collector = static function ( string $type, string $buffer ) use ( &$stdout, &$stderr ) :void {
			if ( $type === Process::ERR ) {
				$stderr .= $buffer;
			}
			else {
				$stdout .= $buffer;
			}
		};

		$process = $this->processRunner->run(
			$this->buildWpCliCommand( $site, $wpCliArgs ),
			$rootDir,
			$collector,
			$this->buildRuntimeEnvOverrides( $rootDir )
		);
		$exitCode = $process->getExitCode() ?? 1;

		return [
			'stdout' => $stdout,
			'stderr' => $stderr,
			'exit_code' => $exitCode,
		];
	}

	/**
	 * @param array{stdout:string,stderr:string,exit_code:int} $captured
	 */
	private function wpCliFailureException( string $site, array $captured ) :\RuntimeException {
		$stderr = $this->removeDockerStatusNoise( $captured[ 'stderr' ] );
		$stdout = $this->removeDockerStatusNoise( $captured[ 'stdout' ] );
		$details = \trim( $stderr ) !== '' ? \trim( $stderr ) : \trim( $stdout );
		return new \RuntimeException(
			\sprintf(
				'WP-CLI command failed on %s with exit code %d. %s',
				$site,
				$captured[ 'exit_code' ],
				$this->trimDiagnosticBuffer( $details )
			)
		);
	}

	private function removeDockerStatusNoise( string $buffer ) :string {
		$lines = \preg_split( '/\R/', $buffer ) ?: [];
		$kept = \array_filter(
			$lines,
			static function ( string $line ) :bool {
				return \preg_match(
					'/^\s*Container\s+shield-cross-site-[^\r\n]+\s+(?:Running|Waiting|Healthy|Creating|Created|Starting|Started|Stopping|Stopped|Removing|Removed)\s*$/',
					$line
				) !== 1;
			}
		);
		return \trim( \implode( \PHP_EOL, $kept ) );
	}

	private function trimDiagnosticBuffer( string $buffer ) :string {
		$buffer = \trim( $buffer );
		if ( \strlen( $buffer ) <= 1200 ) {
			return $buffer;
		}
		return \substr( $buffer, 0, 1200 ).'...';
	}

	private function createDatabases( string $rootDir, array $envOverrides, ?callable $onOutput ) :void {
		$this->waitForDatabaseReady( $rootDir, $envOverrides, $onOutput );
		$command = \array_merge(
			$this->buildComposeCommandForExecution( [ 'exec', '-T', self::DB_SERVICE_NAME ] ),
			$this->buildMysqlSqlCommand( $this->buildResetDatabasesSql() )
		);
		$this->runMysqlCommand( $rootDir, $command, $envOverrides, $onOutput, 'Failed to create cross-site databases.' );
	}

	private function runMysqlCommand(
		string $rootDir,
		array $command,
		array $envOverrides,
		?callable $onOutput,
		string $failureSummary
	) :string {
		$process = $this->processRunner->run(
			$command,
			$rootDir,
			$onOutput,
			$envOverrides
		);
		$exitCode = $process->getExitCode() ?? 1;
		if ( $exitCode !== 0 ) {
			throw $this->commandFailureException(
				$failureSummary,
				$command,
				$exitCode,
				$process->getOutput(),
				$process->getErrorOutput()
			);
		}
		return $process->getOutput();
	}

	private function buildResetDatabasesSql() :string {
		return \sprintf(
			'DROP DATABASE IF EXISTS `%1$s`; CREATE DATABASE `%1$s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; '.
			'DROP DATABASE IF EXISTS `%2$s`; CREATE DATABASE `%2$s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
			self::MASTER_DB_NAME,
			self::SLAVE_DB_NAME
		);
	}

	private function buildDropDatabasesSql() :string {
		return \sprintf(
			'DROP DATABASE IF EXISTS `%1$s`; DROP DATABASE IF EXISTS `%2$s`;',
			self::MASTER_DB_NAME,
			self::SLAVE_DB_NAME
		);
	}

	private function buildDatabaseAbsenceSql() :string {
		return \sprintf(
			"SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN ('%1\$s', '%2\$s');",
			self::MASTER_DB_NAME,
			self::SLAVE_DB_NAME
		);
	}

	private function waitForDatabaseReady( string $rootDir, array $envOverrides, ?callable $onOutput ) :void {
		$pingCommand = $this->buildMysqlPingCommand();
		$selectOneCommand = $this->buildMysqlSelectOneCommand();
		$lastCommand = $pingCommand;
		$lastProcess = null;
		$lastPhase = 'ping';
		$startedAt = \time();
		do {
			$pingProcess = $this->processRunner->run(
				$pingCommand,
				$rootDir,
				$onOutput,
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
				$onOutput,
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
			throw new \RuntimeException( 'Cross-site MySQL readiness check did not run.' );
		}

		throw $this->commandFailureException(
			$lastPhase === 'sql'
				? 'Cross-site MySQL accepted ping but did not pass SELECT 1 within 60 seconds.'
				: 'Cross-site MySQL did not become ready within 60 seconds.',
			$lastCommand,
			$lastProcess->getExitCode() ?? 1,
			$lastProcess->getOutput(),
			$lastProcess->getErrorOutput()
		);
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
	private function buildMysqlPingCommand() :array {
		return \array_merge(
			$this->buildComposeCommandForExecution( [ 'exec', '-T', self::DB_SERVICE_NAME ] ),
			[ 'mysqladmin', 'ping', '--protocol=tcp', '-h', '127.0.0.1', '-uroot', '-p'.self::DB_ROOT_PASSWORD, '--silent' ]
		);
	}

	/**
	 * @return string[]
	 */
	private function buildMysqlSelectOneCommand() :array {
		return \array_merge(
			$this->buildComposeCommandForExecution( [ 'exec', '-T', self::DB_SERVICE_NAME ] ),
			$this->buildMysqlSqlCommand( 'SELECT 1' )
		);
	}

	/**
	 * @return string[]
	 */
	private function buildMysqlSqlCommand( string $sql ) :array {
		return [ 'mysql', '--protocol=tcp', '-h', '127.0.0.1', '-uroot', '-p'.self::DB_ROOT_PASSWORD, '-e', $sql ];
	}

	private function waitForInternalHttpReady( string $rootDir, string $requestingSite, string $url ) :void {
		$script = \sprintf(
			<<<'PHP'
$response = wp_remote_get(%s, [
	'timeout' => 5,
	'redirection' => 0,
]);
if ( is_wp_error($response) ) {
	fwrite(STDERR, $response->get_error_message());
	exit(1);
}
$code = (int)wp_remote_retrieve_response_code($response);
if ( $code < 200 || $code >= 500 ) {
	fwrite(STDERR, 'HTTP '.$code);
	exit(2);
}
PHP,
			\var_export( $url, true )
		);
		$startedAt = \time();
		do {
			$captured = $this->wpCapture( $rootDir, $requestingSite, [ '--skip-plugins', 'eval', $script ], false );
			if ( $captured[ 'exit_code' ] === 0 ) {
				return;
			}
			\sleep( 1 );
		} while ( \time() - $startedAt < 30 );

		throw new \RuntimeException(
			'Cross-site internal HTTP readiness check failed for '.$url.'. '
			.$this->wpCliFailureException( $requestingSite, $captured )->getMessage()
		);
	}

	private function refreshRuntime(
		string $rootDir,
		string $serviceName,
		array $envOverrides,
		?callable $onOutput
	) :void {
		$containerId = $this->runtimeRefresher->resolveServiceContainerId(
			$rootDir,
			$this->buildComposeFiles(),
			$serviceName,
			$envOverrides
		);
		if ( $containerId === '' ) {
			throw new \RuntimeException( 'Could not resolve cross-site WordPress container: '.$serviceName );
		}
		$this->runtimeRefresher->refresh( $rootDir, $containerId, $onOutput );
	}

	private function refreshCheckoutRuntimeWithEnvironment(
		string $rootDir,
		array $envOverrides,
		?callable $onOutput
	) :void {
		$this->stage( 'refresh master runtime' );
		$this->refreshRuntime( $rootDir, self::MASTER_WORDPRESS_SERVICE, $envOverrides, $onOutput );
		$this->stage( 'refresh slave runtime' );
		$this->refreshRuntime( $rootDir, self::SLAVE_WORDPRESS_SERVICE, $envOverrides, $onOutput );
		$this->provisionSites( $rootDir, $envOverrides, $onOutput, false );
	}

	private function provisionSites(
		string $rootDir,
		array $envOverrides,
		?callable $onOutput,
		bool $coreOnly
	) :void {
		$this->stage( $coreOnly ? 'provision master site core only' : 'provision master site' );
		$this->runProvision( $rootDir, self::MASTER, $envOverrides, $onOutput, $coreOnly );
		$this->stage( $coreOnly ? 'provision slave site core only' : 'provision slave site' );
		$this->runProvision( $rootDir, self::SLAVE, $envOverrides, $onOutput, $coreOnly );
		$this->stage( 'wait for master internal HTTP' );
		$this->waitForInternalHttpReady( $rootDir, self::SLAVE, self::MASTER_INTERNAL_URL.'/wp-login.php' );
		$this->stage( 'wait for slave internal HTTP' );
		$this->waitForInternalHttpReady( $rootDir, self::MASTER, self::SLAVE_INTERNAL_URL.'/wp-login.php' );
	}

	private function runProvision(
		string $rootDir,
		string $site,
		array $envOverrides,
		?callable $onOutput,
		bool $coreOnly
	) :void {
		$command = $this->buildProvisionCommand( $site, $coreOnly );
		$process = $this->processRunner->run(
			$command,
			$rootDir,
			$onOutput,
			$envOverrides
		);
		$exitCode = $process->getExitCode() ?? 1;
		if ( $exitCode !== 0 ) {
			throw $this->commandFailureException(
				'Failed to provision cross-site '.$site.' site.',
				$command,
				$exitCode,
				$process->getOutput(),
				$process->getErrorOutput()
			);
		}
	}

	private function runSiteShell( string $rootDir, string $site, string $script ) :string {
		$definition = $this->siteDefinition( $site );
		$command = $this->buildComposeCommandForExecution( [
			'run',
			'--rm',
			'-T',
			'--user',
			'root',
			$definition[ 'wp_cli_service' ],
			'sh',
			'-c',
			$script,
		] );
		$process = $this->processRunner->run(
			$command,
			$rootDir,
			null,
			$this->buildRuntimeEnvOverrides( $rootDir )
		);
		$exitCode = $process->getExitCode() ?? 1;
		if ( $exitCode !== 0 ) {
			throw $this->commandFailureException(
				'Failed to prepare cross-site update files on '.$site.'.',
				$command,
				$exitCode,
				$process->getOutput(),
				$process->getErrorOutput()
			);
		}
		return $process->getOutput();
	}

	private function runPreflightChecks( string $rootDir, ?callable $onOutput ) :void {
		$this->environmentResolver->assertDockerReady( $rootDir );

		$checks = [
			Path::join( $rootDir, 'vendor', 'autoload.php' )
				=> "Composer dependencies are missing. Run 'composer install'.",
			Path::join( $rootDir, 'assets', 'dist' )
				=> "Compiled assets are missing. Run 'npm install --no-audit --no-fund' and 'npm run build'.",
			Path::join( $rootDir, 'icwp-wpsf.php' )
				=> 'Plugin root file icwp-wpsf.php is missing.',
			Path::join( $rootDir, 'tests', 'docker', 'provision-local-site.sh' )
				=> 'Local site provisioning script is missing.',
		];

		foreach ( $checks as $path => $message ) {
			if ( !\file_exists( $path ) ) {
				throw new \RuntimeException( $message );
			}
		}

		$setup = $this->setupCacheCoordinator->evaluateAnalyzeSetup( $rootDir );
		if ( $setup[ 'needs_build_config' ] ) {
			$process = $this->processRunner->run( [ \PHP_BINARY, './bin/build-config.php' ], $rootDir, $onOutput );
			if ( ( $process->getExitCode() ?? 1 ) !== 0 ) {
				throw new \RuntimeException( 'Failed to regenerate plugin.json for cross-site tooling.' );
			}
			$this->setupCacheCoordinator->persistBuildConfigState( $rootDir, $setup[ 'fingerprint' ] );
		}
	}

	/**
	 * @return array<string,string|false>
	 */
	private function buildRuntimeEnvOverrides( string $rootDir ) :array {
		$envOverrides = $this->environmentResolver->buildDockerProcessEnvOverrides(
			self::COMPOSE_PROJECT_NAME,
			true
		);
		$envOverrides[ 'PHP_VERSION' ] = $this->environmentResolver->resolvePhpVersion( $rootDir );
		$envOverrides[ 'SHIELD_CROSS_SITE_MASTER_PORT' ] = (string)( \getenv( 'SHIELD_CROSS_SITE_MASTER_PORT' ) ?: self::MASTER_HOST_PORT );
		$envOverrides[ 'SHIELD_CROSS_SITE_SLAVE_PORT' ] = (string)( \getenv( 'SHIELD_CROSS_SITE_SLAVE_PORT' ) ?: self::SLAVE_HOST_PORT );
		return \array_merge(
			$envOverrides,
			DockerCleanupPolicy::crossSite()->labelEnvironment(
				self::REUSABLE_DOCKER_RUN_ID,
				DockerHarnessLabels::LIFECYCLE_REUSABLE,
				'cross-site',
				self::REUSABLE_DOCKER_EXPIRES_AT,
				self::REUSABLE_DOCKER_RUN_ID,
				DockerHarnessLabels::LIFECYCLE_REUSABLE,
				self::REUSABLE_DOCKER_EXPIRES_AT
			)
		);
	}

	/**
	 * @return string[]
	 */
	private function buildComposeFiles() :array {
		return [
			self::COMPOSE_FILE,
		];
	}

	/**
	 * @return string[]
	 */
	private function buildProvisionCommand( string $site, bool $coreOnly = false ) :array {
		$definition = $this->siteDefinition( $site );
		$command = $this->buildComposeCommandForExecution( [
			'run',
			'--rm',
			'-T',
		] );
		foreach ( [
			'SHIELD_LOCAL_SITE_URL' => $definition[ 'url' ],
			'SHIELD_LOCAL_SITE_TITLE' => $definition[ 'title' ],
			'SHIELD_LOCAL_SITE_PROFILE' => 'cross-site-'.$site,
			'SHIELD_LOCAL_SITE_ADMIN_USER' => 'admin',
			'SHIELD_LOCAL_SITE_ADMIN_PASSWORD' => 'password',
			'SHIELD_LOCAL_SITE_ADMIN_EMAIL' => 'devnull@example.com',
			'SHIELD_LOCAL_SITE_PROVISION_MODE' => $coreOnly ? 'core-only' : 'current-runtime',
		] as $name => $value ) {
			$command[] = '-e';
			$command[] = $name.'='.$value;
		}
		return \array_merge( $command, [
			$definition[ 'wp_cli_service' ],
			'sh',
			'/app/tests/docker/provision-local-site.sh',
		] );
	}

	/**
	 * @param string[] $wpCliArgs
	 * @return string[]
	 */
	private function buildWpCliCommand( string $site, array $wpCliArgs ) :array {
		$definition = $this->siteDefinition( $site );
		$command = \array_merge(
			$this->buildComposeCommandForExecution( [
				'run',
				'--rm',
				'-T',
				'--user',
				'root',
				$definition[ 'wp_cli_service' ],
				'wp',
			] ),
			$wpCliArgs,
			// WP-CLI 3 runs plugin and theme commands as admin requests. Public 22.1.3 redirects the first admin request
			// after activation and exits, so the command would end with no output.
			[ '--context=cli' ]
		);
		if ( !\in_array( '--allow-root', $wpCliArgs, true ) ) {
			$command[] = '--allow-root';
		}
		return $command;
	}

	/**
	 * @param string[] $subCommand
	 * @return string[]
	 */
	private function buildComposeCommandForExecution( array $subCommand ) :array {
		return \array_merge(
			[
				'docker',
				'compose',
				'-p',
				self::COMPOSE_PROJECT_NAME,
				'-f',
				self::COMPOSE_FILE,
			],
			$subCommand
		);
	}

	/**
	 * @param string[] $subCommand
	 */
	private function composeFailureException( string $summary, array $subCommand, int $exitCode ) :\RuntimeException {
		return $this->commandFailureException(
			$summary,
			$this->buildComposeCommandForExecution( $subCommand ),
			$exitCode
		);
	}

	/**
	 * @param string[] $command
	 */
	private function commandFailureException(
		string $summary,
		array $command,
		int $exitCode,
		string $stdout = '',
		string $stderr = ''
	) :\RuntimeException {
		$message = $summary
			."\nCompose project: ".self::COMPOSE_PROJECT_NAME
			."\nExit code: ".$exitCode
			."\nCommand: ".$this->formatCommand( $command );
		if ( \trim( $stderr ) !== '' ) {
			$message .= "\nStderr: ".$this->trimDiagnosticBuffer( $stderr );
		}
		if ( \trim( $stdout ) !== '' ) {
			$message .= "\nStdout: ".$this->trimDiagnosticBuffer( $stdout );
		}

		return new \RuntimeException( $message );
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

	/**
	 * @return array{url:string,title:string,wp_cli_service:string}
	 */
	private function siteDefinition( string $site ) :array {
		if ( $site === self::MASTER ) {
			return [
				'url'            => self::MASTER_INTERNAL_URL,
				'title'          => 'Shield Cross-Site Master',
				'wp_cli_service' => self::MASTER_WPCLI_SERVICE,
			];
		}
		if ( $site === self::SLAVE ) {
			return [
				'url'            => self::SLAVE_INTERNAL_URL,
				'title'          => 'Shield Cross-Site Slave',
				'wp_cli_service' => self::SLAVE_WPCLI_SERVICE,
			];
		}
		throw new \InvalidArgumentException( 'Unknown cross-site role: '.$site );
	}

	private function setupOutputHandler( bool $showSetupOutput ) :?callable {
		return $showSetupOutput ? null : static function () :void {};
	}

	private function stage( string $stage ) :void {
		$this->lastStage = $stage;
	}
}
