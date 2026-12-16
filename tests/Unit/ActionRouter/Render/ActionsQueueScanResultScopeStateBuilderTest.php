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

		$notice = $builder->buildNoticeForActionScope( 'plugin', 'akismet/akismet.php', ( new ScanResultsDisplayOptions() )->activeOnly() );

		$this->assertSame( [ ( new ScanResultsDisplayOptions() )->ignoredOnly() ], $calls->displayOptions );
		$this->assertSame( ActionsQueueScanResultScopeStateBuilder::MODE_HIDDEN_IGNORED, $notice[ 'mode' ] );
		$this->assertSame( 2, $notice[ 'ignored_count' ] );
	}

	public function test_ignored_only_notice_shows_ignored_results() :void {
		[ $builder, $calls ] = $this->newBuilder();

		$notice = $builder->buildNoticeForActionScope( 'plugin', 'akismet/akismet.php', ( new ScanResultsDisplayOptions() )->ignoredOnly() );

		$this->assertSame( [ ( new ScanResultsDisplayOptions() )->ignoredOnly() ], $calls->displayOptions );
		$this->assertSame( ActionsQueueScanResultScopeStateBuilder::MODE_SHOWING_IGNORED, $notice[ 'mode' ] );
	}

	public function test_notice_distinguishes_including_ignored_results() :void {
		[ $builder, $calls ] = $this->newBuilder();

		$notice = $builder->buildNoticeForActionScope( 'plugin', 'akismet/akismet.php', [ 'include_ignored' => true ] );

		$this->assertSame( [ ( new ScanResultsDisplayOptions() )->ignoredOnly() ], $calls->displayOptions );
		$this->assertSame( ActionsQueueScanResultScopeStateBuilder::MODE_INCLUDING_IGNORED, $notice[ 'mode' ] );
	}

	public function test_malware_notice_tracks_visibility_without_changing_active_counts() :void {
		[ $builder ] = $this->newBuilder( 3, 0, 7 );

		$hidden = $builder->buildNoticeForActionScope( 'malware', 'malware', null );
		$shown = $builder->buildNoticeForActionScope( 'malware', 'malware', [ 'include_predicted_clean' => true ] );

		$counts = $builder->buildCountsForActionScope( 'malware', 'malware' );
		$this->assertSame( 3, $counts[ 'active_count' ] );
		$this->assertSame( 4, $counts[ 'predicted_clean_count' ] );
		$this->assertSame( $builder->predictionSummary( 4, false ), $hidden[ 'predicted_clean_text' ] );
		$this->assertSame( $builder->predictionToggleLabel( false ), $hidden[ 'predicted_clean_toggle' ] );
		$this->assertSame( $builder->predictionSummary( 4, true ), $shown[ 'predicted_clean_text' ] );
		$this->assertSame( $builder->predictionToggleLabel( true ), $shown[ 'predicted_clean_toggle' ] );
	}

	public function test_repaired_and_deleted_filters_need_no_extra_notice_count() :void {
		[ $builder, $calls ] = $this->newBuilder();
		$builder->buildNoticeForActionScope( 'plugin', 'akismet/akismet.php', [
			'include_repaired' => true,
			'include_deleted'  => true,
		] );

		$this->assertCount( 1, $calls->displayOptions );
	}

	public function test_ignored_malware_notice_skips_prediction_counts() :void {
		[ $builder, $calls ] = $this->newBuilder();
		$options = ( new ScanResultsDisplayOptions() )->ignoredOnly();
		$notice = $builder->buildNoticeForActionScope( 'malware', 'malware', $options );
		$this->assertSame( [ $options ], $calls->displayOptions );
		$this->assertSame( '', $notice[ 'predicted_clean_text' ] );
	}

	public function test_notice_stays_hidden_when_scope_has_no_ignored_results() :void {
		[ $builder ] = $this->newBuilder( 3, 0 );

		$notice = $builder->buildNoticeForActionScope( 'plugin', 'akismet/akismet.php', ( new ScanResultsDisplayOptions() )->activeOnly() );

		$this->assertSame( ActionsQueueScanResultScopeStateBuilder::MODE_NONE, $notice[ 'mode' ] );
		$this->assertFalse( $notice[ 'is_visible' ] );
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
