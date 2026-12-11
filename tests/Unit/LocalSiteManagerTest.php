<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit;

use FernleafSystems\ShieldPlatform\Tooling\Testing\BrowserTestLanePool;
use FernleafSystems\ShieldPlatform\Tooling\Testing\LocalSiteDefinitions;
use FernleafSystems\ShieldPlatform\Tooling\Testing\LocalSiteManager;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\MinimumRequirements;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TempDirLifecycleTrait;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\RecordingDockerComposeExecutor;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\RecordingLocalSiteProbe;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\RecordingLocalSiteRuntimeRefresher;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\RecordingProcessRunner;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\RecordingSourceGeneratedConfigReadiness;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\RecordingTestingEnvironmentResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Path;

class LocalSiteManagerTest extends TestCase {

	use TempDirLifecycleTrait;

	private const PULL_WORDPRESS_IMAGES = [ 'pull', '--quiet', 'wordpress', 'wp-cli' ];

	private const COMPARE_LANE_WORDPRESS = [
		'run',
		'--rm',
		'--no-deps',
		'-T',
		'--entrypoint',
		'cmp',
		'wordpress',
		'-s',
		'/usr/src/wordpress/wp-includes/version.php',
		'/var/www/html/wp-includes/version.php',
	];

	private string $projectRoot;

	protected function setUp() :void {
		parent::setUp();
		$this->projectRoot = $this->createTrackedTempDir( 'shield-local-site-' );
		$this->seedRequiredFiles( $this->projectRoot );
	}

	protected function tearDown() :void {
		$this->cleanupTrackedTempDirs();
		parent::tearDown();
	}

