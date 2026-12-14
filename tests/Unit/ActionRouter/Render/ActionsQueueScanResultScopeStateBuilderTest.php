<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ActionsQueueScanResultScopeStateBuilder,
	ScanResultsDisplayOptions
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\RetrieveCount;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class ActionsQueueScanResultScopeStateBuilderTest extends BaseUnitTest {

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_sql' )->returnArg();
		Functions\when( '_n' )->alias(
			static fn( string $single, string $plural, int $count, ...$unused ) :string => $count === 1 ? $single : $plural
		);
		Functions\when( 'number_format_i18n' )->alias( static fn( int $number ) :string => (string)$number );
	}

	public function test_active_only_notice_reports_hidden_ignored_results() :void {
		[ $builder, $calls ] = $this->newBuilder();

		$state = $builder->buildForActionScope( 'plugin', 'akismet/akismet.php', ( new ScanResultsDisplayOptions() )->activeOnly(), true );

		$this->assertSame( 2, \count( $calls->displayOptions ) );
		$this->assertSame( ActionsQueueScanResultScopeStateBuilder::MODE_HIDDEN_IGNORED, $state[ 'display_notice' ][ 'mode' ] );
		$this->assertSame( 2, $state[ 'display_notice' ][ 'ignored_count' ] );
	}

	public function test_ignored_only_notice_shows_ignored_results() :void {
		[ $builder, $calls ] = $this->newBuilder();

		$state = $builder->buildForActionScope( 'plugin', 'akismet/akismet.php', ( new ScanResultsDisplayOptions() )->ignoredOnly(), true );

		$this->assertSame( 2, \count( $calls->displayOptions ) );
		$this->assertSame( ActionsQueueScanResultScopeStateBuilder::MODE_SHOWING_IGNORED, $state[ 'display_notice' ][ 'mode' ] );
	}

	public function test_notice_distinguishes_including_ignored_results() :void {
		[ $builder, $calls ] = $this->newBuilder();

		$state = $builder->buildForActionScope( 'plugin', 'akismet/akismet.php', [ 'include_ignored' => true ], true );

		$this->assertSame( 2, \count( $calls->displayOptions ) );
		$this->assertSame( ActionsQueueScanResultScopeStateBuilder::MODE_INCLUDING_IGNORED, $state[ 'display_notice' ][ 'mode' ] );
	}

	public function test_malware_notice_tracks_visibility_without_changing_active_counts() :void {
		[ $builder ] = $this->newBuilder( 3, 0, 7 );

		$hidden = $builder->buildForActionScope( 'malware', 'malware', null, true );
		$shown = $builder->buildForActionScope( 'malware', 'malware', [ 'include_predicted_clean' => true ], true );

		$this->assertSame( 3, $hidden[ 'active_count' ] );
		$this->assertSame( 3, $shown[ 'active_count' ] );
		$this->assertSame( $builder->predictionSummary( 4, false ), $hidden[ 'display_notice' ][ 'predicted_clean_text' ] );
		$this->assertSame( $builder->predictionToggleLabel( false ), $hidden[ 'display_notice' ][ 'predicted_clean_toggle' ] );
		$this->assertSame( $builder->predictionSummary( 4, true ), $shown[ 'display_notice' ][ 'predicted_clean_text' ] );
		$this->assertSame( $builder->predictionToggleLabel( true ), $shown[ 'display_notice' ][ 'predicted_clean_toggle' ] );
	}

	public function test_repaired_and_deleted_filters_need_no_extra_notice_count() :void {
		[ $builder, $calls ] = $this->newBuilder();
		$builder->buildForActionScope( 'plugin', 'akismet/akismet.php', [
			'include_repaired' => true,
			'include_deleted'  => true,
		], true );

		$this->assertCount( 2, $calls->displayOptions );
	}

	public function test_notice_stays_hidden_without_display_notice_flag() :void {
		[ $builder ] = $this->newBuilder();

		$state = $builder->buildForActionScope( 'plugin', 'akismet/akismet.php', ( new ScanResultsDisplayOptions() )->activeOnly(), false );

		$this->assertSame( ActionsQueueScanResultScopeStateBuilder::MODE_NONE, $state[ 'display_notice' ][ 'mode' ] );
		$this->assertFalse( $state[ 'display_notice' ][ 'is_visible' ] );
		$this->assertSame( 0, $state[ 'display_notice' ][ 'ignored_count' ] );
	}

	public function test_notice_stays_hidden_when_scope_has_no_ignored_results() :void {
		[ $builder ] = $this->newBuilder( 3, 0 );

		$state = $builder->buildForActionScope( 'plugin', 'akismet/akismet.php', ( new ScanResultsDisplayOptions() )->activeOnly(), true );

		$this->assertSame( ActionsQueueScanResultScopeStateBuilder::MODE_NONE, $state[ 'display_notice' ][ 'mode' ] );
		$this->assertFalse( $state[ 'display_notice' ][ 'is_visible' ] );
	}

	private function newBuilder( int $activeCount = 3, int $ignoredCount = 2, int $customCount = 7 ) :array {
		$calls = (object)[
			'displayOptions' => [],
		];

		$builder = new class( $calls, $activeCount, $ignoredCount, $customCount ) extends ActionsQueueScanResultScopeStateBuilder {
			private \stdClass $calls;
			private int $activeCount;
			private int $ignoredCount;
			private int $customCount;

			public function __construct( \stdClass $calls, int $activeCount, int $ignoredCount, int $customCount ) {
				parent::__construct();
				$this->calls = $calls;
				$this->activeCount = $activeCount;
				$this->ignoredCount = $ignoredCount;
				$this->customCount = $customCount;
			}

			protected function buildCounterForScope( array $query ) :RetrieveCount {
				return new class( $this->calls, $this->activeCount, $this->ignoredCount, $this->customCount ) extends RetrieveCount {
					private \stdClass $calls;
					private int $activeCount;
					private int $ignoredCount;
					private int $customCount;

					public function __construct( \stdClass $calls, int $activeCount, int $ignoredCount, int $customCount ) {
						$this->calls = $calls;
						$this->activeCount = $activeCount;
						$this->ignoredCount = $ignoredCount;
						$this->customCount = $customCount;
					}

					public function countForResultsDisplay( array $options = [] ) :int {
						$this->calls->displayOptions[] = $options;
						$displayOptions = new ScanResultsDisplayOptions();

						if ( $options === $displayOptions->activeOnly() ) {
							return $this->activeCount;
						}

						if ( $options === $displayOptions->ignoredOnly() ) {
							return $this->ignoredCount;
						}

						return $this->customCount;
					}
				};
			}
		};

		return [ $builder, $calls ];
	}
}
