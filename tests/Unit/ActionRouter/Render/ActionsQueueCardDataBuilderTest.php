<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\ScanResultsLagWarning;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\ActionsQueueCardDataBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	UnitTestActionsQueueIgnoredCounter,
	UnitTestControllerFactory,
	UnitTestPluginUrls
};

class ActionsQueueCardDataBuilderTest extends BaseUnitTest {

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
		Functions\when( 'sanitize_key' )->alias(
			static fn( $text ) :string => \is_string( $text ) ? \strtolower( \trim( $text ) ) : ''
		);
		Functions\when( '_n' )->alias(
			static fn( string $single, string $plural, int $count, ...$unused ) :string => $count === 1 ? $single : $plural
		);
		Functions\when( 'rawurlencode_deep' )->returnArg();
		Functions\when( 'add_query_arg' )->alias(
			static fn( array $args, string $url ) :string => $url.'&'.\http_build_query( $args )
		);
		UnitTestControllerFactory::install(
			new UnitTestPluginUrls(),
			null,
			(object)[
				'comps'  => (object)[
					'site_query' => new class {
						public function scanRuntime() :array {
							return [ 'is_running' => false ];
						}
					},
				],
				'db_con' => (object)[],
			]
		);
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	private function buildCardData( array $attentionQuery, ?UnitTestActionsQueueIgnoredCounter $ignoredCounter = null ) :array {
		return ( new ActionsQueueCardDataBuilder( $ignoredCounter ?? new UnitTestActionsQueueIgnoredCounter() ) )
			->build( $attentionQuery );
	}

	private function attentionQuery(
		array $scanItems,
		array $maintenanceItems = []
	) :array {
		$items = \array_values( \array_merge( $scanItems, $maintenanceItems ) );

		return [
			'generated_at' => 1700000000,
			'summary'      => [
				'total'        => (int)\array_sum( \array_column( $items, 'count' ) ),
				'severity'     => $this->highestSeverity( $items ),
				'is_all_clear' => empty( $items ),
			],
			'items'        => $items,
			'groups'       => [
				'scans'       => $this->attentionGroup( 'scans', $scanItems ),
				'maintenance' => $this->attentionGroup( 'maintenance', $maintenanceItems ),
			],
		];
	}

	private function attentionGroup( string $zone, array $items ) :array {
		return [
			'zone'     => $zone,
			'total'    => (int)\array_sum( \array_column( $items, 'count' ) ),
			'severity' => $this->highestSeverity( $items ),
			'items'    => $items,
		];
	}

	private static function attentionItem( string $key, string $zone, int $count, string $severity, string $label = '' ) :array {
		return [
			'key'                => $key,
			'zone'               => $zone,
			'source'             => $zone === 'scans' ? 'scan' : 'maintenance',
			'label'              => $label === '' ? $key : $label,
			'description'        => $key,
			'count'              => $count,
			'ignored_count'      => 0,
			'severity'           => $severity,
			'href'               => '/'.$key,
			'action'             => 'Open',
			'target'             => '',
			'supports_sub_items' => false,
		];
	}

	private function highestSeverity( array $items ) :string {
		$severities = \array_column( $items, 'severity' );
		if ( \in_array( 'critical', $severities, true ) ) {
			return 'critical';
		}
		if ( \in_array( 'warning', $severities, true ) ) {
			return 'warning';
		}

		return 'good';
	}

	public function test_build_gives_the_launchpad_card() :void {
		$data = $this->buildCardData(
			$this->attentionQuery(
				[ $this->attentionItem( 'malware', 'scans', 2, 'critical', 'Malware' ) ],
				[ $this->attentionItem( 'wp_updates', 'maintenance', 1, 'warning', 'WordPress Updates' ) ]
			)
		);

		$this->assertSame( [ 'launchpad', 'dashboard_strip' ], \array_keys( $data ) );
		$this->assertNotSame( '', $data[ 'launchpad' ][ 'queue_href' ] );
		$this->assertSame( 'critical', $data[ 'dashboard_strip' ][ 'overall' ][ 'status' ] );
	}

	public function test_build_marks_all_clear_when_attention_query_is_empty() :void {
		$data = $this->buildCardData( $this->attentionQuery( [] ) );

		$this->assertSame( 'good', $data[ 'dashboard_strip' ][ 'overall' ][ 'status' ] );
		$this->assertSame( [], $data[ 'launchpad' ][ 'items' ] );
		$this->assertSame( 0, $data[ 'launchpad' ][ 'more' ] );
	}