	public function testUpStartsAndProvisionsWhenSiteIsNotRunning() :void {
		$processRunner = new RecordingProcessRunner( [ 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0 ] );
		$probe = new RecordingLocalSiteProbe( [ true ], [ true, true ], [ false ] );
		$events = [];
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ '', 'wordpress-container' ], $events );
		$generatedConfigReadiness = new RecordingSourceGeneratedConfigReadiness( $events );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher,
			null,
			$generatedConfigReadiness
		);

		$manager->up( $this->projectRoot );

		$this->assertSame( [ 'generated-config', 'runtime-refresh' ], $events );
		$this->assertCount( 1, $dockerComposeExecutor->calls );
		$this->assertSame(
			[ 'up', '-d', '--wait', '--wait-timeout', '60', 'db', 'wordpress' ],
			$dockerComposeExecutor->calls[ 0 ][ 'sub_command' ]
		);
		$this->assertSame( 'shield-local-site', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'COMPOSE_PROJECT_NAME' ] );
		$this->assertSame( MinimumRequirements::PHP, $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'PHP_VERSION' ] );
		$this->assertSame( 'shield-plugin-dev-site', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_DOCKER_LABEL_HARNESS' ] );
		$this->assertSame( 'dev', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_DOCKER_LABEL_LANE' ] );
		$this->assertSame( 'reusable', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_DOCKER_CONTAINER_LIFECYCLE' ] );

		$this->assertCount( 2, $runtimeRefresher->resolveCalls );
		$this->assertCount( 1, $runtimeRefresher->refreshCalls );
		$this->assertSame( 'wordpress-container', $runtimeRefresher->refreshCalls[ 0 ][ 'container_id' ] );
		$this->assertCount( 1, $generatedConfigReadiness->calls );
		$this->assertSame( 'local site tooling', $generatedConfigReadiness->calls[ 0 ][ 'failure_context' ] );
		$this->assertCount( 2, $processRunner->calls );
		$this->assertSame( 'docker', $processRunner->calls[ 0 ][ 'command' ][ 0 ] );
		$this->assertContains( 'inspect', $processRunner->calls[ 0 ][ 'command' ] );
		$this->assertContains( 'wp-cli', $processRunner->calls[ 1 ][ 'command' ] );
	}

	public function testEnsureReadyPassesTestProfileProvisioningMetadata() :void {
		$processRunner = new RecordingProcessRunner( [ 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0 ] );
		$probe = new RecordingLocalSiteProbe( [ true ], [ true, true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ '', 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::test(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher
		);

		$manager->ensureReady( $this->projectRoot, true );

		$provisionCommand = $this->findProcessCommandContaining( $processRunner, 'SHIELD_LOCAL_SITE_PROFILE=test' );
		$this->assertContains( 'SHIELD_LOCAL_SITE_TITLE=Shield Local Test Site', $provisionCommand );
	}

	public function testEnsureReadyReusesHealthySiteAndOnlyRunsProvisioning() :void {
		$processRunner = new RecordingProcessRunner( [ 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor();
		$probe = new RecordingLocalSiteProbe( [ true, true ], [ true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher
		);

		$manager->ensureReady( $this->projectRoot, false );

		$this->assertCount( 0, $dockerComposeExecutor->calls );
		$this->assertCount( 1, $runtimeRefresher->refreshCalls );
		$this->assertCount( 3, $processRunner->calls );
	}

	public function testProvisioningFailureRetainsOutputWhenSetupIsQuiet() :void {
		$processRunner = RecordingProcessRunner::strict( [ 0, 0, [
			'exit_code' => 1,
			'stdout' => "WordPress installation failed.\n",
			'stderr' => "Database connection refused.\n",
		] ] );
		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			new RecordingDockerComposeExecutor(),
			new RecordingLocalSiteProbe( [ true, true ], [ true ], [ false ] ),
			new RecordingLocalSiteRuntimeRefresher( [ 'wordpress-container' ] )
		);

		try {
			$manager->wpCapture( $this->projectRoot, [ 'option', 'get', 'home' ] );
			$this->fail( 'A failed provision command must stop site preparation.' );
		}
		catch ( \RuntimeException $exception ) {
			$this->assertStringContainsString( 'Failed to provision', $exception->getMessage() );
			$this->assertStringContainsString( 'WordPress installation failed.', $exception->getMessage() );
			$this->assertStringContainsString( 'Database connection refused.', $exception->getMessage() );
		}
	}

	public function testUpReusesHealthySiteWithoutBaselineProvisioning() :void {
		$processRunner = new RecordingProcessRunner( [ 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor();
		$probe = new RecordingLocalSiteProbe( [ true, true ], [ true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher
		);

		$this->assertSame( 0, $manager->up( $this->projectRoot ) );
		$this->assertCount( 0, $dockerComposeExecutor->calls );
		$this->assertCount( 1, $runtimeRefresher->refreshCalls );
		$this->assertCount( 2, $processRunner->calls );
		foreach ( $processRunner->calls as $call ) {
			$this->assertNotContains( 'wp-cli', $call[ 'command' ] );
		}
	}

	public function testReusableLocalSiteLabelsAreStableAcrossCommandInstances() :void {
		$firstDockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0 ] );
		$firstProcessRunner = new RecordingProcessRunner( [ 0 ] );
		$firstManager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$firstProcessRunner,
			new RecordingTestingEnvironmentResolver(),
			$firstDockerComposeExecutor,
			new RecordingLocalSiteProbe( [ true ], [ true, true ], [ false ] ),
			new RecordingLocalSiteRuntimeRefresher( [ '', 'wordpress-container' ] )
		);
		$firstManager->ensureReady( $this->projectRoot, false );

		$firstLabels = $firstDockerComposeExecutor->calls[ 0 ][ 'env_overrides' ];
		$volumeLabels = \json_encode( [
			'com.fernleaf.harness' => $firstLabels[ 'SHIELD_DOCKER_LABEL_HARNESS' ],
			'com.fernleaf.lane' => $firstLabels[ 'SHIELD_DOCKER_LABEL_LANE' ],
			'com.fernleaf.lifecycle' => $firstLabels[ 'SHIELD_DOCKER_VOLUME_LIFECYCLE' ],
			'com.fernleaf.run-id' => $firstLabels[ 'SHIELD_DOCKER_VOLUME_RUN_ID' ],
			'com.fernleaf.expires-at' => $firstLabels[ 'SHIELD_DOCKER_VOLUME_EXPIRES_AT' ],
		], \JSON_THROW_ON_ERROR );
		$networkLabels = \json_encode( [
			'com.fernleaf.harness' => $firstLabels[ 'SHIELD_DOCKER_LABEL_HARNESS' ],
			'com.fernleaf.lane' => $firstLabels[ 'SHIELD_DOCKER_LABEL_LANE' ],
			'com.fernleaf.lifecycle' => $firstLabels[ 'SHIELD_DOCKER_CONTAINER_LIFECYCLE' ],
			'com.fernleaf.run-id' => $firstLabels[ 'SHIELD_DOCKER_CONTAINER_RUN_ID' ],
			'com.fernleaf.expires-at' => $firstLabels[ 'SHIELD_DOCKER_CONTAINER_EXPIRES_AT' ],
		], \JSON_THROW_ON_ERROR );

		$secondDockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0 ] );
		$secondProcessRunner = new RecordingProcessRunner( [ [
			'exit_code' => 0,
			'stdout' => $volumeLabels."\n".$networkLabels."\n",
		] ] );
		$secondManager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$secondProcessRunner,
			new RecordingTestingEnvironmentResolver(),
			$secondDockerComposeExecutor,
			new RecordingLocalSiteProbe( [ true ], [ true, true ], [ false ] ),
			new RecordingLocalSiteRuntimeRefresher( [ '', 'wordpress-container' ] )
		);
		$secondManager->ensureReady( $this->projectRoot, false );

		$secondLabels = $secondDockerComposeExecutor->calls[ 0 ][ 'env_overrides' ];
		foreach ( [
			'SHIELD_DOCKER_CONTAINER_RUN_ID',
			'SHIELD_DOCKER_CONTAINER_EXPIRES_AT',
			'SHIELD_DOCKER_VOLUME_RUN_ID',
			'SHIELD_DOCKER_VOLUME_EXPIRES_AT',
		] as $label ) {
			$this->assertSame( $firstLabels[ $label ], $secondLabels[ $label ] );
		}
		$this->assertSame(
			[ 'docker', 'inspect', '--format', '{{json .Labels}}', 'shield-local-site_site-wp', 'shield-local-site_default' ],
			$secondProcessRunner->calls[ 0 ][ 'command' ]
		);
	}

	public function testWpEnsuresReadyThenRunsWpCliPassthrough() :void {
		$processRunner = new RecordingProcessRunner( [ 0, 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor();
		$probe = new RecordingLocalSiteProbe( [ true, true ], [ true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher
		);

		$exitCode = $manager->wp( $this->projectRoot, [ 'plugin', 'list' ] );

		$this->assertSame( 0, $exitCode );
		$this->assertCount( 1, $runtimeRefresher->refreshCalls );
		$this->assertCount( 4, $processRunner->calls );
		$this->assertSame(
			[
				'docker',
				'compose',
				'-f',
				'tests/docker/docker-compose.local-site.yml',
				'run',
				'--rm',
				'-T',
				'wp-cli',
				'wp',
				'plugin',
				'list',
				'--allow-root',
			],
			$processRunner->calls[ 3 ][ 'command' ]
		);
	}

	public function testWpCaptureReturnsCommandStdoutAndRoutesSetupNoiseToStderr() :void {
		$processRunner = new RecordingProcessRunner( [
			[
				'exit_code' => 0,
			],
			[
				'exit_code' => 0,
			],
			[
				'exit_code' => 0,
				'stdout' => "provisioning\n",
			],
			[
				'exit_code' => 0,
				'stdout' => "{\"ok\":true}\n",
				'stderr' => "fixture-warning\n",
			],
		] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor();
		$probe = new RecordingLocalSiteProbe( [ true, true ], [ true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher
		);

		$captured = $manager->wpCapture( $this->projectRoot, [ 'eval', 'return wp_json_encode(["ok" => true]);' ] );

		$this->assertSame( "{\"ok\":true}\n", $captured[ 'stdout' ] );
		$this->assertStringContainsString( 'provisioning', $captured[ 'stderr' ] );
		$this->assertStringContainsString( 'fixture-warning', $captured[ 'stderr' ] );
		$this->assertCount( 4, $processRunner->calls );
		$this->assertFalse( $processRunner->calls[ 0 ][ 'has_output_callback' ] );
		$this->assertTrue( $processRunner->calls[ 1 ][ 'has_output_callback' ] );
		$this->assertTrue( $processRunner->calls[ 2 ][ 'has_output_callback' ] );
		$this->assertTrue( $processRunner->calls[ 3 ][ 'has_output_callback' ] );
	}

	public function testEnsureReadyFailsFastWhenReusedSiteIsUnhealthyBeforeRefresh() :void {
		$this->expectExceptionMessage( 'Local dev site is already running but unhealthy before runtime refresh.' );

		$processRunner = new RecordingProcessRunner( [ 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor();
		$probe = new RecordingLocalSiteProbe( [ false ], [ true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher
		);

		try {
			$manager->ensureReady( $this->projectRoot, false );
		}
		finally {
			$this->assertCount( 0, $dockerComposeExecutor->calls );
			$this->assertCount( 0, $runtimeRefresher->refreshCalls );
			$this->assertCount( 2, $processRunner->calls );
		}
	}

	public function testEnsureReadyFailsFastWhenSiteIsUnhealthyAfterRefresh() :void {
		$this->expectExceptionMessage( 'Local dev site is unhealthy after runtime refresh.' );

		$processRunner = new RecordingProcessRunner( [ 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor();
		$probe = new RecordingLocalSiteProbe( [ true ], [ false ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher
		);

		try {
			$manager->ensureReady( $this->projectRoot, false );
		}
		finally {
			$this->assertCount( 1, $runtimeRefresher->refreshCalls );
			$this->assertCount( 2, $processRunner->calls );
		}
	}

	public function testEnsureReadyFailsFastOnPortConflict() :void {
		$this->expectExceptionMessage( 'Port 8888 is already in use' );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			new RecordingProcessRunner(),
			new RecordingTestingEnvironmentResolver(),
			new RecordingDockerComposeExecutor(),
			new RecordingLocalSiteProbe( [ false ], [ true ], [ true ] ),
			new RecordingLocalSiteRuntimeRefresher( [ '' ] )
		);

		$manager->ensureReady( $this->projectRoot, false );
	}

	public function testEnsureReadyFailsFastWhenRequiredArtifactsAreMissing() :void {
		$this->expectExceptionMessage( 'Compiled assets are missing' );
		$this->cleanupTrackedTempDirs();
		$this->projectRoot = $this->createTrackedTempDir( 'shield-local-site-missing-' );
		\mkdir( Path::join( $this->projectRoot, 'vendor' ), 0777, true );
		\file_put_contents( Path::join( $this->projectRoot, 'vendor', 'autoload.php' ), '<?php' );
		\file_put_contents( Path::join( $this->projectRoot, 'plugin.json' ), '{}' );
		\file_put_contents( Path::join( $this->projectRoot, 'icwp-wpsf.php' ), '<?php' );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			new RecordingProcessRunner(),
			new RecordingTestingEnvironmentResolver(),
			new RecordingDockerComposeExecutor(),
			new RecordingLocalSiteProbe(),
			new RecordingLocalSiteRuntimeRefresher( [ '' ] )
		);

		$manager->ensureReady( $this->projectRoot, false );
	}

	public function testEnsureReadyFailsFastWhenSiteIsUnhealthyAfterProvisioning() :void {
		$this->expectExceptionMessage( 'Local dev site is unhealthy after provisioning.' );

		$processRunner = new RecordingProcessRunner( [ 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor();
		$probe = new RecordingLocalSiteProbe( [ true, false ], [ true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher
		);

		try {
			$manager->ensureReady( $this->projectRoot, false );
		}
		finally {
			$this->assertCount( 1, $runtimeRefresher->refreshCalls );
			$this->assertCount( 3, $processRunner->calls );
		}
	}

	public function testResetDestroysStateAndReprovisions() :void {
		$processRunner = new RecordingProcessRunner( [ 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 0 ] );
		$probe = new RecordingLocalSiteProbe( [ true ], [ true, true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ '', 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher
		);

		$exitCode = $manager->reset( $this->projectRoot );

		$this->assertSame( 0, $exitCode );
		$this->assertCount( 2, $dockerComposeExecutor->calls );
		$this->assertSame( [ 'down', '-v', '--remove-orphans' ], $dockerComposeExecutor->calls[ 0 ][ 'sub_command' ] );
		$this->assertSame( [ 'up', '-d', '--wait', '--wait-timeout', '60', 'db', 'wordpress' ], $dockerComposeExecutor->calls[ 1 ][ 'sub_command' ] );
	}

	public function testBrowserLaneResetUsesSharedDatabaseWithoutTearingItDown() :void {
		$processRunner = new RecordingProcessRunner( [ 0, 0, 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 0, 0 ] );
		$probe = new RecordingLocalSiteProbe( [ true ], [ true, true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ '', 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::browserLane( 2 ),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher
		);

		$exitCode = $manager->reset( $this->projectRoot, true );

		$this->assertSame( 0, $exitCode );
		$this->assertSame( [ 'tests/docker/docker-compose.browser-db.yml' ], $dockerComposeExecutor->calls[ 0 ][ 'compose_files' ] );
		$this->assertSame( [ 'up', '-d', '--wait', '--wait-timeout', '60', 'db' ], $dockerComposeExecutor->calls[ 0 ][ 'sub_command' ] );
		$this->assertSame( 'shield-browser-lanes-db', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'COMPOSE_PROJECT_NAME' ] );
		$this->assertSame( 'shield-plugin-browser', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_BROWSER_LABEL_HARNESS' ] );
		$this->assertSame( 'shared', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_BROWSER_LABEL_LANE' ] );
		$this->assertSame( 'browser-shared-reusable', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_BROWSER_CONTAINER_RUN_ID' ] );
		$this->assertSame( 'reusable', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_BROWSER_CONTAINER_LIFECYCLE' ] );
		$this->assertSame( [ 'tests/docker/docker-compose.browser-lane.yml' ], $dockerComposeExecutor->calls[ 1 ][ 'compose_files' ] );
		$this->assertSame( [ 'down', '-v', '--remove-orphans' ], $dockerComposeExecutor->calls[ 1 ][ 'sub_command' ] );
		$this->assertSame( 'shield-browser-lane-2', $dockerComposeExecutor->calls[ 1 ][ 'env_overrides' ][ 'COMPOSE_PROJECT_NAME' ] );
		$this->assertSame( [ 'tests/docker/docker-compose.browser-lane.yml' ], $dockerComposeExecutor->calls[ 2 ][ 'compose_files' ] );
		$this->assertSame( [ 'up', '-d', 'wordpress' ], $dockerComposeExecutor->calls[ 2 ][ 'sub_command' ] );
		$this->assertSame( '8902', $dockerComposeExecutor->calls[ 2 ][ 'env_overrides' ][ 'SHIELD_LOCAL_SITE_PORT' ] );
		$this->assertSame( 'shield_browser_lane_2', $dockerComposeExecutor->calls[ 2 ][ 'env_overrides' ][ 'SHIELD_LOCAL_SITE_DB_NAME' ] );
		$this->assertSame( 'shield-browser-lanes-db:3306', $dockerComposeExecutor->calls[ 2 ][ 'env_overrides' ][ 'SHIELD_LOCAL_SITE_DB_HOST' ] );
		$this->assertSame( 'shield-plugin-browser', $dockerComposeExecutor->calls[ 2 ][ 'env_overrides' ][ 'SHIELD_BROWSER_LABEL_HARNESS' ] );
		$this->assertSame( 'browser-lane-2', $dockerComposeExecutor->calls[ 2 ][ 'env_overrides' ][ 'SHIELD_BROWSER_LABEL_LANE' ] );
		$resetCommand = $this->findProcessCommandContaining( $processRunner, 'DROP DATABASE IF EXISTS `shield_browser_lane_2`; CREATE DATABASE `shield_browser_lane_2`;' );
		$this->assertMysqlTcpCommand( $resetCommand, 'mysql' );
	}

	public function testBrowserLaneReusesRunningSharedDatabaseWithoutComposeUp() :void {
		$processRunner = new RecordingProcessRunner( [
			0,
			[
				'exit_code' => 0,
				'stdout' => "true\n",
			],
			0,
			0,
			0,
		] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 0 ] );
		$manager = new LocalSiteManager(
			LocalSiteDefinitions::browserLane( 2 ),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			new RecordingLocalSiteProbe( [ true ], [ true, true ], [ false ] ),
			new RecordingLocalSiteRuntimeRefresher( [ '', 'wordpress-container' ] ),
			null,
			null,
			$this->tempLanePool()
		);

		$this->assertSame( 0, $manager->reset( $this->projectRoot, true ) );
		$this->assertSame(
			[ 'docker', 'container', 'inspect', '--format', '{{.State.Running}}', 'shield-browser-lanes-db' ],
			$processRunner->calls[ 1 ][ 'command' ]
		);
		foreach ( $dockerComposeExecutor->calls as $call ) {
			$this->assertNotSame( [ 'tests/docker/docker-compose.browser-db.yml' ], $call[ 'compose_files' ] );
		}
	}

	public function testPrepareBrowserLaneCleanResetsRefreshesInstallsFixtureEndpointAndWritesMarker() :void {
		$processRunner = new RecordingProcessRunner( [ 0, 0, 0, 0, 0, 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 0, 0, 0 ] );
		$probe = new RecordingLocalSiteProbe( [ true ], [ true, true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ '', 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::browserLane( 2 ),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher,
			null,
			null,
			$this->tempLanePool()
		);

		$exitCode = $manager->prepareBrowserLane(
			$this->projectRoot,
			'clean',
			true,
			'fixture-token',
			static function () :void {}
		);

		$this->assertSame( 0, $exitCode );
		$this->assertSame( [ 'up', '-d', '--wait', '--wait-timeout', '60', 'db' ], $dockerComposeExecutor->calls[ 0 ][ 'sub_command' ] );
		$this->assertSame( self::PULL_WORDPRESS_IMAGES, $dockerComposeExecutor->calls[ 1 ][ 'sub_command' ] );
		$this->assertSame( [ 'down', '-v', '--remove-orphans' ], $dockerComposeExecutor->calls[ 2 ][ 'sub_command' ] );
		$this->assertSame( [ 'up', '-d', 'wordpress' ], $dockerComposeExecutor->calls[ 3 ][ 'sub_command' ] );
		$this->assertCount( 1, $runtimeRefresher->refreshCalls );
		$resetCommand = $this->findProcessCommandContaining( $processRunner, 'DROP DATABASE IF EXISTS `shield_browser_lane_2`; CREATE DATABASE `shield_browser_lane_2`;' );
		$this->assertMysqlTcpCommand( $resetCommand, 'mysql' );
		$this->assertSame(
			[
				'docker',
				'cp',
				'tests/browser/support/shield-browser-fixtures.php',
				'wordpress-container:/tmp/shield-browser-fixtures.php',
			],
			$this->findProcessCommandContaining( $processRunner, 'tests/browser/support/shield-browser-fixtures.php' )
		);
		$this->findProcessCommandContaining( $processRunner, 'SHIELD_BROWSER_FIXTURE_TOKEN=fixture-token' );
		$this->findProcessCommandContaining( $processRunner, '/var/www/html/wp-content/plugins/wp-simple-firewall/tests/docker/provision-local-site.sh' );
		$markerCommand = $this->findProcessCommandContaining( $processRunner, 'SHIELD_BROWSER_READY_MARKER=/var/www/html/wp-content/.shield-browser-lane-ready.json' );
		$marker = $this->browserReadyMarkerFromCommand( $markerCommand );
		$this->assertSame( 3, $marker[ 'schema_version' ] ?? null );
		$this->assertSame( 'http://127.0.0.1:8902', $marker[ 'site_url' ] ?? null );
		$this->assertSame( 'shield_browser_lane_2', $marker[ 'db_name' ] ?? null );
		$this->assertSame( 'admin', $marker[ 'admin_user' ] ?? null );
		$this->assertSame( 'browser-lane-2', $marker[ 'profile' ] ?? null );
		$this->assertSame( 'shield-browser-fixture-v1', $marker[ 'fixture_contract' ] ?? null );
		$this->assertSame( \hash( 'sha256', 'fixture-token' ), $marker[ 'fixture_token_sha256' ] ?? null );
		$this->assertSame( '', $marker[ 'runtime_manifest_hash' ] ?? null );
		$this->assertGreaterThan( $marker[ 'created_at_unix' ] ?? 0, $marker[ 'expires_at_unix' ] ?? 0 );
	}

	public function testPrepareBrowserLaneWarmEnsuresSchemaAndSkipsBaselineWithValidMarkerAndHealthySite() :void {
		$hostManifest = [
			'schema_version' => 1,
			'generated_at_unix' => 1,
			'files' => [
				'icwp-wpsf.php' => [
					'sha256' => \str_repeat( 'a', 64 ),
					'size' => 1,
				],
			],
		];
		$marker = $this->browserReadyMarkerJson(
			'http://127.0.0.1:8901',
			'shield_browser_lane_1',
			'browser-lane-1',
			'fixture-token',
			$hostManifest
		);
		$processRunner = new RecordingProcessRunner( [
			0,
			0,
			0,
			0,
			0,
			0,
			0,
			[
				'exit_code' => 0,
				'stdout' => $marker,
			],
		] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 0, 0 ] );
		$probe = new RecordingLocalSiteProbe( [ true, true ], [ true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::browserLane( 1 ),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher,
			null,
			null,
			$this->tempLanePool()
		);

		$exitCode = $manager->prepareBrowserLane(
			$this->projectRoot,
			'warm',
			true,
			'fixture-token',
			static function () :void {},
			$hostManifest
		);

		$this->assertSame( 0, $exitCode );
		$this->assertSame(
			[ [ 'up', '-d', '--wait', '--wait-timeout', '60', 'db' ], self::PULL_WORDPRESS_IMAGES, self::COMPARE_LANE_WORDPRESS ],
			\array_column( $dockerComposeExecutor->calls, 'sub_command' )
		);
		$this->assertMysqlTcpCommand( $this->findProcessCommandContaining(
			$processRunner,
			'CREATE DATABASE IF NOT EXISTS `shield_browser_lane_1`'
		), 'mysql' );
		$this->assertCount( 1, $runtimeRefresher->refreshCalls );
		$this->assertSame( $hostManifest, $runtimeRefresher->refreshCalls[ 0 ][ 'host_manifest' ] );
		$this->assertSame(
			[
				'docker',
				'cp',
				'tests/browser/support/shield-browser-fixtures.php',
				'wordpress-container:/tmp/shield-browser-fixtures.php',
			],
			$this->findProcessCommandContaining( $processRunner, 'tests/browser/support/shield-browser-fixtures.php' )
		);
		$this->findProcessCommandContaining( $processRunner, 'SHIELD_BROWSER_FIXTURE_TOKEN=fixture-token' );
		foreach ( $processRunner->calls as $call ) {
			$this->assertNotContains( '/var/www/html/wp-content/plugins/wp-simple-firewall/tests/docker/provision-local-site.sh', $call[ 'command' ] );
			$this->assertNotContains( 'SHIELD_BROWSER_READY_MARKER=/var/www/html/wp-content/.shield-browser-lane-ready.json', $call[ 'command' ] );
		}
	}

	public function testPrepareBrowserLaneWarmProvisionsWhenMarkerIsStale() :void {
		$hostManifest = [
			'schema_version' => 1,
			'generated_at_unix' => 1,
			'files' => [
				'icwp-wpsf.php' => [
					'sha256' => \str_repeat( 'a', 64 ),
					'size' => 1,
				],
			],
		];
		$staleMarker = \json_encode( [
			'schema_version' => 1,
			'site_url'       => 'http://127.0.0.1:8901',
			'db_name'        => 'shield_browser_lane_1',
			'admin_user'     => 'admin',
			'profile'        => 'browser-lane-1',
		], \JSON_UNESCAPED_SLASHES ) ?: '{}';
		$processRunner = new RecordingProcessRunner( [
			0,
			0,
			0,
			0,
			0,
			[
				'exit_code' => 0,
				'stdout' => $staleMarker,
			],
			0,
			0,
		] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 0, 0 ] );
		$probe = new RecordingLocalSiteProbe( [ true, true ], [ true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::browserLane( 1 ),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher,
			null,
			null,
			$this->tempLanePool()
		);

		$exitCode = $manager->prepareBrowserLane(
			$this->projectRoot,
			'warm',
			true,
			'fixture-token',
			static function () :void {},
			$hostManifest
		);

		$this->assertSame( 0, $exitCode );
		$this->assertSame(
			[ [ 'up', '-d', '--wait', '--wait-timeout', '60', 'db' ], self::PULL_WORDPRESS_IMAGES, self::COMPARE_LANE_WORDPRESS ],
			\array_column( $dockerComposeExecutor->calls, 'sub_command' )
		);
		$this->findProcessCommandContaining( $processRunner, '/var/www/html/wp-content/plugins/wp-simple-firewall/tests/docker/provision-local-site.sh' );
		$marker = $this->browserReadyMarkerFromCommand( $this->findProcessCommandContaining(
			$processRunner,
			'SHIELD_BROWSER_READY_MARKER=/var/www/html/wp-content/.shield-browser-lane-ready.json'
		) );
		$this->assertSame( 3, $marker[ 'schema_version' ] ?? null );
		$this->assertSame( $this->runtimeManifestHash( $hostManifest ), $marker[ 'runtime_manifest_hash' ] ?? null );
	}

	public function testPrepareBrowserLaneWarmRebuildsALaneWithAnOlderWordPressThanItsImage() :void {
		$processRunner = new RecordingProcessRunner( [ 0, 0, 0, 0, 0, 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 0, 1, 0, 0 ] );

		$exitCode = $this->browserLaneTwo( $processRunner, $dockerComposeExecutor, $this->tempLanePool() )
						 ->prepareBrowserLane( $this->projectRoot, 'warm', true, 'fixture-token', static function () :void {} );

		$this->assertSame( 0, $exitCode );
		$this->assertSame(
			[
				[ 'up', '-d', '--wait', '--wait-timeout', '60', 'db' ],
				self::PULL_WORDPRESS_IMAGES,
				self::COMPARE_LANE_WORDPRESS,
				[ 'down', '-v', '--remove-orphans' ],
				[ 'up', '-d', 'wordpress' ],
			],
			\array_column( $dockerComposeExecutor->calls, 'sub_command' )
		);
		$this->findProcessCommandContaining( $processRunner, 'DROP DATABASE IF EXISTS `shield_browser_lane_2`; CREATE DATABASE `shield_browser_lane_2`;' );
		$this->findProcessCommandContaining( $processRunner, '/var/www/html/wp-content/plugins/wp-simple-firewall/tests/docker/provision-local-site.sh' );
	}

	public function testWordPressImagesAreCheckedForAtMostOnceADay() :void {
		$lanePool = $this->tempLanePool();
		$checkedFile = Path::join( $lanePool->lockDir(), 'wordpress-images-checked-php8.2' );
		// Another PHP version's images being checked says nothing about these.
		\touch( Path::join( $lanePool->lockDir(), 'wordpress-images-checked-php8.3' ) );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 0, 0, 0 ] );
		$this->browserLaneTwo( new RecordingProcessRunner( [ 0, 0, 0, 0, 0, 0, 0 ] ), $dockerComposeExecutor, $lanePool )
			 ->prepareBrowserLane( $this->projectRoot, 'clean', true, 'fixture-token', static function () :void {} );
		$this->assertContains( self::PULL_WORDPRESS_IMAGES, \array_column( $dockerComposeExecutor->calls, 'sub_command' ) );

		\touch( $checkedFile, \time() - 60 );
		\clearstatcache();
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 0, 0 ] );
		$this->browserLaneTwo( new RecordingProcessRunner( [ 0, 0, 0, 0, 0, 0, 0 ] ), $dockerComposeExecutor, $lanePool )
			 ->prepareBrowserLane( $this->projectRoot, 'clean', true, 'fixture-token', static function () :void {} );
		$this->assertNotContains( self::PULL_WORDPRESS_IMAGES, \array_column( $dockerComposeExecutor->calls, 'sub_command' ) );

		\touch( $checkedFile, \time() - 25*60*60 );
		\clearstatcache();
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 0, 0, 0 ] );
		$this->browserLaneTwo( new RecordingProcessRunner( [ 0, 0, 0, 0, 0, 0, 0 ] ), $dockerComposeExecutor, $lanePool )
			 ->prepareBrowserLane( $this->projectRoot, 'clean', true, 'fixture-token', static function () :void {} );
		$this->assertContains( self::PULL_WORDPRESS_IMAGES, \array_column( $dockerComposeExecutor->calls, 'sub_command' ) );
		\clearstatcache();
		$this->assertGreaterThan( \time() - 60, \filemtime( $checkedFile ) );
	}

	public function testPrepareBrowserLaneCarriesOnWithLocalImagesWhenTheyCannotBeChecked() :void {
		$lanePool = $this->tempLanePool();
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 1, 0, 0 ] );

		$exitCode = $this->browserLaneTwo( new RecordingProcessRunner( [ 0, 0, 0, 0, 0, 0, 0 ] ), $dockerComposeExecutor, $lanePool )
						 ->prepareBrowserLane( $this->projectRoot, 'clean', true, 'fixture-token', static function () :void {} );

		$this->assertSame( 0, $exitCode );
		$this->assertSame( [ 'up', '-d', 'wordpress' ], $dockerComposeExecutor->calls[ 3 ][ 'sub_command' ] ?? null );
		// Not marked as checked, so the next run tries again.
		$this->assertFileDoesNotExist( Path::join( $lanePool->lockDir(), 'wordpress-images-checked-php8.2' ) );
	}

	public function testResetFailsFastWhenBrowserPrerequisitesAreMissing() :void {
		$this->expectExceptionMessage( 'Playwright is not installed' );
		$this->cleanupTrackedTempDirs();
		$this->projectRoot = $this->createTrackedTempDir( 'shield-local-site-browser-missing-' );
		\mkdir( Path::join( $this->projectRoot, 'vendor' ), 0777, true );
		\mkdir( Path::join( $this->projectRoot, 'assets', 'dist' ), 0777, true );
		\file_put_contents( Path::join( $this->projectRoot, 'vendor', 'autoload.php' ), '<?php' );
		\file_put_contents( Path::join( $this->projectRoot, 'plugin.json' ), '{}' );
		\file_put_contents( Path::join( $this->projectRoot, 'icwp-wpsf.php' ), '<?php' );

		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0, 0 ] );
		$manager = new LocalSiteManager(
			LocalSiteDefinitions::test(),
			new RecordingProcessRunner( [ 0 ] ),
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			new RecordingLocalSiteProbe( [ true ], [ true, true ], [ false ] ),
			new RecordingLocalSiteRuntimeRefresher( [ '', 'wordpress-container' ] )
		);

		try {
			$manager->reset( $this->projectRoot, true );
		}
		finally {
			$this->assertCount( 0, $dockerComposeExecutor->calls );
		}
	}

	public function testTestSiteUsesDistinctProjectNamePortAndDbName() :void {
		$processRunner = new RecordingProcessRunner( [ 0, 0 ] );
		$dockerComposeExecutor = new RecordingDockerComposeExecutor( [ 0 ] );
		$probe = new RecordingLocalSiteProbe( [ true ], [ true, true ], [ false ] );
		$runtimeRefresher = new RecordingLocalSiteRuntimeRefresher( [ '', 'wordpress-container' ] );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::test(),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			$probe,
			$runtimeRefresher
		);

		$manager->ensureReady( $this->projectRoot, false );

		$this->assertSame( 'shield-test-site', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'COMPOSE_PROJECT_NAME' ] );
		$this->assertSame( '8889', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_LOCAL_SITE_PORT' ] );
		$this->assertSame( 'shield_test_site', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_LOCAL_SITE_DB_NAME' ] );
		$this->assertSame( 'shield-plugin-test-site', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_DOCKER_LABEL_HARNESS' ] );
		$this->assertSame( 'test', $dockerComposeExecutor->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_DOCKER_LABEL_LANE' ] );
	}

	public function testEnsureReadyFailsFastWhenSourceMetadataRemainsOutOfSync() :void {
		$this->writeMetadataFiles( $this->projectRoot, '21.99.3', '21.99.3', '21.99.4', '202604.1701', '202604.1801' );
		$this->expectExceptionMessage( 'Generated plugin.json is out of sync with plugin-spec/01_properties.json' );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			new RecordingProcessRunner( [ 0 ] ),
			new RecordingTestingEnvironmentResolver(),
			new RecordingDockerComposeExecutor(),
			new RecordingLocalSiteProbe(),
			new RecordingLocalSiteRuntimeRefresher( [ '' ] )
		);

		$manager->ensureReady( $this->projectRoot, false );
	}

	public function testEnsureReadyFailsFastWhenPluginHeaderRemainsOutOfSync() :void {
		$this->writeMetadataFiles( $this->projectRoot, '21.99.4', '21.99.3', '21.99.3', '202604.1701', '202604.1701' );
		$this->expectExceptionMessage( 'Generated plugin.json and icwp-wpsf.php plugin header are out of sync' );

		$manager = new LocalSiteManager(
			LocalSiteDefinitions::dev(),
			new RecordingProcessRunner( [ 0 ] ),
			new RecordingTestingEnvironmentResolver(),
			new RecordingDockerComposeExecutor(),
			new RecordingLocalSiteProbe(),
			new RecordingLocalSiteRuntimeRefresher( [ '' ] )
		);

		$manager->ensureReady( $this->projectRoot, false );
	}

	/**
	 * @param array<string> $command
	 * @return array<string,mixed>
	 */
	/**
	 * A lane pool of its own, so no test touches the machine's lane state.
	 */
	private function tempLanePool() :BrowserTestLanePool {
		return new BrowserTestLanePool( $this->createTrackedTempDir( 'shield-local-site-lane-locks-' ) );
	}

	/**
	 * Browser lane 2 with no WordPress container running yet.
	 */
	private function browserLaneTwo(
		RecordingProcessRunner $processRunner,
		RecordingDockerComposeExecutor $dockerComposeExecutor,
		BrowserTestLanePool $lanePool
	) :LocalSiteManager {
		return new LocalSiteManager(
			LocalSiteDefinitions::browserLane( 2 ),
			$processRunner,
			new RecordingTestingEnvironmentResolver(),
			$dockerComposeExecutor,
			new RecordingLocalSiteProbe( [ true ], [ true, true ], [ false ] ),
			new RecordingLocalSiteRuntimeRefresher( [ '', 'wordpress-container' ] ),
			null,
			null,
			$lanePool
		);
	}

	private function browserReadyMarkerFromCommand( array $command ) :array {
		foreach ( $command as $argument ) {
			if ( \strpos( $argument, 'SHIELD_BROWSER_READY_JSON=' ) === 0 ) {
				$decoded = \json_decode( \substr( $argument, \strlen( 'SHIELD_BROWSER_READY_JSON=' ) ), true );
				$this->assertIsArray( $decoded );
				return $decoded;
			}
		}

		$this->fail( 'Browser ready marker JSON environment argument was not found.' );
	}

	/**
	 * @return string[]
	 */
	private function findProcessCommandContaining( RecordingProcessRunner $processRunner, string $fragment ) :array {
		foreach ( $processRunner->calls as $call ) {
			if ( \strpos( \implode( ' ', $call[ 'command' ] ), $fragment ) !== false ) {
				return $call[ 'command' ];
			}
		}

		$this->fail( 'Process command fragment not found: '.$fragment );
	}

	/**
	 * @param string[] $command
	 */
	private function assertMysqlTcpCommand( array $command, string $binary ) :void {
		$this->assertContains( $binary, $command );
		$this->assertContains( '--protocol=tcp', $command );
		$this->assertContains( '-h', $command );
		$this->assertContains( '127.0.0.1', $command );
	}

	/**
	 * @param array<string,mixed> $hostManifest
	 */
	private function browserReadyMarkerJson(
		string $siteUrl,
		string $dbName,
		string $profile,
		string $fixtureToken,
		array $hostManifest
	) :string {
		return \json_encode( [
			'schema_version'        => 3,
			'site_url'              => $siteUrl,
			'db_name'               => $dbName,
			'admin_user'            => 'admin',
			'profile'               => $profile,
			'fixture_contract'      => 'shield-browser-fixture-v1',
			'fixture_token_sha256'  => \hash( 'sha256', $fixtureToken ),
			'runtime_manifest_hash' => $this->runtimeManifestHash( $hostManifest ),
			'created_at_unix'       => \time(),
			'expires_at_unix'       => \time() + 60,
		], \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR );
	}

	/**
	 * @param array<string,mixed> $hostManifest
	 */
	private function runtimeManifestHash( array $hostManifest ) :string {
		return \hash( 'sha256', \json_encode( $hostManifest, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR ) );
	}

	private function seedRequiredFiles( string $rootDir ) :void {
		\mkdir( Path::join( $rootDir, 'vendor' ), 0777, true );
		\mkdir( Path::join( $rootDir, 'assets', 'dist' ), 0777, true );
		\mkdir( Path::join( $rootDir, 'node_modules', '@playwright', 'test' ), 0777, true );
		\mkdir( Path::join( $rootDir, 'plugin-spec' ), 0777, true );
		\mkdir( Path::join( $rootDir, 'bin' ), 0777, true );
		\mkdir( Path::join( $rootDir, 'tests', 'browser', 'support' ), 0777, true );
		\file_put_contents( Path::join( $rootDir, 'vendor', 'autoload.php' ), '<?php' );
		\file_put_contents( Path::join( $rootDir, 'bin', 'build-config.php' ), '<?php' );
		$this->writeMetadataFiles( $rootDir, '21.99.3', '21.99.3', '21.99.3', '202604.1701', '202604.1701' );
		\file_put_contents( Path::join( $rootDir, 'node_modules', '@playwright', 'test', 'cli.js' ), '' );
		\file_put_contents( Path::join( $rootDir, 'tests', 'browser', 'support', 'shield-browser-fixtures.php' ), '<?php' );
	}

	private function writeMetadataFiles(
		string $rootDir,
		string $headerVersion,
		string $sourceVersion,
		string $configVersion,
		string $sourceBuild,
		string $configBuild
	) :void {
		\file_put_contents(
			Path::join( $rootDir, 'plugin-spec', '01_properties.json' ),
			\json_encode( [
				'version' => $sourceVersion,
				'build' => $sourceBuild,
			], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES ) ?: '{}'
		);
		\file_put_contents(
			Path::join( $rootDir, 'plugin.json' ),
			\json_encode( [
				'properties' => [
					'version' => $configVersion,
					'build' => $configBuild,
				],
			], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES ) ?: '{}'
		);
		\file_put_contents(
			Path::join( $rootDir, 'icwp-wpsf.php' ),
			"<?php\n/*\n * Version: {$headerVersion}\n */\n"
		);
	}
}
