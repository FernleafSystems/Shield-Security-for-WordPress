<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\Plugin\Lib;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\NavMenuBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState,
	UnitTestControllerFactory,
	UnitTestLicenseComponent,
	UnitTestPluginUrls,
	UnitTestRequest,
	UnitTestWhitelabelComponent,
	UnitTestZonesComponent
};
use FernleafSystems\Wordpress\Services\Utilities\DataManipulation;

class NavMenuBuilderOperatorModesTest extends BaseUnitTest {

	private array $servicesSnapshot = [];

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
		Functions\when( '_n' )->alias( static fn( string $one, string $many, int $count ) :string => $count === 1 ? $one : $many );
		Functions\when( 'apply_filters' )->alias( static fn( string $tag, $value ) => $value );
		$this->servicesSnapshot = ServicesState::snapshot();
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		ServicesState::restore( $this->servicesSnapshot );
		parent::tearDown();
	}

	public function test_home_route_shows_mode_selector_and_home_only_sections() :void {
		$this->installController();
		$this->installRequest();

		$sidebar = $this->createBuilder()->build();

		$this->assertSame( [ 'dashboard', 'actions', 'investigate', 'configure', 'reports' ], \array_column( $sidebar[ 'navigation_links' ], 'id' ) );
		$this->assertSame( [ 'dashboard', 'operator_mode', 'operator_mode', 'operator_mode', 'operator_mode' ], \array_column( $sidebar[ 'navigation_links' ], 'kind' ) );
		$this->assertSame( [
			[ 'nav' => PluginNavs::NAV_DASHBOARD, 'subnav' => PluginNavs::SUBNAV_DASHBOARD_OVERVIEW ],
			[ 'nav' => PluginNavs::NAV_SCANS, 'subnav' => PluginNavs::SUBNAV_SCANS_OVERVIEW ],
			[ 'nav' => PluginNavs::NAV_ACTIVITY, 'subnav' => PluginNavs::SUBNAV_ACTIVITY_OVERVIEW ],
			[ 'nav' => PluginNavs::NAV_ZONES, 'subnav' => PluginNavs::SUBNAV_ZONES_OVERVIEW ],
			[ 'nav' => PluginNavs::NAV_REPORTS, 'subnav' => PluginNavs::SUBNAV_REPORTS_OVERVIEW ],
		], \array_column( $sidebar[ 'navigation_links' ], 'route' ) );
		$this->assertFalse( $sidebar[ 'navigation_links' ][ 0 ][ 'active' ] );
		$this->assertSame( PluginNavs::allOperatorModes(), \array_column( \array_slice( $sidebar[ 'navigation_links' ], 1 ), 'mode' ) );
		$this->assertNotContains( 'dashboard', PluginNavs::allOperatorModes() );
		$taskGuide = $sidebar[ 'task_guide_item' ];
		$this->assertIsArray( $taskGuide );
		$this->assertSame( '', $taskGuide[ 'href' ] );
		$this->assertTrue( $taskGuide[ 'is_action' ] );
		$this->assertContains( 'sidebar-task-guide-link', $taskGuide[ 'classes' ] );
		$this->assertArrayHasKey( 'task_guide', $sidebar );
		$taskGuideGraph = \json_decode( $sidebar[ 'task_guide' ][ 'graph_json' ], true, 512, \JSON_THROW_ON_ERROR );
		$this->assertSame( 'start', $taskGuideGraph[ 'initial_node_key' ] );
		$this->assertArrayNotHasKey( 'back_item', $sidebar );
		$this->assertArrayNotHasKey( 'mode_items', $sidebar );
		$this->assertSame( [], $sidebar[ 'tool_items' ] );
		$this->assertIsArray( $sidebar[ 'home_license_item' ] );
		$this->assertSame( PluginNavs::NAV_LICENSE, $sidebar[ 'home_license_item' ][ 'slug' ] );
		$this->assertSame( [], $sidebar[ 'home_license_item' ][ 'badge' ] );
		// On the free plan the licence link is the upgrade prompt and is styled to stand out.
		$this->assertContains( 'is-free-plan', $sidebar[ 'home_license_item' ][ 'classes' ] );
		$this->assertNotSame( '', $sidebar[ 'home_connect_title' ] );
		$this->assertCount( 4, $sidebar[ 'home_connect_items' ] );
		$this->assertNotNull( $this->findItemBySlug( $sidebar[ 'home_connect_items' ], 'connect-helpdesk' ) );
	}

	public function test_premium_home_route_keeps_pro_license_badge() :void {
		$this->installController( false, true );
		$this->installRequest();

		$sidebar = $this->createBuilder()->build();

		$this->assertIsArray( $sidebar[ 'home_license_item' ] );
		$this->assertSame( PluginNavs::NAV_LICENSE, $sidebar[ 'home_license_item' ][ 'slug' ] );
		$this->assertSame( 'PRO', $sidebar[ 'home_license_item' ][ 'badge' ][ 'text' ] );
		$this->assertSame( 'good', $sidebar[ 'home_license_item' ][ 'badge' ][ 'status' ] );
		$this->assertNotContains( 'is-free-plan', $sidebar[ 'home_license_item' ][ 'classes' ] );
	}

	public function test_actions_route_marks_current_mode_and_tool_and_shows_summary_badge() :void {
		$this->installController();
		$this->installRequest( [
			PluginNavs::FIELD_NAV    => PluginNavs::NAV_SCANS,
			PluginNavs::FIELD_SUBNAV => PluginNavs::SUBNAV_SCANS_RUN,
		] );

		$sidebar = $this->createBuilder( [
			'total_items'    => 7,
			'severity'       => 'critical',
			'critical_items' => 3,
			'warning_items'  => 4,
		] )->build();

		$this->assertSame( '/admin/home', $sidebar[ 'navigation_links' ][ 0 ][ 'href' ] );
		$this->assertTrue( $sidebar[ 'navigation_links' ][ 1 ][ 'divider_after' ] );
		$this->assertSame( [ false, true, false, false, false ], \array_column( $sidebar[ 'navigation_links' ], 'divider_after' ) );
		$this->assertSame( '', $sidebar[ 'home_connect_title' ] );
		// On the free plan the way to Pro shows on every main page.
		$this->assertContains( 'is-free-plan', $sidebar[ 'home_license_item' ][ 'classes' ] );

		$actionsMode = $this->findItemBySlug( $sidebar[ 'navigation_links' ], 'mode-actions' );
		$this->assertIsArray( $actionsMode );
		$this->assertTrue( $actionsMode[ 'active' ] );
		// Critical items and warnings are counted apart, each in its own colour.
		$this->assertSame( [ '3', '4' ], \array_column( $actionsMode[ 'badges' ], 'text' ) );
		$this->assertSame( [ 'critical', 'warning' ], \array_column( $actionsMode[ 'badges' ], 'status' ) );

		$scanTool = $this->findItemBySlug( $sidebar[ 'tool_items' ], PluginNavs::NAV_SCANS.'-'.PluginNavs::SUBNAV_SCANS_RUN );
		$this->assertIsArray( $scanTool );
		$this->assertTrue( $scanTool[ 'active' ] );
		$this->assertContains( 'active', $scanTool[ 'classes' ] );
	}

	public function test_the_queue_item_has_its_own_icon_for_critical_items_for_to_dos_and_for_nothing_to_do() :void {
		$this->installController();
		$this->installRequest();

		$queueItem = fn( array $summary ) :array => $this->findItemBySlug(
			$this->createBuilder( $summary )->build()[ 'navigation_links' ],
			'mode-actions'
		);
		$critical = $queueItem( [ 'total_items' => 3, 'severity' => 'critical', 'critical_items' => 1, 'warning_items' => 2 ] );
		$toDos = $queueItem( [ 'total_items' => 2, 'severity' => 'warning', 'warning_items' => 2 ] );
		$nothing = $queueItem( [] );

		$this->assertSame(
			[ 'critical', 'warning', 'good' ],
			[ $critical[ 'data' ][ 'queue-status' ], $toDos[ 'data' ][ 'queue-status' ], $nothing[ 'data' ][ 'queue-status' ] ]
		);
		$this->assertCount( 3, \array_unique( [ $critical[ 'img' ], $toDos[ 'img' ], $nothing[ 'img' ] ] ) );
	}

	public function test_dashboard_is_active_only_on_overview_route() :void {
		$this->installController();
		$this->installRequest( [
			PluginNavs::FIELD_NAV    => PluginNavs::NAV_DASHBOARD,
			PluginNavs::FIELD_SUBNAV => PluginNavs::SUBNAV_DASHBOARD_OVERVIEW,
		] );

		$links = $this->createBuilder()->build()[ 'navigation_links' ];
		$this->assertTrue( $links[ 0 ][ 'active' ] );
		$this->assertSame( 'dashboard', $links[ 0 ][ 'id' ] );
		// The sidebar renders an item's classes as given, so its active state must be among them.
		$this->assertContains( 'active', $links[ 0 ][ 'classes' ] );
		$this->assertNotContains( 'active', $links[ 1 ][ 'classes' ] );
	}

	public function test_investigate_mode_shows_peer_tools_without_reintroducing_parent_activity_item() :void {
		$this->installController();
		$this->installRequest( [
			PluginNavs::FIELD_NAV    => PluginNavs::NAV_ACTIVITY,
			PluginNavs::FIELD_SUBNAV => PluginNavs::SUBNAV_LOGS,
		] );

		$toolItems = $this->createBuilder()->build()[ 'tool_items' ];
		$activityTool = $this->findItemBySlug( $toolItems, PluginNavs::NAV_ACTIVITY.'-'.PluginNavs::SUBNAV_LOGS );

		$this->assertSame(
			[
				PluginNavs::NAV_IPS.'-'.PluginNavs::SUBNAV_IPS_RULES,
				PluginNavs::NAV_ACTIVITY.'-'.PluginNavs::SUBNAV_LOGS,
				PluginNavs::NAV_TRAFFIC.'-'.PluginNavs::SUBNAV_LOGS,
				PluginNavs::NAV_ACTIVITY.'-'.PluginNavs::SUBNAV_ACTIVITY_SESSIONS,
			],
			\array_column( $toolItems, 'slug' )
		);
		$this->assertIsArray( $activityTool );
		$this->assertTrue( $activityTool[ 'active' ] );
	}

	public function test_configure_mode_keeps_static_tools_and_configure_only_zone_component_entries() :void {
		$this->installController();
		$this->installRequest( [
			PluginNavs::FIELD_NAV    => PluginNavs::NAV_TOOLS,
			PluginNavs::FIELD_SUBNAV => PluginNavs::SUBNAV_TOOLS_DEBUG,
		] );

		$toolItems = $this->createBuilder()->build()[ 'tool_items' ];

		$this->assertSame(
			[
				PluginNavs::NAV_RULES.'-'.PluginNavs::SUBNAV_RULES_FIREWALL,
				PluginNavs::NAV_RULES.'-'.PluginNavs::SUBNAV_RULES_MANAGE,
				PluginNavs::NAV_RULES.'-'.PluginNavs::SUBNAV_RULES_BUILD,
				PluginNavs::NAV_TOOLS.'-'.PluginNavs::SUBNAV_TOOLS_BLOCKDOWN,
				PluginNavs::NAV_TOOLS.'-'.PluginNavs::SUBNAV_TOOLS_IMPORT,
				PluginNavs::NAV_TOOLS.'-whitelabel',
				PluginNavs::NAV_TOOLS.'-loginhide',
				PluginNavs::NAV_TOOLS.'-integrations',
				PluginNavs::NAV_ZONES.'-'.PluginNavs::SUBNAV_ZONES_OVERVIEW,
				PluginNavs::NAV_TOOLS.'-'.PluginNavs::SUBNAV_TOOLS_DEBUG,
			],
			\array_column( $toolItems, 'slug' )
		);

		$debugTool = $this->findItemBySlug( $toolItems, PluginNavs::NAV_TOOLS.'-'.PluginNavs::SUBNAV_TOOLS_DEBUG );
		$this->assertIsArray( $debugTool );
		$this->assertTrue( $debugTool[ 'active' ] );
		$this->assertFalse( $debugTool[ 'is_action' ] );
		$this->assertNotSame( '', $debugTool[ 'href' ] );

		$guideTool = $this->findItemBySlug( $toolItems, PluginNavs::NAV_ZONES.'-'.PluginNavs::SUBNAV_ZONES_OVERVIEW );
		$this->assertIsArray( $guideTool );
		$this->assertFalse( $guideTool[ 'active' ] );
		$this->assertFalse( $guideTool[ 'is_action' ] );
		$this->assertSame( '/admin/zones/overview?setup_guide=open', $guideTool[ 'href' ] );
		$this->assertSame( [ 'setup-guide-open' => '1' ], $guideTool[ 'data' ] ?? [] );

		// White Label and Hide Login are pages of their own; Integrations still opens its side panel.
		foreach ( [ 'whitelabel', 'loginhide' ] as $page ) {
			$tool = $this->findItemBySlug( $toolItems, PluginNavs::NAV_TOOLS.'-'.$page );
			$this->assertIsArray( $tool );
			$this->assertFalse( $tool[ 'is_action' ] );
			$this->assertNotSame( '', $tool[ 'href' ] );
		}
		$integrationsTool = $this->findItemBySlug( $toolItems, PluginNavs::NAV_TOOLS.'-integrations' );
		$this->assertIsArray( $integrationsTool );
		$this->assertTrue( $integrationsTool[ 'is_action' ] );
		$this->assertSame( 'integrations:integrations', $integrationsTool[ 'data' ][ 'configure_panel' ] ?? '' );
	}

	public function test_the_setup_guide_tool_is_not_the_current_page_on_configure_where_it_opens() :void {
		$this->installController();
		$this->installRequest( [
			PluginNavs::FIELD_NAV    => PluginNavs::NAV_ZONES,
			PluginNavs::FIELD_SUBNAV => PluginNavs::SUBNAV_ZONES_OVERVIEW,
		] );

		$guideTool = $this->findItemBySlug(
			$this->createBuilder()->build()[ 'tool_items' ],
			PluginNavs::NAV_ZONES.'-'.PluginNavs::SUBNAV_ZONES_OVERVIEW
		);
		$this->assertIsArray( $guideTool );
		$this->assertFalse( $guideTool[ 'active' ] );
	}

	public function test_configure_mode_lists_shield_central_only_where_linking_is_on() :void {
		$this->installController( false, false, true );
		$this->installRequest( [
			PluginNavs::FIELD_NAV    => PluginNavs::NAV_TOOLS,
			PluginNavs::FIELD_SUBNAV => PluginNavs::SUBNAV_TOOLS_CENTRAL,
		] );

		$toolItems = $this->createBuilder()->build()[ 'tool_items' ];
		$slugs = \array_column( $toolItems, 'slug' );
		$centralSlug = PluginNavs::NAV_TOOLS.'-'.PluginNavs::SUBNAV_TOOLS_CENTRAL;

		$this->assertSame(
			\array_search( PluginNavs::NAV_TOOLS.'-integrations', $slugs, true ) + 1,
			\array_search( $centralSlug, $slugs, true )
		);
		$centralTool = $this->findItemBySlug( $toolItems, $centralSlug );
		$this->assertIsArray( $centralTool );
		$this->assertTrue( $centralTool[ 'active' ] );
		$this->assertNotSame( '', $centralTool[ 'href' ] );

		$this->installController();
		$this->assertNotContains( $centralSlug, \array_column( $this->createBuilder()->build()[ 'tool_items' ], 'slug' ) );
	}

	public function test_whitelabel_hides_home_connect_items() :void {
		$this->installController( true );
		$this->installRequest();

		$sidebar = $this->createBuilder()->build();

		$this->assertSame( '', $sidebar[ 'home_connect_title' ] );
		$this->assertSame( [], $sidebar[ 'home_connect_items' ] );
	}

	private function installController( bool $isWhitelabelled = false, bool $isPremium = false, bool $isCentralOn = false ) :void {
		UnitTestControllerFactory::install(
			new UnitTestPluginUrls(),
			null,
			(object)[
				'cfg' => (object)[
					'properties' => [
						'slug_parent'      => 'icwp',
						'slug_plugin'      => 'wpsf',
						'base_permissions' => 'manage_options',
					],
				],
				'user_can_base_permissions' => true,
				'labels' => (object)[
					'url_helpdesk' => 'https://help.example.com',
					'Name'         => 'Shield',
				],
				'comps' => (object)[
					'license'    => new UnitTestLicenseComponent( $isPremium ),
					'whitelabel' => new UnitTestWhitelabelComponent( $isWhitelabelled ),
					'zones'      => new UnitTestZonesComponent(),
					'central'    => new class( $isCentralOn ) {

						private bool $enabled;

						public function __construct( bool $enabled ) {
							$this->enabled = $enabled;
						}

						public function isEnabled() :bool {
							return $this->enabled;
						}
					},
				],
			]
		);
	}

	private function installRequest( array $query = [] ) :void {
		$_GET = $query;
		ServicesState::installItems( [
			'service_request'          => new UnitTestRequest( $query ),
			'service_datamanipulation' => new DataManipulation(),
		] );
	}

	private function createBuilder( array $summary = [] ) :NavMenuBuilder {
		return new NavMenuBuilderTestDouble(
			\array_merge( [
				'total_items'    => 0,
				'severity'       => 'good',
				'critical_items' => 0,
				'warning_items'  => 0,
			], $summary )
		);
	}

	private function findItemBySlug( array $items, string $slug ) :?array {
		foreach ( $items as $item ) {
			if ( $item[ 'slug' ] === $slug ) {
				return $item;
			}
		}
		return null;
	}
}

class NavMenuBuilderTestDouble extends NavMenuBuilder {

	private array $summary;

	public function __construct( array $summary ) {
		$this->summary = $summary;
	}

	protected function buildActionsQueueSummaryContract() :array {
		return $this->summary;
	}
}