	/**
	 * The card lists the three most pressing queue groups, in the queue's own order, and how many more there are.
	 * Anything not critical is a dot in the to-do colour.
	 */
	public function test_launchpad_lists_the_first_three_groups_and_counts_the_rest() :void {
		$launchpad = $this->buildCardData( $this->attentionQuery(
			[
				$this->attentionItem( 'malware', 'scans', 4, 'critical', 'Malware' ),
				$this->attentionItem( 'file_locker_unlocked', 'scans', 0, 'warning', 'File Locker' ),
				$this->attentionItem( 'plugin_files', 'scans', 5, 'warning', 'Plugin Files' ),
			],
			[
				$this->attentionItem( 'wp_updates', 'maintenance', 1, 'info', 'WordPress Updates' ),
				$this->attentionItem( 'wp_plugins_inactive', 'maintenance', 2, 'warning', 'Inactive Plugins' ),
				$this->attentionItem( 'wp_themes_inactive', 'maintenance', 3, 'warning', 'Inactive Themes' ),
			]
		) )[ 'launchpad' ];

		$this->assertSame( [ 'Malware', 'Plugin Files', 'WordPress Updates' ], \array_column( $launchpad[ 'items' ], 'label' ) );
		$this->assertSame( [ 4, 5, 1 ], \array_column( $launchpad[ 'items' ], 'count' ) );
		$this->assertSame( [ 'critical', 'warning', 'warning' ], \array_column( $launchpad[ 'items' ], 'severity' ) );
		// A group with nothing in it isn't listed or counted.
		$this->assertSame( 2, $launchpad[ 'more' ] );
	}

	public function test_build_uses_shared_runtime_warning_for_the_headline_summary() :void {
		PluginControllerInstaller::reset();
		UnitTestControllerFactory::install(
			new UnitTestPluginUrls(),
			null,
			(object)[
				'comps'  => (object)[
					'site_query' => new class {
						public function scanRuntime() :array {
							return [ 'is_running' => true ];
						}
					},
				],
				'db_con' => (object)[],
			]
		);

		$summary = $this->buildCardData( $this->attentionQuery(
			[],
			[
				$this->attentionItem( 'configuration', 'maintenance', 1, 'critical' ),
				$this->attentionItem( 'wp_plugins_inactive', 'maintenance', 8, 'warning' ),
			]
		) )[ 'dashboard_strip' ][ 'overall' ][ 'summary' ];

		// The counts stay, and the warning that results may lag follows them.
		$this->assertMatchesRegularExpression( '/\b1\b.*\b8\b/', $summary );
		$this->assertStringEndsWith( ( new ScanResultsLagWarning() )->getText(), $summary );
	}

	public function test_dashboard_strip_has_strict_group_owned_contract() :void {
		$attentionQuery = $this->attentionQuery(
			[ $this->attentionItem( 'plugin_files', 'scans', 2, 'critical', 'Plugin Files' ) ],
			[ $this->attentionItem( 'wp_updates', 'maintenance', 3, 'warning', 'WordPress Updates' ) ]
		);
		$attentionQuery[ 'summary' ] = [
			'total'        => 99,
			'severity'     => 'critical',
			'is_all_clear' => false,
		];

		$strip = $this->buildCardData( $attentionQuery )[ 'dashboard_strip' ];

		$this->assertSame(
			[ 'status', 'icon', 'icon_class', 'title', 'summary', 'accessible_label', 'ignored_text', 'ignored_href' ],
			\array_keys( $strip[ 'overall' ] )
		);
		$this->assertSame( 'critical', $strip[ 'overall' ][ 'status' ] );
		$this->assertNotSame( '', $strip[ 'overall' ][ 'title' ] );
		// The counts are the groups' own, not the query's summary total: the 2 critical apart from the 3 others.
		$this->assertMatchesRegularExpression( '/\b2\b.*\b3\b/', $strip[ 'overall' ][ 'summary' ] );
		$this->assertStringNotContainsString( '99', $strip[ 'overall' ][ 'summary' ] );
		$this->assertSame(
			[ 'scans', 'maintenance' ],
			\array_column( $strip[ 'summaries' ], 'id' )
		);
		$this->assertSame( [ 2, 3 ], \array_column( $strip[ 'summaries' ], 'count' ) );
		$this->assertSame( [ 'critical', 'warning' ], \array_column( $strip[ 'summaries' ], 'status' ) );
		$this->assertSame(
			[ 'id', 'label', 'value', 'summary', 'accessible_label', 'count', 'status', 'href', 'ignored_text' ],
			\array_keys( $strip[ 'summaries' ][ 0 ] )
		);
		foreach ( $strip[ 'summaries' ] as $summary ) {
			$this->assertNotSame( '', $summary[ 'value' ] );
			$this->assertNotSame( '', $summary[ 'summary' ] );
		}
		$this->assertNotSame( '', $strip[ 'overall' ][ 'icon_class' ] );
		$this->assertNotSame( '', $strip[ 'overall' ][ 'accessible_label' ] );
		$this->assertNotSame( '', $strip[ 'summaries' ][ 0 ][ 'accessible_label' ] );
	}

