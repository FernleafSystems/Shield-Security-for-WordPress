<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Components\CompCons;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\{
	BuildAttentionItems,
	BuildLatestCompletedScanTimestamps,
	BuildOverview,
	BuildRecentActivity,
	BuildScanFindings,
	BuildScanRuntime,
	StatusChanges
};
use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\ActionsQueueScanStateBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQueryCon;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	UnitTestControllerFactory
};

class SiteQueryConTest extends BaseUnitTest {

	/**
	 * @var array<string,mixed>
	 */
	private array $transients = [];

	private SiteQueryConStatusChangesDouble $changes;

	protected function setUp() :void {
		parent::setUp();
		UnitTestControllerFactory::install( null, null, (object)[
			'cfg' => (object)[
				'properties' => [
					'slug_parent' => 'shield',
					'slug_plugin' => 'security',
				],
			],
		] );
		$this->transients = [];
		$this->changes = new SiteQueryConStatusChangesDouble();
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias( function ( string $key, $value ) :bool {
			$this->transients[ $key ] = $value;
			return true;
		} );
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_a_status_is_kept_for_later_requests_until_something_it_is_worked_out_from_changes() :void {
		$this->request()->attention();

		$later = $this->request();
		$later->attention();
		$this->assertSame( 0, $later->calls[ 'attention' ] );

		$later->statusChanged();
		$later->attention();
		$this->assertSame( 1, $later->calls[ 'attention' ] );
	}

	public function test_a_kept_status_is_used_for_two_minutes_at_most() :void {
		$first = $this->request();
		$first->time = 10*SiteQueryCon::STATUS_KEPT_FOR;
		$first->attention();

		$sameWindow = $this->request();
		$sameWindow->time = 11*SiteQueryCon::STATUS_KEPT_FOR - 1;
		$sameWindow->attention();
		$this->assertSame( 0, $sameWindow->calls[ 'attention' ] );

		$nextWindow = $this->request();
		$nextWindow->time = 11*SiteQueryCon::STATUS_KEPT_FOR;
		$nextWindow->attention();
		$this->assertSame( 1, $nextWindow->calls[ 'attention' ] );
	}

	/**
	 * Another admin's language, for one.
	 */
	public function test_a_request_that_would_show_it_differently_works_it_out_for_itself() :void {
		$this->request()->attention();

		$other = $this->request();
		$other->context = [ 'fr_FR' ];
		$other->attention();
		$this->assertSame( 1, $other->calls[ 'attention' ] );
	}

	public function test_the_actions_queue_works_it_out_afresh_and_keeps_it_for_everywhere_else() :void {
		$elsewhere = $this->request();
		$elsewhere->stamp = 1;
		$elsewhere->attention();

		$queue = $this->request();
		$queue->stamp = 2;
		$queue->isActionsQueue = true;
		$this->assertSame( 2, $queue->attention()[ 'generated_at' ] );

		// The queue's refresh asks for it afresh, even after something on its request has read it.
		$refresh = $this->request();
		$refresh->stamp = 3;
		$refresh->attention();
		$refresh->requireFreshStatus();
		$this->assertSame( 3, $refresh->attention()[ 'generated_at' ] );
		$this->assertSame( 1, $refresh->calls[ 'attention' ] );

		$later = $this->request();
		$this->assertSame( 3, $later->attention()[ 'generated_at' ] );
		$this->assertSame( 0, $later->calls[ 'attention' ] );
	}

	/**
	 * Another request recording a finding while this one counts them, say. What this request worked out may be from
	 * before that, so only this request uses it.
	 */
	public function test_a_status_that_something_changed_under_while_it_was_worked_out_is_not_kept() :void {
		$first = $this->request();
		$first->stamp = 1;
		$first->duringAttentionBuild = static function ( SiteQueryCon $request ) :void {
			$request->statusChanged();
		};
		$this->assertSame( 1, $first->attention()[ 'generated_at' ] );

		$next = $this->request();
		$next->stamp = 2;
		$next->attention();
		$this->assertSame( 1, $next->calls[ 'attention' ] );

		$later = $this->request();
		$this->assertSame( 2, $later->attention()[ 'generated_at' ] );
		$this->assertSame( 0, $later->calls[ 'attention' ] );
	}

	/**
	 * The admin bar reads the scan findings on every admin page, and only a scan or acting on its results changes
	 * them, both of which mark a change.
	 */
	public function test_scan_findings_are_kept_longer_than_the_rest_of_the_status() :void {
		$first = $this->request();
		$first->time = 10*SiteQueryCon::SCAN_STATE_KEPT_FOR;
		$first->scanState();
		$this->assertSame( 1, $first->calls[ 'scanState' ] );

		$nextStatusWindow = $this->request();
		$nextStatusWindow->time = 10*SiteQueryCon::SCAN_STATE_KEPT_FOR + SiteQueryCon::STATUS_KEPT_FOR;
		$nextStatusWindow->scanState();
		$nextStatusWindow->attention();
		$this->assertSame( 0, $nextStatusWindow->calls[ 'scanState' ] );
		$this->assertSame( 1, $nextStatusWindow->calls[ 'attention' ] );

		$nextScanWindow = $this->request();
		$nextScanWindow->time = 11*SiteQueryCon::SCAN_STATE_KEPT_FOR;
		$nextScanWindow->scanState();
		$this->assertSame( 1, $nextScanWindow->calls[ 'scanState' ] );

		$changed = $this->request();
		$changed->time = 11*SiteQueryCon::SCAN_STATE_KEPT_FOR;
		$changed->statusChanged();
		$changed->scanState();
		$this->assertSame( 1, $changed->calls[ 'scanState' ] );
	}

	public function test_repeated_queries_hit_each_builder_once_until_the_status_changes() :void {
		$queryCon = new SiteQueryConMemoizationTestDouble();

		$this->assertSame( $queryCon->attention(), $queryCon->attention() );
		$this->assertSame( $queryCon->overview(), $queryCon->overview() );
		$this->assertSame( $queryCon->latestCompletedScanTimestamps(), $queryCon->latestCompletedScanTimestamps() );
		$this->assertSame( $queryCon->recentActivity(), $queryCon->recentActivity() );
		$this->assertSame( $queryCon->scanRuntime(), $queryCon->scanRuntime() );
		$this->assertSame( $queryCon->scanFindings( [ 'afs' ], [ 'active' ] ), $queryCon->scanFindings( [ 'afs' ], [ 'active' ] ) );
		$this->assertSame( $queryCon->scanState(), $queryCon->scanState() );

		$this->assertSame( [
			'attention'      => 1,
			'overview'       => 1,
			'latest'         => 1,
			'recentActivity' => 1,
			'scanRuntime'    => 1,
			'scanFindings'   => 1,
			'scanState'      => 1,
		], $queryCon->calls );

		$queryCon->statusChanged();
		$queryCon->attention();
		$queryCon->overview();
		$queryCon->latestCompletedScanTimestamps();
		$queryCon->recentActivity();
		$queryCon->scanRuntime();
		$queryCon->scanFindings( [ 'afs' ], [ 'active' ] );
		$queryCon->scanState();

		$this->assertSame( [
			'attention'      => 2,
			'overview'       => 2,
			'latest'         => 2,
			'recentActivity' => 2,
			'scanRuntime'    => 2,
			'scanFindings'   => 2,
			'scanState'      => 2,
		], $queryCon->calls );
	}

	public function test_scan_findings_cache_is_scoped_by_arguments() :void {
		$queryCon = new SiteQueryConMemoizationTestDouble();

		$queryCon->scanFindings( [ 'afs' ], [ 'active' ] );
		$queryCon->scanFindings( [ 'wpv' ], [ 'active' ] );
		$queryCon->scanFindings( [ 'afs' ], [ 'active' ] );

		$this->assertSame( 2, $queryCon->calls[ 'scanFindings' ] );
	}

	/**
	 * Each one is a request of its own, sharing what's kept between requests.
	 */
	private function request() :SiteQueryConMemoizationTestDouble {
		return new SiteQueryConMemoizationTestDouble( $this->changes );
	}
}

class SiteQueryConStatusChangesDouble extends StatusChanges {

