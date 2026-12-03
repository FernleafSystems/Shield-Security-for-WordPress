<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\ActionsQueueScanStateBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ActionsQueueScanAssetCardsBuilder,
	ScansResultsRailTabAvailability
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Counts;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState,
	UnitTestControllerFactory,
	UnitTestPluginUrls,
	UnitTestScansAfsComponent,
	UnitTestScansComponent
};
use FernleafSystems\Wordpress\Services\Core\General;

class ActionsQueueScanStateBuilderTest extends BaseUnitTest {

	private array $servicesSnapshot = [];

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
		Functions\when( '_n' )->alias(
			static fn( string $single, string $plural, int $count, ...$unused ) :string => $count === 1 ? $single : $plural
		);
		UnitTestControllerFactory::install( new UnitTestPluginUrls() );
		$this->servicesSnapshot = ServicesState::snapshot();
	}

	protected function tearDown() :void {
		ServicesState::restore( $this->servicesSnapshot );
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_build_counts_each_plugin_with_changed_files_once() :void {
		$builder = new ActionsQueueScanStateBuilder();
		$this->setPrivateProperty( $builder, 'tabAvailability', $this->newAvailabilityForTabs( 'plugins' ) );
		$assetBuilder = $this->newScanAssetCardsBuilderStub( [
			'plugin' => [
				$this->assetSummary( 'plugin-a/plugin-a.php', 2 ),
				$this->assetSummary( 'plugin-b/plugin-b.php' ),
				$this->assetSummary( 'plugin-c/plugin-c.php', 5 ),
				$this->assetSummary( 'plugin-d/plugin-d.php' ),
			],
		] );
		$this->setPrivateProperty( $builder, 'scanAssetCardsBuilder', $assetBuilder );

		$rows = $builder->build()[ 'rows' ];

		$this->assertSame( [ 'plugin_files' ], \array_column( $rows, 'key' ) );
		$this->assertSame( 4, $rows[ 0 ][ 'count' ] );
		$this->assertSame( 'critical', $rows[ 0 ][ 'severity' ] );
		$this->assertSame( [ 'plugin' ], $assetBuilder->buildSummaryCalls );
	}

	public function test_build_counts_each_theme_with_changed_files_once() :void {
		$builder = new ActionsQueueScanStateBuilder();
		$this->setPrivateProperty( $builder, 'tabAvailability', $this->newAvailabilityForTabs( 'themes' ) );
		$this->setPrivateProperty( $builder, 'scanAssetCardsBuilder', $this->newScanAssetCardsBuilderStub( [
			'theme' => [
				$this->assetSummary( 'theme-a', 3, 'theme' ),
				$this->assetSummary( 'theme-b', 1, 'theme' ),
			],
		] ) );

		$rows = $builder->build()[ 'rows' ];

		$this->assertSame( [ 'theme_files' ], \array_column( $rows, 'key' ) );
		$this->assertSame( 2, $rows[ 0 ][ 'count' ] );
	}

	public function test_build_treats_fully_ignored_plugins_as_clean_when_no_active_results() :void {
		$builder = new ActionsQueueScanStateBuilder();
		$this->setPrivateProperty( $builder, 'tabAvailability', $this->newAvailabilityForTabs( 'plugins' ) );
		$this->setPrivateProperty( $builder, 'scanAssetCardsBuilder', $this->newScanAssetCardsBuilderStub() );

		$this->assertCleanRows( [ 'plugin_files' ], $builder->build()[ 'rows' ] );
	}

	public function test_build_treats_fully_ignored_themes_as_clean_when_no_active_results() :void {
		$builder = new ActionsQueueScanStateBuilder();
		$this->setPrivateProperty( $builder, 'tabAvailability', $this->newAvailabilityForTabs( 'themes' ) );
		$this->setPrivateProperty( $builder, 'scanAssetCardsBuilder', $this->newScanAssetCardsBuilderStub( [
			'theme' => [],
		] ) );

		$this->assertCleanRows( [ 'theme_files' ], $builder->build()[ 'rows' ] );
	}

	public function test_build_treats_ignored_wordpress_results_as_clean_when_no_active_results() :void {
		$this->installCoreScanned();
		$this->installWpVersion( '6.8.1' );

		$builder = new ActionsQueueScanStateBuilder();
		$this->setPrivateProperty( $builder, 'displayCounts', $this->newCountsStub( [ 'countWPFiles' => 0 ] ) );
		$this->setPrivateProperty( $builder, 'tabAvailability', $this->newAvailabilityForTabs( 'wordpress' ) );

		$this->assertCleanRows( [ 'wp_files' ], $builder->build()[ 'rows' ] );
	}

	/**
	 * A kind that isn't in the plan or is switched off has no row; every other kind has one.
	 */
	public function test_build_has_a_row_for_each_available_kind_only() :void {
		$this->installCoreScanned();
		$this->installWpVersion( '6.8.1' );

		$builder = new ActionsQueueScanStateBuilder();
		$this->setPrivateProperty( $builder, 'displayCounts', $this->newCountsStub( [
			'countWPFiles'                  => 0,
			'countMalware'                  => 0,
			'countDistinctVulnerableAssets' => 0,
			'countDistinctAbandonedAssets'  => 0,
		] ) );
		$this->setPrivateProperty( $builder, 'tabAvailability', $this->newAvailabilityForTabs( 'wordpress', 'abandoned' ) );

		$this->assertCleanRows( [ 'wp_files', 'abandoned' ], $builder->build()[ 'rows' ] );
	}

	public function test_build_counts_changed_wordpress_core_files_as_one() :void {
		$this->installCoreScanned();
		$this->installWpVersion( '6.8.1' );

		$builder = new ActionsQueueScanStateBuilder();
		$this->setPrivateProperty( $builder, 'displayCounts', $this->newCountsStub( [ 'countWPFiles' => 40 ] ) );
		$this->setPrivateProperty( $builder, 'tabAvailability', $this->newAvailabilityForTabs( 'wordpress' ) );

		$rows = $builder->build()[ 'rows' ];

		$this->assertSame( [ 'wp_files' ], \array_column( $rows, 'key' ) );
		$this->assertSame( 1, $rows[ 0 ][ 'count' ] );
		$this->assertSame( 'critical', $rows[ 0 ][ 'severity' ] );
		$this->assertStringContainsString( '40', $rows[ 0 ][ 'text' ] );
	}

	public function test_build_treats_ignored_malware_results_as_clean_when_no_active_results() :void {
		$builder = new ActionsQueueScanStateBuilder();
		$this->setPrivateProperty( $builder, 'displayCounts', $this->newCountsStub( [ 'countMalware' => 0 ] ) );
		$this->setPrivateProperty( $builder, 'tabAvailability', $this->newAvailabilityForTabs( 'malware' ) );

		$this->assertCleanRows( [ 'malware' ], $builder->build()[ 'rows' ] );
	}

	public function test_build_counts_each_malware_result() :void {
		$builder = new ActionsQueueScanStateBuilder();
		$this->setPrivateProperty( $builder, 'displayCounts', $this->newCountsStub( [ 'countMalware' => 3 ] ) );
		$this->setPrivateProperty( $builder, 'tabAvailability', $this->newAvailabilityForTabs( 'malware' ) );

		$rows = $builder->build()[ 'rows' ];

		$this->assertSame( [ 'malware' ], \array_column( $rows, 'key' ) );
		$this->assertSame( 3, $rows[ 0 ][ 'count' ] );
		$this->assertSame( 'critical', $rows[ 0 ][ 'severity' ] );
	}

	public function test_build_counts_abandoned_assets_apart_from_vulnerable_ones() :void {
		$builder = new ActionsQueueScanStateBuilder();
		$this->setPrivateProperty( $builder, 'displayCounts', $this->newCountsStub( [
			'countDistinctVulnerableAssets' => 0,
			'countDistinctAbandonedAssets'  => 2,
		] ) );
		$this->setPrivateProperty( $builder, 'tabAvailability', $this->newAvailabilityForTabs( 'vulnerabilities', 'abandoned' ) );

		$rows = $builder->build()[ 'rows' ];

		$this->assertSame( [ 'vulnerable_assets', 'abandoned' ], \array_column( $rows, 'key' ) );
		$this->assertSame( [ 0, 2 ], \array_column( $rows, 'count' ) );
		$this->assertSame( [ 'good', 'critical' ], \array_column( $rows, 'severity' ) );
		$this->assertSame( [ 'clean', 'needs_attention' ], \array_column( $rows, 'state' ) );
	}

	public function test_build_counts_an_asset_both_vulnerable_and_abandoned_in_each_row() :void {
		$builder = new ActionsQueueScanStateBuilder();
		$this->setPrivateProperty( $builder, 'displayCounts', $this->newCountsStub( [
			'countDistinctVulnerableAssets' => 1,
			'countDistinctAbandonedAssets'  => 1,
		] ) );
		$this->setPrivateProperty( $builder, 'tabAvailability', $this->newAvailabilityForTabs( 'vulnerabilities', 'abandoned' ) );

		$rows = $builder->build()[ 'rows' ];

		$this->assertSame( [ 'vulnerable_assets', 'abandoned' ], \array_column( $rows, 'key' ) );
		$this->assertSame( [ 1, 1 ], \array_column( $rows, 'count' ) );
		$this->assertSame( [ 'critical', 'critical' ], \array_column( $rows, 'severity' ) );
	}

	public function test_build_surfaces_healthy_file_locker_row() :void {
		$rows = $this->newFileLockerStateBuilder( 0, 0 )->build()[ 'rows' ];

		$this->assertCleanRows( [ 'file_locker' ], $rows );
	}

	public function test_build_surfaces_pending_file_locker_row_as_waiting_without_counting_it() :void {
		$rows = $this->newFileLockerStateBuilder( 0, 2 )->build()[ 'rows' ];

		$this->assertSame( [ 'file_locker' ], \array_column( $rows, 'key' ) );
		$this->assertSame( 0, $rows[ 0 ][ 'count' ] );
		$this->assertSame( 'good', $rows[ 0 ][ 'severity' ] );
		$this->assertSame( 'waiting', $rows[ 0 ][ 'state' ] );
	}

	public function test_build_counts_each_changed_locked_file() :void {
		$rows = $this->newFileLockerStateBuilder( 2, 0 )->build()[ 'rows' ];

		$this->assertSame( [ 'file_locker' ], \array_column( $rows, 'key' ) );
		$this->assertSame( 2, $rows[ 0 ][ 'count' ] );
		$this->assertSame( 'critical', $rows[ 0 ][ 'severity' ] );
		$this->assertSame( 'needs_attention', $rows[ 0 ][ 'state' ] );
	}

	private function installCoreScanned() :void {
		UnitTestControllerFactory::install( new UnitTestPluginUrls(), null, (object)[
			'comps' => (object)[
				'scans' => new UnitTestScansComponent( new UnitTestScansAfsComponent( false, true ) ),
			],
		] );
	}

	/**
	 * @param list<string> $keys
	 */
	private function assertCleanRows( array $keys, array $rows ) :void {
		$this->assertSame( $keys, \array_column( $rows, 'key' ) );
		foreach ( $rows as $row ) {
			$this->assertSame( 0, $row[ 'count' ] );
			$this->assertSame( 'good', $row[ 'severity' ] );
			$this->assertSame( 'clean', $row[ 'state' ] );
		}
	}

	/**
	 * @param array<string,int> $returns
	 */
	private function newCountsStub( array $returns ) :Counts {
		$counts = $this->getMockBuilder( Counts::class )
					   ->disableOriginalConstructor()
					   ->onlyMethods( \array_keys( $returns ) )
					   ->getMock();
		foreach ( $returns as $method => $value ) {
			$counts->method( $method )->willReturn( $value );
		}
		return $counts;
	}

	private function setPrivateProperty( object $subject, string $property, $value ) :void {
		$reflection = new \ReflectionObject( $subject );
		while ( !$reflection->hasProperty( $property ) && $reflection->getParentClass() !== false ) {
			$reflection = $reflection->getParentClass();
		}

		$propertyReflection = $reflection->getProperty( $property );
		$propertyReflection->setAccessible( true );
		$propertyReflection->setValue( $subject, $value );
	}

	private function newScanAssetCardsBuilderStub( array $activeSummaries = [] ) :ActionsQueueScanAssetCardsBuilder {
		if ( !isset( $activeSummaries[ 'plugin' ] ) && !isset( $activeSummaries[ 'theme' ] ) ) {
			$activeSummaries = [
				'plugin' => $activeSummaries,
			];
		}

		return new class( $activeSummaries ) extends ActionsQueueScanAssetCardsBuilder {
			/** @var array<string,array> */
			private $activeSummaries;

			public array $buildSummaryCalls = [];

			public function __construct( array $activeSummaries ) {
				$this->activeSummaries = $activeSummaries;
			}

			public function buildSummaryRecords( string $assetType, array $resultsDisplayOptions = [] ) :array {
				$this->buildSummaryCalls[] = $assetType;
				return $this->activeSummaries[ $assetType ] ?? [];
			}
		};
	}

	private function assetSummary( string $key, int $count = 1, string $assetType = 'plugin' ) :array {
		return [
			'key'          => $key,
			'status'       => 'warning',
			'icon_class'   => $assetType === 'plugin' ? 'bi bi-plug-fill' : 'bi bi-palette-fill',
			'title'        => $key,
			'stat_text'    => 'needs review',
			'meta_text'    => $key,
			'count_badge'  => $count,
			'subject_type' => $assetType,
			'subject_id'   => $key,
			'has_update'   => false,
		];
	}

	public function test_build_lists_critical_files_left_unlocked_for_review() :void {
		$state = $this->newFileLockerStateBuilder( 0, 0, [ 'not_locked_count' => 3, 'message' => 'unlocked-sentinel' ] )->build();

		$this->assertSame( [ 'file_locker', 'file_locker_unlocked' ], \array_column( $state[ 'rows' ], 'key' ) );
		$this->assertSame( 3, $state[ 'rows' ][ 1 ][ 'count' ] );
		$this->assertSame( 'warning', $state[ 'rows' ][ 1 ][ 'severity' ] );
		$this->assertSame( 'needs_attention', $state[ 'rows' ][ 1 ][ 'state' ] );
		$this->assertSame( 'unlocked-sentinel', $state[ 'rows' ][ 1 ][ 'text' ] );
	}

	public function test_build_leaves_unlocked_files_out_while_locked_files_have_changed() :void {
		$state = $this->newFileLockerStateBuilder( 2, 0, [ 'not_locked_count' => 3, 'message' => 'unlocked-sentinel' ] )->build();

		$this->assertSame( [ 'file_locker' ], \array_column( $state[ 'rows' ], 'key' ) );
	}

	private function newFileLockerStateBuilder( int $problemCount, int $pendingCount, ?array $unlocked = null ) :ActionsQueueScanStateBuilder {
		$builder = new class( $problemCount, $pendingCount ) extends ActionsQueueScanStateBuilder {
			private int $problemCount;
			private int $pendingCount;

			public function __construct( int $problemCount, int $pendingCount ) {
				$this->problemCount = $problemCount;
				$this->pendingCount = $pendingCount;
			}

			protected function getProblemFileLockerCount() :int {
				return $this->problemCount;
			}

			protected function getPendingFileLockerCount() :int {
				return $this->pendingCount;
			}
		};
		$availability = $this->newAvailabilityForTabs( 'file_locker' );
		$availability->unlocked = $unlocked;
		$this->setPrivateProperty( $builder, 'tabAvailability', $availability );

		return $builder;
	}

	private function newAvailabilityForTabs( string ...$availableTabKeys ) :ScansResultsRailTabAvailability {
		return new class( $availableTabKeys ) extends ScansResultsRailTabAvailability {
			/** @var list<string> */
			private array $availableTabKeys;

			public ?array $unlocked = null;

			/**
			 * @param list<string> $availableTabKeys
			 */
			public function __construct( array $availableTabKeys ) {
				$this->availableTabKeys = $availableTabKeys;
			}

			public function fileLockerReviewState() :?array {
				return $this->unlocked;
			}

			public function build( string $tabKey ) :array {
				return \in_array( $tabKey, $this->availableTabKeys, true )
					? [
						'is_available'          => true,
						'show_in_actions_queue' => true,
						'disabled_message'      => '',
						'disabled_status'       => 'neutral',
					]
					: [
						'is_available'          => false,
						'show_in_actions_queue' => false,
						'disabled_message'      => '',
						'disabled_status'       => 'neutral',
					];
			}
		};
	}

	private function installWpVersion( string $version ) :void {
		ServicesState::mergeItems( [
			'service_wpgeneral' => new class( $version ) extends General {
				private string $version;

				public function __construct( string $version ) {
					$this->version = $version;
				}

				public function getVersion( $ignoreClassicpress = false ) {
					return $this->version;
				}
			},
		] );
	}
}