	/**
	 * To-dos are orange even with a critical one among them, as in the sidebar and admin bar. The count is of every
	 * to-do, and the line beneath says how many of them are critical.
	 */
	public function test_dashboard_strip_counts_every_to_do_and_says_how_many_are_critical() :void {
		$toDos = $this->buildCardData( $this->attentionQuery(
			[],
			[
				$this->attentionItem( 'configuration', 'maintenance', 1, 'critical' ),
				$this->attentionItem( 'wp_plugins_inactive', 'maintenance', 8, 'warning' ),
			]
		) )[ 'dashboard_strip' ][ 'summaries' ][ 1 ];

		$this->assertSame( 'warning', $toDos[ 'status' ] );
		$this->assertSame( 9, $toDos[ 'count' ] );
		$this->assertMatchesRegularExpression( '/\b9\b/', $toDos[ 'value' ] );
		$this->assertMatchesRegularExpression( '/\b1\b/', $toDos[ 'summary' ] );
		$this->assertDoesNotMatchRegularExpression( '/\b9\b/', $toDos[ 'summary' ] );
	}

	/**
	 * Each group opens the queue at the lane holding its most pressing items. To-dos waiting alongside critical
	 * security issues open Review next, not the queue's first lane; one critical to-do opens Fix now, where it's listed.
	 */
	public function test_dashboard_strip_groups_open_the_lane_holding_their_items() :void {
		$hrefs = \array_column( $this->buildCardData( $this->attentionQuery(
			[ $this->attentionItem( 'malware', 'scans', 2, 'critical' ) ],
			[ $this->attentionItem( 'wp_plugins_inactive', 'maintenance', 8, 'warning' ) ]
		) )[ 'dashboard_strip' ][ 'summaries' ], 'href', 'id' );
		$this->assertStringContainsString( 'aq_section=critical', $hrefs[ 'scans' ] );
		$this->assertStringContainsString( 'aq_section=review', $hrefs[ 'maintenance' ] );

		$hrefs = \array_column( $this->buildCardData( $this->attentionQuery(
			[ $this->attentionItem( 'file_locker_unlocked', 'scans', 3, 'warning' ) ],
			[ $this->attentionItem( 'configuration', 'maintenance', 1, 'critical' ) ]
		) )[ 'dashboard_strip' ][ 'summaries' ], 'href', 'id' );
		$this->assertStringContainsString( 'aq_section=review', $hrefs[ 'scans' ] );
		$this->assertStringContainsString( 'aq_section=critical', $hrefs[ 'maintenance' ] );

		// With nothing waiting, a group opens the queue as it is.
		$hrefs = \array_column( $this->buildCardData( $this->attentionQuery( [] ) )[ 'dashboard_strip' ][ 'summaries' ], 'href' );
		$this->assertSame( [ false, false ], \array_map( static fn( string $href ) :bool => \str_contains( $href, 'aq_section' ), $hrefs ) );
	}

	/**
	 * The red headline says how many need action now, apart from those that can wait, rather than one total.
	 */
	public function test_critical_headline_counts_what_needs_action_now_apart_from_the_rest() :void {
		$overall = $this->buildCardData( $this->attentionQuery(
			[],
			[
				$this->attentionItem( 'configuration', 'maintenance', 1, 'critical' ),
				$this->attentionItem( 'wp_plugins_inactive', 'maintenance', 8, 'warning' ),
			]
		) )[ 'dashboard_strip' ][ 'overall' ];

		$this->assertSame( 'critical', $overall[ 'status' ] );
		$this->assertMatchesRegularExpression( '/\b1\b.*\b8\b/', $overall[ 'summary' ] );
		$this->assertDoesNotMatchRegularExpression( '/\b9\b/', $overall[ 'summary' ] );

		$onlyCritical = $this->buildCardData( $this->attentionQuery(
			[ $this->attentionItem( 'malware', 'scans', 2, 'critical' ) ]
		) )[ 'dashboard_strip' ][ 'overall' ];
		$this->assertMatchesRegularExpression( '/\b2\b/', $onlyCritical[ 'summary' ] );
		$this->assertDoesNotMatchRegularExpression( '/\b0\b/', $onlyCritical[ 'summary' ] );
	}