	private int $marks = 0;

	public function current() :string {
		return 'mark-'.$this->marks;
	}

	public function mark() :void {
		$this->marks++;
	}
}

class SiteQueryConMemoizationTestDouble extends SiteQueryCon {

	/**
	 * @var array<string,int>
	 */
	public array $calls = [
		'attention'      => 0,
		'overview'       => 0,
		'latest'         => 0,
		'recentActivity' => 0,
		'scanRuntime'    => 0,
		'scanFindings'   => 0,
		'scanState'      => 0,
	];

	/**
	 * @var list<string>
	 */
	public array $context = [ 'en_US' ];

	public int $time = 1000;

	public bool $isActionsQueue = false;

	/**
	 * Stands for when this request worked out its status, so that whose status a request is given can be told.
	 */
	public int $stamp = 1;

	/**
	 * @var (callable(SiteQueryCon):void)|null
	 */
	public $duringAttentionBuild = null;

	private StatusChanges $changes;

	public function __construct( ?StatusChanges $changes = null ) {
		$this->changes = $changes ?? new SiteQueryConStatusChangesDouble();
	}

	protected function statusChanges() :StatusChanges {
		return $this->changes;
	}

	protected function statusRequestContext() :array {
		return $this->context;
	}

	protected function statusTime() :int {
		return $this->time;
	}

	protected function isActionsQueueRequest() :bool {
		return $this->isActionsQueue;
	}

