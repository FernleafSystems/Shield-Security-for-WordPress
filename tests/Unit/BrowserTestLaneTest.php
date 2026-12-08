<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit;

use FernleafSystems\ShieldPlatform\Tooling\Testing\BrowserTestLane;
use FernleafSystems\ShieldPlatform\Tooling\Testing\BrowserTestLanePool;
use FernleafSystems\ShieldPlatform\Tooling\Testing\LocalSiteManager;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TempDirLifecycleTrait;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\RecordingLocalSiteRuntimeHostManifestProvider;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\RecordingDockerResourceSweeper;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\RecordingProcessRunner;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\RecordingSourceAssetBuildReadiness;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\RecordingSourceGeneratedConfigReadiness;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class BrowserTestLaneTest extends TestCase {

	use TempDirLifecycleTrait;

	protected function tearDown() :void {
		foreach ( [
			'CI',
			'SHIELD_BROWSER_LANE_COUNT',
			'SHIELD_BROWSER_LANE_POOL_SIZE',
			'SHIELD_BROWSER_LANE_WAIT_SECONDS',
			'SHIELD_BROWSER_MODE',
			'SHIELD_BROWSER_WORKERS',
		] as $name ) {
			\putenv( $name );
		}
		$this->cleanupTrackedTempDirs();
		parent::tearDown();
	}

	public function testRunUsesWarmFourWorkerLocalDefaultAndPassesLaneMap() :void {
		$this->clearBrowserEnvironment();
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-default-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$siteManager = $this->buildSiteManagerMock( 4, 'warm' );
		$events = [];
		$hostManifestProvider = new RecordingLocalSiteRuntimeHostManifestProvider( null, $events );
		$generatedConfigReadiness = new RecordingSourceGeneratedConfigReadiness( $events );
		$assetBuildReadiness = new RecordingSourceAssetBuildReadiness( $events );
		$resourceSweeper = new RecordingDockerResourceSweeper();

		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $siteManager, $this->tempLanePool(), $hostManifestProvider, $generatedConfigReadiness, $assetBuildReadiness, $resourceSweeper ) )->run( $projectRoot )
		);

		$this->assertSame( 0, $exitCode );
		$this->assertSame( [ $projectRoot ], $resourceSweeper->startupSweepCalls );
		$this->assertCount( 1, $resourceSweeper->cleanupRunResourcesCalls );
		$this->assertFalse( $resourceSweeper->cleanupRunResourcesCalls[ 0 ][ 'full_cleanup' ] );
		$this->assertCount( 4, $resourceSweeper->labelEnvironmentCalls );
		$this->assertSame( 'lane-1', $resourceSweeper->labelEnvironmentCalls[ 0 ][ 'lane' ] );
		$this->assertSame( 'lane-4', $resourceSweeper->labelEnvironmentCalls[ 3 ][ 'lane' ] );
		$this->assertSame( [ 'generated-config', 'asset-build', 'host-manifest' ], $events );
		$this->assertCount( 1, $generatedConfigReadiness->calls );
		$this->assertCount( 1, $assetBuildReadiness->calls );
		$this->assertCount( 1, $hostManifestProvider->calls );
		$this->assertSame( 'browser tests', $assetBuildReadiness->calls[ 0 ][ 'failure_context' ] );
		$this->assertSame( 'auto', $hostManifestProvider->calls[ 0 ][ 'mode' ] );
		$this->assertSame(
			[
				\PHP_BINARY,
				'./bin/run-node-tool.php',
				'playwright',
				'test',
				'--workers=4',
			],
			$playwrightRunner->calls[ 0 ][ 'command' ]
		);
		$this->assertSame( [ 'SHIELD_BROWSER_LANE_MAP' ], \array_keys( $playwrightRunner->calls[ 0 ][ 'env_overrides' ] ) );
		$this->assertArrayNotHasKey( 'SHIELD_BROWSER_BASE_URL', $playwrightRunner->calls[ 0 ][ 'env_overrides' ] );
		$this->assertLaneMapIsJsonObject( $playwrightRunner );

		$laneMap = $this->decodeLaneMap( $playwrightRunner );
		$this->assertSame( [ 0, 1, 2, 3 ], \array_keys( $laneMap ) );
		$this->assertSame( 1, $laneMap[ 0 ][ 'laneIndex' ] );
		$this->assertSame( 'http://127.0.0.1:8901', $laneMap[ 0 ][ 'baseUrl' ] );
		$this->assertSame( './test-results/playwright/lane-1/.auth/admin.json', $laneMap[ 0 ][ 'authStatePath' ] );
		$this->assertSame( './test-results/playwright/lane-1', $laneMap[ 0 ][ 'outputDir' ] );
		$this->assertSame( 48, \strlen( (string)$laneMap[ 0 ][ 'fixtureToken' ] ) );
		$this->assertSame( 2, $laneMap[ 1 ][ 'laneIndex' ] );
		$this->assertSame( 'http://127.0.0.1:8902', $laneMap[ 1 ][ 'baseUrl' ] );
		$this->assertSame( './test-results/playwright/lane-2/.auth/admin.json', $laneMap[ 1 ][ 'authStatePath' ] );
	}

	public function testRunTakesOnlyFreeLanesWhenOtherRunsHoldSomeOfThePool() :void {
		$this->clearBrowserEnvironment();
		\putenv( 'SHIELD_BROWSER_LANE_POOL_SIZE=4' );
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-partial-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$lanePool = $this->tempLanePool();
		$otherRunLeases = [
			$lanePool->acquire( static function () :void {} ),
			$lanePool->acquire( static function () :void {} ),
			$lanePool->acquire( static function () :void {} ),
		];

		try {
			$exitCode = $this->runQuietly(
				fn() :int => ( new BrowserTestLane( $playwrightRunner, $this->buildSiteManagerMock( 1, 'warm' ), $lanePool, new RecordingLocalSiteRuntimeHostManifestProvider(), new RecordingSourceGeneratedConfigReadiness(), new RecordingSourceAssetBuildReadiness(), new RecordingDockerResourceSweeper() ) )->run( $projectRoot )
			);
		}
		finally {
			foreach ( $otherRunLeases as $lease ) {
				$lease->release();
			}
		}

		$this->assertSame( 0, $exitCode );
		$this->assertSame( '--workers=1', $playwrightRunner->calls[ 0 ][ 'command' ][ 4 ] );
		$laneMap = $this->decodeLaneMap( $playwrightRunner );
		$this->assertCount( 1, $laneMap );
		$this->assertSame( 4, $laneMap[ 0 ][ 'laneIndex' ] );
	}

	public function testRunSkipsALaneAnotherRunLeftItsResourcesOn() :void {
		$this->clearBrowserEnvironment();
		\putenv( 'SHIELD_BROWSER_LANE_POOL_SIZE=4' );
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-skip-held-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$lanePool = $this->tempLanePool();
		$resourceSweeper = new RecordingDockerResourceSweeper();
		$resourceSweeper->laneRefusals = [ 1 => 'Docker container abc is left on the lane by another run.' ];

		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $this->buildSiteManagerMock( 1, 'warm' ), $lanePool, new RecordingLocalSiteRuntimeHostManifestProvider(), new RecordingSourceGeneratedConfigReadiness(), new RecordingSourceAssetBuildReadiness(), $resourceSweeper ) )->run( $projectRoot, [ '--workers=1' ] )
		);

		$this->assertSame( 0, $exitCode );
		$laneMap = $this->decodeLaneMap( $playwrightRunner );
		$this->assertCount( 1, $laneMap );
		$this->assertSame( 2, $laneMap[ 0 ][ 'laneIndex' ] );
		$this->assertSame( 'lane-2', $resourceSweeper->labelEnvironmentCalls[ 0 ][ 'lane' ] );
		// The skipped lane's lease was given back.
		$lease = $lanePool->tryAcquire( [], static function () :void {} );
		$this->assertNotNull( $lease );
		$this->assertSame( 1, $lease->laneIndex() );
		$lease->release();
	}

	public function testRunWithoutAWorkerCountUsesTheLanesThatAreNotHeld() :void {
		$this->clearBrowserEnvironment();
		\putenv( 'SHIELD_BROWSER_LANE_POOL_SIZE=4' );
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-fewer-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$resourceSweeper = new RecordingDockerResourceSweeper();
		$resourceSweeper->laneRefusals = [ 2 => 'Lane 2 is held.' ];

		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $this->buildSiteManagerMock( 3, 'warm' ), $this->tempLanePool(), new RecordingLocalSiteRuntimeHostManifestProvider(), new RecordingSourceGeneratedConfigReadiness(), new RecordingSourceAssetBuildReadiness(), $resourceSweeper ) )->run( $projectRoot )
		);

		$this->assertSame( 0, $exitCode );
		$this->assertSame( '--workers=3', $playwrightRunner->calls[ 0 ][ 'command' ][ 4 ] );
		$this->assertSame( [ 1, 3, 4 ], \array_column( $this->decodeLaneMap( $playwrightRunner ), 'laneIndex' ) );
	}

	public function testRunFailsWithoutWaitingWhenEveryLaneHoldsAnotherRunsResources() :void {
		$this->clearBrowserEnvironment();
		\putenv( 'SHIELD_BROWSER_LANE_POOL_SIZE=2' );
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-all-held-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$lanePool = $this->tempLanePool();
		$resourceSweeper = new RecordingDockerResourceSweeper();
		$resourceSweeper->laneRefusals = [ 1 => 'Lane 1 is held.', 2 => 'Lane 2 is held.' ];

		$startedAt = \time();
		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $this->buildSiteManagerMock( 0, 'warm' ), $lanePool, new RecordingLocalSiteRuntimeHostManifestProvider(), new RecordingSourceGeneratedConfigReadiness(), new RecordingSourceAssetBuildReadiness(), $resourceSweeper ) )->run( $projectRoot, [ '--workers=1' ] )
		);

		$this->assertSame( 1, $exitCode );
		$this->assertLessThan( 30, \time() - $startedAt );
		$this->assertSame( [], $playwrightRunner->calls );
		$this->assertSame( [], $resourceSweeper->labelEnvironmentCalls );
		foreach ( [ 1, 2 ] as $laneIndex ) {
			$lease = $lanePool->tryAcquire( \array_diff( [ 1, 2 ], [ $laneIndex ] ), static function () :void {} );
			$this->assertNotNull( $lease );
			$lease->release();
		}
	}

	public function testFullCleanupIsSkippedWhileAnotherRunHoldsALane() :void {
		$this->clearBrowserEnvironment();
		\putenv( 'CI=true' );
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-shared-cleanup-' );
		$lanePool = $this->tempLanePool();
		$resourceSweeper = new RecordingDockerResourceSweeper();
		$otherRunLease = $lanePool->acquire( static function () :void {} );

		try {
			$exitCode = $this->runQuietly(
				fn() :int => ( new BrowserTestLane( new RecordingProcessRunner( [ 0 ] ), $this->buildSiteManagerMock( 1, 'clean' ), $lanePool, new RecordingLocalSiteRuntimeHostManifestProvider(), new RecordingSourceGeneratedConfigReadiness(), new RecordingSourceAssetBuildReadiness(), $resourceSweeper ) )->run( $projectRoot )
			);
		}
		finally {
			$otherRunLease->release();
		}

		$this->assertSame( 0, $exitCode );
		$this->assertCount( 1, $resourceSweeper->cleanupRunResourcesCalls );
		$this->assertFalse( $resourceSweeper->cleanupRunResourcesCalls[ 0 ][ 'full_cleanup' ] );
	}

	public function testRunUsesCleanSingleWorkerCiDefault() :void {
		$this->clearBrowserEnvironment();
		\putenv( 'CI=true' );
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-ci-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$siteManager = $this->buildSiteManagerMock( 1, 'clean' );
		$hostManifestProvider = new RecordingLocalSiteRuntimeHostManifestProvider();
		$generatedConfigReadiness = new RecordingSourceGeneratedConfigReadiness();
		$assetBuildReadiness = new RecordingSourceAssetBuildReadiness();
		$resourceSweeper = new RecordingDockerResourceSweeper();

		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $siteManager, $this->tempLanePool(), $hostManifestProvider, $generatedConfigReadiness, $assetBuildReadiness, $resourceSweeper ) )->run( $projectRoot )
		);

		$this->assertSame( 0, $exitCode );
		$this->assertCount( 1, $resourceSweeper->cleanupRunResourcesCalls );
		$this->assertTrue( $resourceSweeper->cleanupRunResourcesCalls[ 0 ][ 'full_cleanup' ] );
		$this->assertCount( 1, $generatedConfigReadiness->calls );
		$this->assertCount( 1, $assetBuildReadiness->calls );
		$this->assertCount( 1, $hostManifestProvider->calls );
		$this->assertSame( 'full', $hostManifestProvider->calls[ 0 ][ 'mode' ] );
		$this->assertSame( '--workers=1', $playwrightRunner->calls[ 0 ][ 'command' ][ 4 ] );
		$this->assertSame( [ 'SHIELD_BROWSER_LANE_MAP' ], \array_keys( $playwrightRunner->calls[ 0 ][ 'env_overrides' ] ) );
		$this->assertLaneMapIsJsonObject( $playwrightRunner );
		$this->assertCount( 1, $this->decodeLaneMap( $playwrightRunner ) );
	}

	public function testExplicitOptionsAndPlaywrightWorkersBeatEnvironment() :void {
		$this->clearBrowserEnvironment();
		\putenv( 'SHIELD_BROWSER_MODE=clean' );
		\putenv( 'SHIELD_BROWSER_LANE_COUNT=3' );
		\putenv( 'SHIELD_BROWSER_WORKERS=1' );
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-precedence-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$siteManager = $this->buildSiteManagerMock( 2, 'warm' );
		$hostManifestProvider = new RecordingLocalSiteRuntimeHostManifestProvider();
		$generatedConfigReadiness = new RecordingSourceGeneratedConfigReadiness();
		$assetBuildReadiness = new RecordingSourceAssetBuildReadiness();

		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $siteManager, $this->tempLanePool(), $hostManifestProvider, $generatedConfigReadiness, $assetBuildReadiness, new RecordingDockerResourceSweeper() ) )->run(
				$projectRoot,
				[ '--workers=2', '-g', 'flow' ],
				[
					'mode'            => 'warm',
					'lanes'           => '2',
					'runtime_refresh' => 'auto',
				]
			)
		);

		$this->assertSame( 0, $exitCode );
		$this->assertCount( 1, $generatedConfigReadiness->calls );
		$this->assertCount( 1, $assetBuildReadiness->calls );
		$this->assertCount( 1, $hostManifestProvider->calls );
		$this->assertSame( 'auto', $hostManifestProvider->calls[ 0 ][ 'mode' ] );
		$this->assertSame(
			[
				\PHP_BINARY,
				'./bin/run-node-tool.php',
				'playwright',
				'test',
				'--workers=2',
				'-g',
				'flow',
			],
			$playwrightRunner->calls[ 0 ][ 'command' ]
		);
		$this->assertSame( [ 'SHIELD_BROWSER_LANE_MAP' ], \array_keys( $playwrightRunner->calls[ 0 ][ 'env_overrides' ] ) );
		$this->assertLaneMapIsJsonObject( $playwrightRunner );
		$this->assertCount( 2, $this->decodeLaneMap( $playwrightRunner ) );
	}

	public function testRunFailsWhenRequestedWorkersExceedLanes() :void {
		$this->clearBrowserEnvironment();
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-oversubscribe-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$siteManager = $this->buildSiteManagerMock( 0, 'warm' );
		$hostManifestProvider = new RecordingLocalSiteRuntimeHostManifestProvider();
		$generatedConfigReadiness = new RecordingSourceGeneratedConfigReadiness();
		$assetBuildReadiness = new RecordingSourceAssetBuildReadiness();

		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $siteManager, $this->tempLanePool(), $hostManifestProvider, $generatedConfigReadiness, $assetBuildReadiness, new RecordingDockerResourceSweeper() ) )->run(
				$projectRoot,
				[ '--workers=3' ],
				[ 'lanes' => '2' ]
			)
		);

		$this->assertSame( 1, $exitCode );
		$this->assertCount( 0, $generatedConfigReadiness->calls );
		$this->assertCount( 0, $assetBuildReadiness->calls );
		$this->assertCount( 0, $hostManifestProvider->calls );
		$this->assertCount( 0, $playwrightRunner->calls );
	}

	public function testListRunSkipsLanePreparationAndWorkerLaneValidation() :void {
		$this->clearBrowserEnvironment();
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-list-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$siteManager = $this->buildSiteManagerMock( 0, 'warm' );
		$hostManifestProvider = new RecordingLocalSiteRuntimeHostManifestProvider();
		$generatedConfigReadiness = new RecordingSourceGeneratedConfigReadiness();
		$assetBuildReadiness = new RecordingSourceAssetBuildReadiness();

		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $siteManager, $this->tempLanePool(), $hostManifestProvider, $generatedConfigReadiness, $assetBuildReadiness, new RecordingDockerResourceSweeper() ) )->run(
				$projectRoot,
				[ '--workers=3', '--list' ],
				[ 'lanes' => '1' ]
			)
		);

		$this->assertSame( 0, $exitCode );
		$this->assertCount( 0, $generatedConfigReadiness->calls );
		$this->assertCount( 0, $assetBuildReadiness->calls );
		$this->assertCount( 0, $hostManifestProvider->calls );
		$this->assertSame(
			[
				\PHP_BINARY,
				'./bin/run-node-tool.php',
				'playwright',
				'test',
				'--workers=3',
				'--list',
			],
			$playwrightRunner->calls[ 0 ][ 'command' ]
		);
		$laneMap = $this->decodeLaneMap( $playwrightRunner );
		$this->assertCount( 1, $laneMap );
		$this->assertSame( 0, $laneMap[ 0 ][ 'laneIndex' ] );
		$this->assertSame( 'http://127.0.0.1:0', $laneMap[ 0 ][ 'baseUrl' ] );
	}

	public function testCleanModeForcesFullRuntimeRefresh() :void {
		$this->clearBrowserEnvironment();
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-clean-full-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$siteManager = $this->buildSiteManagerMock( 1, 'clean' );
		$hostManifestProvider = new RecordingLocalSiteRuntimeHostManifestProvider();
		$generatedConfigReadiness = new RecordingSourceGeneratedConfigReadiness();
		$assetBuildReadiness = new RecordingSourceAssetBuildReadiness();

		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $siteManager, $this->tempLanePool(), $hostManifestProvider, $generatedConfigReadiness, $assetBuildReadiness, new RecordingDockerResourceSweeper() ) )->run(
				$projectRoot,
				[],
				[
					'mode'            => 'clean',
					'lanes'           => '1',
					'runtime_refresh' => 'auto',
				]
			)
		);

		$this->assertSame( 0, $exitCode );
		$this->assertCount( 1, $generatedConfigReadiness->calls );
		$this->assertCount( 1, $assetBuildReadiness->calls );
		$this->assertCount( 1, $hostManifestProvider->calls );
		$this->assertSame( 'full', $hostManifestProvider->calls[ 0 ][ 'mode' ] );
	}

	public function testInvalidRuntimeRefreshModeFailsClearly() :void {
		$this->clearBrowserEnvironment();
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-invalid-refresh-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$siteManager = $this->buildSiteManagerMock( 0, 'warm' );
		$hostManifestProvider = new RecordingLocalSiteRuntimeHostManifestProvider();
		$generatedConfigReadiness = new RecordingSourceGeneratedConfigReadiness();
		$assetBuildReadiness = new RecordingSourceAssetBuildReadiness();

		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $siteManager, $this->tempLanePool(), $hostManifestProvider, $generatedConfigReadiness, $assetBuildReadiness, new RecordingDockerResourceSweeper() ) )->run(
				$projectRoot,
				[],
				[ 'runtime_refresh' => 'metadata' ]
			)
		);

		$this->assertSame( 1, $exitCode );
		$this->assertCount( 0, $generatedConfigReadiness->calls );
		$this->assertCount( 0, $assetBuildReadiness->calls );
		$this->assertCount( 0, $hostManifestProvider->calls );
		$this->assertCount( 0, $playwrightRunner->calls );
	}

	public function testRunReleasesEveryLeaseWhenLanePreparationFails() :void {
		$this->clearBrowserEnvironment();
		\putenv( 'SHIELD_BROWSER_LANE_WAIT_SECONDS=1' );
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-release-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$lanePool = $this->tempLanePool();
		$siteManager = $this->getMockBuilder( LocalSiteManager::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'prepareBrowserLane' ] )
			->getMock();
		$siteManager->expects( $this->once() )
			->method( 'prepareBrowserLane' )
			->willThrowException( new \RuntimeException( 'prepare failed' ) );
		$generatedConfigReadiness = new RecordingSourceGeneratedConfigReadiness();
		$assetBuildReadiness = new RecordingSourceAssetBuildReadiness();

		$exitCode = $this->runQuietly(
			static fn() :int => ( new BrowserTestLane( $playwrightRunner, $siteManager, $lanePool, new RecordingLocalSiteRuntimeHostManifestProvider(), $generatedConfigReadiness, $assetBuildReadiness, new RecordingDockerResourceSweeper() ) )->run(
				$projectRoot,
				[],
				[ 'lanes' => '2' ]
			)
		);

		$this->assertSame( 1, $exitCode );
		$this->assertCount( 1, $generatedConfigReadiness->calls );
		$this->assertCount( 1, $assetBuildReadiness->calls );
		$this->assertCount( 0, $playwrightRunner->calls );
		$lease = $lanePool->acquire( static function () :void {} );
		$this->assertSame( 1, $lease->laneIndex() );
		$lease->release();
	}

	public function testRunFailsBeforeLanePreparationWhenPlaywrightIsMissing() :void {
		$this->clearBrowserEnvironment();
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-missing-playwright-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$siteManager = $this->getMockBuilder( LocalSiteManager::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'prepareBrowserLane' ] )
			->getMock();
		$siteManager->expects( $this->once() )
			->method( 'prepareBrowserLane' )
			->willThrowException( new \RuntimeException( 'Playwright is not installed' ) );
		$generatedConfigReadiness = new RecordingSourceGeneratedConfigReadiness();
		$assetBuildReadiness = new RecordingSourceAssetBuildReadiness();

		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $siteManager, $this->tempLanePool(), new RecordingLocalSiteRuntimeHostManifestProvider(), $generatedConfigReadiness, $assetBuildReadiness, new RecordingDockerResourceSweeper() ) )->run(
				$projectRoot,
				[],
				[ 'lanes' => '1' ]
			)
		);

		$this->assertSame( 1, $exitCode );
		$this->assertCount( 1, $generatedConfigReadiness->calls );
		$this->assertCount( 1, $assetBuildReadiness->calls );
		$this->assertCount( 0, $playwrightRunner->calls );
	}

	public function testRunFailsBeforeHostManifestWhenAssetBuildFails() :void {
		$this->clearBrowserEnvironment();
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-asset-build-fail-' );
		$playwrightRunner = new RecordingProcessRunner( [ 0 ] );
		$siteManager = $this->buildSiteManagerMock( 0, 'warm' );
		$hostManifestProvider = new RecordingLocalSiteRuntimeHostManifestProvider();
		$generatedConfigReadiness = new RecordingSourceGeneratedConfigReadiness();
		$events = [];
		$assetBuildReadiness = new RecordingSourceAssetBuildReadiness( $events, new \RuntimeException( 'webpack failed' ) );

		$exitCode = $this->runQuietly(
			fn() :int => ( new BrowserTestLane( $playwrightRunner, $siteManager, $this->tempLanePool(), $hostManifestProvider, $generatedConfigReadiness, $assetBuildReadiness, new RecordingDockerResourceSweeper() ) )->run( $projectRoot )
		);

		$this->assertSame( 1, $exitCode );
		$this->assertCount( 1, $generatedConfigReadiness->calls );
		$this->assertCount( 1, $assetBuildReadiness->calls );
		$this->assertCount( 0, $hostManifestProvider->calls );
		$this->assertCount( 0, $playwrightRunner->calls );
	}

	public function testConsumerGetsItsLanesWhileTheyStayLeasedAndItsFailureStillCleansUp() :void {
		$this->clearBrowserEnvironment();
		\putenv( 'SHIELD_BROWSER_LANE_POOL_SIZE=2' );
		$projectRoot = $this->createTrackedTempDir( 'shield-browser-lane-consumer-' );
		$shieldPlaywrightRunner = new RecordingProcessRunner();
		$lanePool = $this->tempLanePool();
		$resourceSweeper = new RecordingDockerResourceSweeper();
		$lane = new BrowserTestLane( $shieldPlaywrightRunner, $this->buildSiteManagerMock( 1, 'warm', false ), $lanePool, new RecordingLocalSiteRuntimeHostManifestProvider(), new RecordingSourceGeneratedConfigReadiness(), new RecordingSourceAssetBuildReadiness(), $resourceSweeper );
		$seenLaneMap = null;
		$laneFreeDuringConsumer = null;

		$consumer = static function ( array $laneMap ) use ( &$seenLaneMap, &$laneFreeDuringConsumer, $lanePool ) :int {
			$seenLaneMap = $laneMap;
			$other = $lanePool->tryAcquire();
			$laneFreeDuringConsumer = $other === null ? null : $other->laneIndex();
			if ( $other !== null ) {
				$other->release();
			}
			throw new \RuntimeException( 'consumer failed' );
		};

		$exitCode = $this->runQuietly(
			static fn() :int => $lane->runWithConsumer( $projectRoot, $consumer, [ 'lanes' => '1' ] )
		);

		$this->assertSame( 1, $exitCode );
		$this->assertCount( 1, $seenLaneMap );
		$this->assertSame( 1, $seenLaneMap[ 0 ][ 'laneIndex' ] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{48}$/', $seenLaneMap[ 0 ][ 'fixtureToken' ] );
		$this->assertSame( 2, $laneFreeDuringConsumer );
		$this->assertCount( 0, $shieldPlaywrightRunner->calls );
		$this->assertCount( 1, $resourceSweeper->cleanupRunResourcesCalls );
		$lease = $lanePool->acquire( static function () :void {} );
		$this->assertSame( 1, $lease->laneIndex() );
		$lease->release();
	}

	/**
	 * @return LocalSiteManager&MockObject
	 */
	private function buildSiteManagerMock( int $prepareCalls, string $expectedMode, bool $requirePlaywright = true ) :LocalSiteManager {
		$siteManager = $this->getMockBuilder( LocalSiteManager::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'prepareBrowserLane' ] )
			->getMock();
		$siteManager->expects( $this->exactly( $prepareCalls ) )
			->method( 'prepareBrowserLane' )
			->with(
				$this->isType( 'string' ),
				$expectedMode,
				$requirePlaywright,
				$this->callback( static fn( string $token ) :bool => \preg_match( '/^[a-f0-9]{48}$/', $token ) === 1 ),
				$this->isType( 'callable' ),
				$this->isType( 'array' ),
				$this->isType( 'array' )
			)
			->willReturn( 0 );

		return $siteManager;
	}

	private function tempLanePool() :BrowserTestLanePool {
		return new BrowserTestLanePool( $this->createTrackedTempDir( 'shield-browser-lane-locks-' ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function decodeLaneMap( RecordingProcessRunner $playwrightRunner ) :array {
		$decoded = \json_decode( $this->laneMapJson( $playwrightRunner ), true );
		$this->assertIsArray( $decoded );
		return $decoded;
	}

	private function assertLaneMapIsJsonObject( RecordingProcessRunner $playwrightRunner ) :void {
		$this->assertInstanceOf( \stdClass::class, \json_decode( $this->laneMapJson( $playwrightRunner ) ) );
	}

	private function laneMapJson( RecordingProcessRunner $playwrightRunner ) :string {
		$encoded = $playwrightRunner->calls[ 0 ][ 'env_overrides' ][ 'SHIELD_BROWSER_LANE_MAP' ] ?? '';
		$this->assertIsString( $encoded );
		return $encoded;
	}

	private function clearBrowserEnvironment() :void {
		foreach ( [
			'CI',
			'SHIELD_BROWSER_LANE_COUNT',
			'SHIELD_BROWSER_LANE_POOL_SIZE',
			'SHIELD_BROWSER_MODE',
			'SHIELD_BROWSER_WORKERS',
		] as $name ) {
			\putenv( $name );
		}
	}

	/**
	 * @param callable():int $callback
	 */
	private function runQuietly( callable $callback ) :int {
		\ob_start();
		try {
			return $callback();
		}
		finally {
			\ob_end_clean();
		}
	}
}