	public function test_dashboard_strip_keeps_security_items_to_review_out_of_critical() :void {
		$strip = $this->buildCardData( $this->attentionQuery(
			[ $this->attentionItem( 'file_locker_unlocked', 'scans', 3, 'warning' ) ],
			[]
		) )[ 'dashboard_strip' ];

		$this->assertSame( 'warning', $strip[ 'overall' ][ 'status' ] );
		$this->assertSame( [ 'warning', 'good' ], \array_column( $strip[ 'summaries' ], 'status' ) );
		$this->assertSame( [ 3, 0 ], \array_column( $strip[ 'summaries' ], 'count' ) );
	}

	public function test_all_clear_says_how_many_items_are_ignored() :void {
		$strip = $this->buildCardData(
			$this->attentionQuery( [] ),
			new UnitTestActionsQueueIgnoredCounter( 4, 3 )
		)[ 'dashboard_strip' ];

		// Still all clear: ignored items count for nothing. But it says how many it's leaving out.
		$this->assertSame( 'good', $strip[ 'overall' ][ 'status' ] );
		$this->assertMatchesRegularExpression( '/\b7\b/', $strip[ 'overall' ][ 'ignored_text' ] );
		// It links to where the queue lists them.
		$this->assertStringContainsString( 'aq_focus=ignored', $strip[ 'overall' ][ 'ignored_href' ] );
		$this->assertStringContainsString( $strip[ 'overall' ][ 'ignored_text' ], $strip[ 'overall' ][ 'accessible_label' ] );
		$this->assertMatchesRegularExpression( '/\b3\b/', $strip[ 'summaries' ][ 0 ][ 'ignored_text' ] );
		$this->assertMatchesRegularExpression( '/\b4\b/', $strip[ 'summaries' ][ 1 ][ 'ignored_text' ] );
	}

	public function test_all_clear_with_nothing_ignored_says_nothing_about_ignoring() :void {
		$strip = $this->buildCardData( $this->attentionQuery( [] ) )[ 'dashboard_strip' ];

		$this->assertSame( '', $strip[ 'overall' ][ 'ignored_text' ] );
		$this->assertSame( [ '', '' ], \array_column( $strip[ 'summaries' ], 'ignored_text' ) );
	}

	public function test_only_a_group_with_nothing_waiting_says_how_many_it_ignores() :void {
		$counter = new UnitTestActionsQueueIgnoredCounter( 4, 3 );
		$strip = $this->buildCardData(
			$this->attentionQuery( [ $this->attentionItem( 'malware', 'scans', 2, 'critical' ) ] ),
			$counter
		)[ 'dashboard_strip' ];

		// Security issues are waiting, so nothing is claimed to be clear there, or overall; to-dos are clear.
		$this->assertSame( '', $strip[ 'overall' ][ 'ignored_text' ] );
		$this->assertSame( '', $strip[ 'summaries' ][ 0 ][ 'ignored_text' ] );
		$this->assertMatchesRegularExpression( '/\b4\b/', $strip[ 'summaries' ][ 1 ][ 'ignored_text' ] );
		$this->assertSame( [ 'to_dos' ], $counter->asked );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'dashboardStripPrecedenceProvider' )]
	public function test_dashboard_strip_overall_precedence(
		array $scanItems,
		array $maintenanceItems,
		string $expectedStatus
	) :void {
		$overall = $this->buildCardData(
			$this->attentionQuery( $scanItems, $maintenanceItems )
		)[ 'dashboard_strip' ][ 'overall' ];

		$this->assertSame( $expectedStatus, $overall[ 'status' ] );
	}

	public static function dashboardStripPrecedenceProvider() :array {
		return [
			'all clear'                    => [ [], [], 'good' ],
			'critical maintenance'         => [
				[],
				[ self::attentionItem( 'wp_updates', 'maintenance', 1, 'critical' ) ],
				'critical',
			],
			'security issues are critical' => [
				[ self::attentionItem( 'plugin_files', 'scans', 1, 'critical' ) ],
				[ self::attentionItem( 'wp_updates', 'maintenance', 1, 'warning' ) ],
				'critical',
			],
			'maintenance only'             => [
				[],
				[ self::attentionItem( 'wp_updates', 'maintenance', 1, 'warning' ) ],
				'warning',
			],
		];
	}
}