	protected function buildScanState() :ActionsQueueScanStateBuilder {
		return new class( $this ) extends ActionsQueueScanStateBuilder {
			private SiteQueryConMemoizationTestDouble $owner;

			public function __construct( SiteQueryConMemoizationTestDouble $owner ) {
				$this->owner = $owner;
			}

			public function build() :array {
				++$this->owner->calls[ 'scanState' ];
				return [
					'rows' => [],
				];
			}
		};
	}

	protected function buildAttentionItems() :BuildAttentionItems {
		return new class( $this ) extends BuildAttentionItems {
			private SiteQueryConMemoizationTestDouble $owner;

			public function __construct( SiteQueryConMemoizationTestDouble $owner ) {
				$this->owner = $owner;
			}

			public function build() :array {
				++$this->owner->calls[ 'attention' ];
				if ( $this->owner->duringAttentionBuild !== null ) {
					( $this->owner->duringAttentionBuild )( $this->owner );
				}
				return [
					'generated_at' => $this->owner->stamp,
					'summary'      => [
						'total'        => 0,
						'severity'     => 'good',
						'is_all_clear' => true,
					],
					'items'        => [],
					'groups'       => [
						'scans'       => [ 'zone' => 'scans', 'total' => 0, 'severity' => 'good', 'items' => [] ],
						'maintenance' => [ 'zone' => 'maintenance', 'total' => 0, 'severity' => 'good', 'items' => [] ],
					],
				];
			}
		};
	}

	protected function buildOverview() :BuildOverview {
		return new class( $this ) extends BuildOverview {
			private SiteQueryConMemoizationTestDouble $owner;

			public function __construct( SiteQueryConMemoizationTestDouble $owner ) {
				$this->owner = $owner;
			}

			public function build() :array {
				++$this->owner->calls[ 'overview' ];
				return [
					'generated_at'      => 1,
					'site'              => [
						'url'            => 'https://example.test',
						'name'           => 'Example',
						'shield_version' => '1.0.0',
						'is_premium'     => false,
					],
					'attention_summary' => [
						'total'        => 0,
						'severity'     => 'good',
						'is_all_clear' => true,
					],
					'posture'           => [
						'severity'   => 'good',
						'percentage' => 100,
						'controls'   => [ 'total' => 0, 'good' => 0, 'warning' => 0, 'critical' => 0 ],
						'zones'      => [ 'total' => 0, 'good' => 0, 'warning' => 0, 'critical' => 0 ],
					],
					'scans'             => [
						'is_running'          => false,
						'enqueued_count'      => 0,
						'latest_completed_at' => [],
					],
				];
			}
		};
	}

	protected function buildLatestCompletedScanTimestamps() :BuildLatestCompletedScanTimestamps {
		return new class( $this ) extends BuildLatestCompletedScanTimestamps {
			private SiteQueryConMemoizationTestDouble $owner;

			public function __construct( SiteQueryConMemoizationTestDouble $owner ) {
				$this->owner = $owner;
			}

			public function build() :array {
				++$this->owner->calls[ 'latest' ];
				return [
					'malware'         => 0,
					'vulnerabilities' => 0,
					'abandoned'       => 0,
					'core_files'      => 0,
					'plugin_files'    => 0,
					'theme_files'     => 0,
				];
			}
		};
	}

	protected function buildRecentActivity() :BuildRecentActivity {
		return new class( $this ) extends BuildRecentActivity {
			private SiteQueryConMemoizationTestDouble $owner;

			public function __construct( SiteQueryConMemoizationTestDouble $owner ) {
				$this->owner = $owner;
			}

			public function build() :array {
				++$this->owner->calls[ 'recentActivity' ];
				return [
					'generated_at' => 1,
					'items'        => [],
				];
			}
		};
	}

	protected function buildScanRuntime() :BuildScanRuntime {
		return new class( $this ) extends BuildScanRuntime {
			private SiteQueryConMemoizationTestDouble $owner;

			public function __construct( SiteQueryConMemoizationTestDouble $owner ) {
				$this->owner = $owner;
			}

			public function build() :array {
				++$this->owner->calls[ 'scanRuntime' ];
				return [
					'is_running'     => false,
					'enqueued_count' => 0,
					'running_states' => [],
					'current_slug'   => '',
					'current_name'   => '',
					'progress'       => 0.0,
				];
			}
		};
	}

	protected function buildScanFindings() :BuildScanFindings {
		return new class( $this ) extends BuildScanFindings {
			private SiteQueryConMemoizationTestDouble $owner;

			public function __construct( SiteQueryConMemoizationTestDouble $owner ) {
				$this->owner = $owner;
			}

			public function build( array $scanSlugs = [], array $statesToInclude = [] ) :array {
				++$this->owner->calls[ 'scanFindings' ];
				return [
					'generated_at'       => 1,
					'is_scan_incomplete' => false,
					'filters'            => [
						'scan_slugs'        => $scanSlugs,
						'states_to_include' => $statesToInclude,
					],
					'results'            => [],
				];
			}
		};
	}
}
