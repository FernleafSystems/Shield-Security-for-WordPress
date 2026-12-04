<?php declare( strict_types=1 );

namespace {
	if ( !\class_exists( 'WP_Admin_Bar' ) ) {
		class WP_Admin_Bar {
			public array $nodes = [];

			public function add_node( array $node ) :void {
				$this->nodes[] = $node;
			}
		}
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules {
	if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
		function shield_security_get_plugin() {
			return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
		}
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Controller\Admin {

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\OptsLookup;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Admin\AdminBarMenu;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Enum\EnumDashboardDisplay;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState,
	UnitTestPluginUrls
};
use FernleafSystems\Wordpress\Services\Core\{
	Db,
	Users
};

class AdminBarMenuTest extends BaseUnitTest {

	private array $actions = [];
	private array $servicesSnapshot = [];

	protected function setUp() :void {
		parent::setUp();
		$this->servicesSnapshot = ServicesState::snapshot();
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
		Functions\when( 'esc_html__' )->alias( static fn( string $text ) :string => $text );
		// Like WordPress, this leaves existing entities alone.
		Functions\when( 'esc_html' )->alias( static fn( $text ) :string => \htmlspecialchars( (string)$text, \ENT_QUOTES, 'UTF-8', false ) );
		Functions\when( 'rawurlencode_deep' )->alias(
			static fn( $value ) => \is_array( $value ) ? \array_map( 'rawurlencode', $value ) : \rawurlencode( (string)$value )
		);
		Functions\when( 'add_query_arg' )->alias(
			static fn( array $params, string $url ) :string => $url.( \strpos( $url, '?' ) === false ? '?' : '&' ).\http_build_query( $params )
		);
		Functions\when( 'add_action' )->alias( function ( string $hook, callable $callback ) :bool {
			$this->actions[ $hook ][] = $callback;
			return true;
		} );
	}

	protected function tearDown() :void {
		ServicesState::restore( $this->servicesSnapshot );
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_admin_bar_menu_filter_defaults_to_enabled() :void {
		$this->installGateEnvironment( true );

		( new AdminBarMenu() )->execute();

		$this->assertCount( 1, $this->actions[ 'admin_bar_menu' ] ?? [] );
	}

	public function test_admin_bar_menu_filter_can_disable_registration_without_loading_scan_status() :void {
		$siteQuery = $this->installGateEnvironment( false );

		( new AdminBarMenu() )->execute();

		$this->assertSame( [], $this->actions[ 'admin_bar_menu' ] ?? [] );
		$this->assertSame( 0, $siteQuery->scanStateCalls );
	}

	public function test_admin_bar_menu_is_not_registered_when_not_chosen_for_the_dashboard() :void {
		$siteQuery = $this->installGateEnvironment( false, [ EnumDashboardDisplay::NOTICES, EnumDashboardDisplay::DASHBOARD_WIDGET ] );

		( new AdminBarMenu() )->execute();

		$this->assertSame( [], $this->actions[ 'admin_bar_menu' ] ?? [] );
		$this->assertSame( 0, $siteQuery->scanStateCalls );
	}

	public function test_admin_bar_menu_filter_can_show_menu_not_chosen_for_the_dashboard() :void {
		$this->installGateEnvironment( true, [] );

		( new AdminBarMenu() )->execute();

		$this->assertCount( 1, $this->actions[ 'admin_bar_menu' ] ?? [] );
	}

	public function test_elsewhere_in_the_admin_the_counter_and_menu_are_the_queues_scan_counts() :void {
		// Asking what needs attention here would throw.
		$this->installController( true, false, $this->scanRows( [
			'malware'              => 2,
			'plugin_files'         => 3,
			// Critical files left unlocked aren't scan findings.
			'file_locker_unlocked' => 4,
		] ), null, null );

		$adminBar = $this->buildAdminBar();

		$this->assertTopNode( $adminBar, '/admin/scans/overview?zone=scans', '5', 'shield-counter--issue' );
		$this->assertCount( 1, $this->topMenuChildGroups( $adminBar ) );
		$this->assertStringContainsString( '>5<', $this->topMenuChildGroups( $adminBar )[ 0 ][ 'title' ] );
		$this->assertSame(
			[ 'shield-problems-scan-malware', 'shield-problems-scan-plugin' ],
			$this->scanChildNodeIds( $adminBar )
		);
		$this->assertStringContainsString( '>2<', $this->nodeById( $adminBar, 'shield-problems-scan-malware' )[ 'title' ] );
		$this->assertStringContainsString( '>3<', $this->nodeById( $adminBar, 'shield-problems-scan-plugin' )[ 'title' ] );
		$hrefs = \array_column( $adminBar->nodes, 'href', 'id' );
		$this->assertSame( '/admin/scans/overview?zone=scans&aq_focus=malware', $hrefs[ 'shield-problems-scan-malware' ] );
		$this->assertSame( '/admin/scans/overview?zone=scans&aq_focus=plugins', $hrefs[ 'shield-problems-scan-plugin' ] );
	}

	public function test_on_the_plugins_pages_the_menu_lists_the_same_scan_counts() :void {
		$this->installController( true, true, $this->scanRows( [
			'wp_files'          => 1,
			'file_locker'       => 2,
			'vulnerable_assets' => 3,
		] ), null, [ 'critical' => 6, 'todo' => 0 ] );

		$adminBar = $this->buildAdminBar();

		$this->assertTopNode( $adminBar, '/admin/scans/overview?zone=scans', '6', 'shield-counter--issue' );
		$this->assertSame(
			[ 'shield-problems-scan-wp', 'shield-problems-scan-file-locker', 'shield-problems-scan-wpv' ],
			$this->scanChildNodeIds( $adminBar )
		);
		$hrefs = \array_column( $adminBar->nodes, 'href', 'id' );
		$this->assertSame( '/admin/scans/overview?zone=scans&aq_focus=wordpress', $hrefs[ 'shield-problems-scan-wp' ] );
		$this->assertSame( '/admin/scans/overview?zone=scans&aq_focus=file_locker', $hrefs[ 'shield-problems-scan-file-locker' ] );
		$this->assertSame( '/admin/scans/overview?zone=scans&aq_focus=vulnerabilities', $hrefs[ 'shield-problems-scan-wpv' ] );
	}

	/**
	 * The Actions Queue swaps these into the menu's counters as it redraws, so each counter is tagged with its kind.
	 */
	public function test_the_menus_scan_counts_are_given_by_kind_for_the_queue_to_swap_in_place() :void {
		$this->installController( true, true, $this->scanRows( [
			'malware'              => 150,
			'plugin_files'         => 3,
			'file_locker_unlocked' => 4,
		] ) );

		$labels = ( new AdminBarMenu() )->scanCounterLabels();

		$this->assertSame( '99+', $labels[ 'total' ] );
		$this->assertSame( '99+', $labels[ 'malware' ] );
		$this->assertSame( '3', $labels[ 'plugin_files' ] );
		$this->assertSame( '0', $labels[ 'wp_files' ] );
		$this->assertArrayNotHasKey( 'file_locker_unlocked', $labels );

		$adminBar = $this->buildAdminBar();
		$this->assertStringContainsString( 'data-shield-scan-count="total"', $this->topMenuChildGroups( $adminBar )[ 0 ][ 'title' ] );
		$this->assertStringContainsString( 'data-shield-scan-count="plugin_files"', $this->nodeById( $adminBar, 'shield-problems-scan-plugin' )[ 'title' ] );
	}

	public function test_counts_above_ninety_nine_show_as_ninety_nine_plus() :void {
		$this->installController( true, false, $this->scanRows( [ 'malware' => 150 ] ), null, null );

		$adminBar = $this->buildAdminBar();

		$this->assertTopCounterLabel( $adminBar, '99+' );
		$this->assertStringNotContainsString( '150', $this->topLevelNodes( $adminBar )[ 0 ][ 'title' ] );
		$this->assertStringContainsString( '99+', $this->nodeById( $adminBar, 'shield-problems-scan-malware' )[ 'title' ] );
	}

	/**
	 * On the plugin's pages the counts are the sidebar's, side by side: putting the critical issue right takes its
	 * count away, and the to-dos stay as they were.
	 */
	public function test_on_the_plugins_pages_critical_issues_and_to_dos_are_counted_side_by_side() :void {
		$this->installController( true, true, [], null, [ 'critical' => 1, 'todo' => 8 ] );
		$title = $this->topLevelNodes( $this->buildAdminBar() )[ 0 ][ 'title' ];
		$this->assertMatchesRegularExpression( '#shield-counter--issue"><span aria-hidden="true">1</span>#', $title );
		$this->assertMatchesRegularExpression( '#shield-counter--todo"><span aria-hidden="true">8</span>#', $title );
	}

	public function test_on_the_plugins_pages_with_nothing_critical_only_the_to_dos_are_counted() :void {
		$this->installController( true, true, [], null, [ 'critical' => 0, 'todo' => 8 ] );
		$title = $this->topLevelNodes( $this->buildAdminBar() )[ 0 ][ 'title' ];
		$this->assertStringNotContainsString( 'shield-counter--issue', $title );
		$this->assertMatchesRegularExpression( '#shield-counter--todo"><span aria-hidden="true">8</span>#', $title );
	}

	public function test_on_the_plugins_pages_nothing_needing_attention_reads_as_clear() :void {
		$this->installController( true, true, [], null, [ 'critical' => 0, 'todo' => 0 ] );
		$this->assertTopNode( $this->buildAdminBar(), '/admin/scans/overview?zone=scans', '0', 'shield-counter--ok' );
	}

	public function test_with_no_scan_findings_only_the_top_node_shows() :void {
		$this->installController( true, false, $this->scanRows( [ 'file_locker' => 0 ] ), null, null );

		$adminBar = $this->buildAdminBar();

		$this->assertTopNode( $adminBar, '/admin/scans/overview?zone=scans', '0', 'shield-counter--ok' );
		$this->assertSame( [], $this->topMenuChildGroups( $adminBar ) );
		$this->assertSame( [], $this->scanChildNodeIds( $adminBar ) );
	}

	public function test_non_security_admin_gets_top_scan_count_without_details() :void {
		$usersDb = new AdminBarUsersDbSpy( [
			[
				'user_id'       => 7,
				'last_login_at' => 1234,
				'ip'            => '203.0.113.7',
				'user_login'    => 'operator',
			],
		] );
		$this->installController( false, false, $this->scanRows( [ 'malware' => 2, 'wp_files' => 1 ] ), $usersDb, null );

		$adminBar = $this->buildAdminBar();

		$this->assertSame( 0, $usersDb->selectCalls );
		$this->assertTopNode( $adminBar, '/admin/scans/overview?zone=scans', '3', 'shield-counter--issue' );
		$this->assertSame( [], $this->topMenuChildGroups( $adminBar ) );
		$this->assertSame( [], $this->scanChildNodeIds( $adminBar ) );
		$this->assertNull( $this->maybeNodeById( $adminBar, 'shield-meta-7' ) );
	}

	public function test_admin_bar_renders_recent_users_on_security_admin_plugin_pages() :void {
		$usersDb = new AdminBarUsersDbSpy( [
			[
				'user_id'       => 7,
				'last_login_at' => 1234,
				'ip'            => '203.0.113.7',
				'user_login'    => 'operator',
			],
		] );
		$this->installController( true, true, [], $usersDb );

		$adminBar = $this->buildAdminBar();

		$this->assertSame( 1, $usersDb->selectCalls );
		$this->assertCount( 1, $this->topMenuChildGroups( $adminBar ) );
		$this->assertStringContainsString( '/wp-admin/user-edit.php?user_id=7', $this->nodeById( $adminBar, 'shield-meta-7' )[ 'title' ] );
		$this->assertNoIpNodes( $adminBar );
	}

	public function test_recent_user_login_is_escaped_in_the_html_title() :void {
		$markup = '<img src=x onerror=alert(1)>';
		$usersDb = new AdminBarUsersDbSpy( [
			[
				'user_id'       => 7,
				'last_login_at' => 1234,
				'ip'            => '203.0.113.7',
				'user_login'    => $markup,
			],
		] );
		$this->installController( true, true, [], $usersDb );

		// The admin bar prints node titles as HTML.
		$title = $this->nodeById( $this->buildAdminBar(), 'shield-meta-7' )[ 'title' ];
		$this->assertStringNotContainsString( $markup, $title );
		$this->assertStringContainsString( \htmlspecialchars( $markup, \ENT_QUOTES ), $title );
	}

	public function test_admin_bar_does_not_query_or_render_recent_users_on_non_plugin_pages() :void {
		$usersDb = new AdminBarUsersDbSpy( [
			[
				'user_id'       => 7,
				'last_login_at' => 1234,
				'ip'            => '203.0.113.7',
				'user_login'    => 'operator',
			],
		] );
		$this->installController( true, false, [], $usersDb, null );

		$adminBar = $this->buildAdminBar();

		$this->assertSame( 0, $usersDb->selectCalls );
		$this->assertSame( [], $this->topMenuChildGroups( $adminBar ) );
		$this->assertNull( $this->maybeNodeById( $adminBar, 'shield-meta-7' ) );
		$this->assertNoIpNodes( $adminBar );
	}

	private function buildAdminBar() :\WP_Admin_Bar {
		( new AdminBarMenuPublicPathTestSubject() )->execute();
		$this->assertCount( 1, $this->actions[ 'admin_bar_menu' ] ?? [] );

		$adminBar = new \WP_Admin_Bar();
		$this->actions[ 'admin_bar_menu' ][ 0 ]( $adminBar );

		return $adminBar;
	}

	private function assertTopNode(
		\WP_Admin_Bar $adminBar,
		string $expectedHref,
		string $expectedCounter,
		string $expectedCounterClass
	) :void {
		$topNodes = $this->topLevelNodes( $adminBar );
		$this->assertCount( 1, $topNodes );
		$this->assertSame( $expectedHref, $topNodes[ 0 ][ 'href' ] );
		$this->assertStringContainsString( $expectedCounter, $topNodes[ 0 ][ 'title' ] );
		$this->assertStringContainsString( $expectedCounterClass, $topNodes[ 0 ][ 'title' ] );
	}

	private function assertTopCounterLabel( \WP_Admin_Bar $adminBar, string $expectedCounter ) :void {
		$topNodes = $this->topLevelNodes( $adminBar );
		$this->assertCount( 1, $topNodes );
		$this->assertStringContainsString( $expectedCounter, $topNodes[ 0 ][ 'title' ] );
	}

	private function assertNoIpNodes( \WP_Admin_Bar $adminBar ) :void {
		$this->assertSame(
			[],
			\array_values( \array_filter(
				\array_column( $adminBar->nodes, 'id' ),
				static fn( string $id ) :bool => \strpos( $id, 'shield-ip-' ) === 0
			) )
		);
	}

	private function scanChildNodeIds( \WP_Admin_Bar $adminBar ) :array {
		return \array_values( \array_filter(
			\array_column( $adminBar->nodes, 'id' ),
			static fn( string $id ) :bool => \strpos( $id, 'shield-problems-scan-' ) === 0
		) );
	}

	private function topLevelNodes( \WP_Admin_Bar $adminBar ) :array {
		return \array_values( \array_filter(
			$adminBar->nodes,
			static fn( array $node ) :bool => !isset( $node[ 'parent' ] )
		) );
	}

	private function topMenuChildGroups( \WP_Admin_Bar $adminBar ) :array {
		$topNodes = $this->topLevelNodes( $adminBar );
		$this->assertCount( 1, $topNodes );
		$topNodeID = $topNodes[ 0 ][ 'id' ];

		return \array_values( \array_filter(
			$adminBar->nodes,
			static fn( array $node ) :bool => ( $node[ 'parent' ] ?? null ) === $topNodeID
		) );
	}

	private function maybeNodeById( \WP_Admin_Bar $adminBar, string $id ) :?array {
		foreach ( $adminBar->nodes as $node ) {
			if ( ( $node[ 'id' ] ?? null ) === $id ) {
				return $node;
			}
		}

		return null;
	}

	private function nodeById( \WP_Admin_Bar $adminBar, string $id ) :array {
		$node = $this->maybeNodeById( $adminBar, $id );
		$this->assertNotNull( $node, 'Admin bar node not found: '.$id );

		return $node;
	}

	/**
	 * @param list<array{key:string,count:int}> $scanRows the Actions Queue's scan rows
	 * @param array{critical:int,todo:int}|null $attentionCounts what the plugin's own pages count out as needing
	 *                                                           attention; null where it must never be asked for
	 */
	private function installController(
		bool $isPluginAdmin,
		bool $isPluginAdminPageRequest,
		array $scanRows,
		?AdminBarUsersDbSpy $usersDb = null,
		?array $attentionCounts = [ 'critical' => 0, 'todo' => 0 ]
	) :void {
		$usersDb = $usersDb ?? new AdminBarUsersDbSpy( [] );
		ServicesState::mergeItems( [
			'service_wpdb'    => $usersDb,
			'service_wpusers' => new AdminBarUsersServiceSpy(),
		] );

		$controller = new class( $isPluginAdmin, $isPluginAdminPageRequest, new AdminBarSiteQuerySpy( $scanRows, $attentionCounts ) ) extends Controller {
			public UnitTestPluginUrls $plugin_urls;
			public object $comps;
			public object $db_con;
			public object $labels;
			private bool $pluginAdmin;
			private bool $pluginAdminPageRequest;

			public function __construct( bool $pluginAdmin, bool $pluginAdminPageRequest, AdminBarSiteQuerySpy $siteQuery ) {
				$this->pluginAdmin = $pluginAdmin;
				$this->pluginAdminPageRequest = $pluginAdminPageRequest;
				$this->plugin_urls = new UnitTestPluginUrls();
				$this->labels = (object)[ 'Name' => 'Shield' ];
				$this->db_con = (object)[
					'user_meta' => new AdminBarTableSpy( 'shield_user_meta' ),
					'ips'       => new AdminBarTableSpy( 'shield_ips' ),
				];
				$this->comps = (object)[
					'site_query' => $siteQuery,
				];
			}

			public function isPluginAdmin() :bool {
				return $this->pluginAdmin;
			}

			public function isPluginAdminPageRequest() :bool {
				return $this->pluginAdminPageRequest;
			}

			public function prefix( string $suffix = '', string $glue = '-' ) :string {
				return 'shield'.( $suffix === '' ? '' : $glue.$suffix );
			}
		};

		PluginControllerInstaller::install( $controller );
	}

	/**
	 * The filter is expected to be given the site's own choice as its default, and returns $showMenu.
	 * @param string[] $dashboardDisplay
	 */
	private function installGateEnvironment(
		bool $showMenu,
		array $dashboardDisplay = [ EnumDashboardDisplay::NOTICES, EnumDashboardDisplay::ADMIN_BAR, EnumDashboardDisplay::DASHBOARD_WIDGET ]
	) :AdminBarSiteQuerySpy {
		Functions\expect( 'apply_filters' )
			->once()
			->with( 'shield/show_admin_bar_menu', \in_array( EnumDashboardDisplay::ADMIN_BAR, $dashboardDisplay, true ) )
			->andReturn( $showMenu );

		ServicesState::mergeItems( [
			'service_wpusers' => new AdminBarGateUsersSpy(),
		] );

		$siteQuery = new AdminBarSiteQuerySpy( [], null );
		$controller = new class( $siteQuery, $dashboardDisplay ) extends Controller {
			public object $comps;
			public object $opts;
			public object $this_req;

			public function __construct( AdminBarSiteQuerySpy $siteQuery, array $dashboardDisplay ) {
				$this->this_req = (object)[
					'is_force_off' => false,
					'wp_is_ajax'   => false,
				];
				$this->opts = new class( $dashboardDisplay ) {
					private array $dashboardDisplay;

					public function __construct( array $dashboardDisplay ) {
						$this->dashboardDisplay = $dashboardDisplay;
					}

					public function optGet( string $key ) {
						return $key === 'dashboard_display' ? $this->dashboardDisplay : null;
					}
				};
				$this->comps = (object)[
					'opts_lookup' => new OptsLookup(),
					'site_query'  => $siteQuery,
				];
			}

			public function isValidAdminArea( bool $checkUserPerms = false ) :bool {
				return true;
			}
		};

		PluginControllerInstaller::install( $controller );
		return $siteQuery;
	}

	/**
	 * @param array<string,int> $counts by scan row key
	 * @return list<array{key:string,count:int}>
	 */
	private function scanRows( array $counts ) :array {
		$rows = [];
		foreach ( $counts as $key => $count ) {
			$rows[] = [
				'key'   => $key,
				'count' => $count,
			];
		}
		return $rows;
	}
}

class AdminBarMenuPublicPathTestSubject extends AdminBarMenu {
	protected function canRun() :bool {
		return true;
	}
}

class AdminBarGateUsersSpy extends Users {

	public function isUserAdmin( $user = null ) {
		return true;
	}
}

class AdminBarSiteQuerySpy {

	public int $scanStateCalls = 0;

	/**
	 * @var list<array{key:string,count:int}>
	 */
	private array $scanRows;

	private ?array $attentionCounts;

	public function __construct( array $scanRows, ?array $attentionCounts ) {
		$this->scanRows = $scanRows;
		$this->attentionCounts = $attentionCounts;
	}

	public function scanState() :array {
		$this->scanStateCalls++;
		return [
			'rows' => $this->scanRows,
		];
	}

	public function attentionCounts() :array {
		if ( $this->attentionCounts === null ) {
			throw new \LogicException( 'What needs attention was worked out where only the scan count should be.' );
		}
		return $this->attentionCounts;
	}
}

class AdminBarTableSpy {

	private string $table;

	public function __construct( string $table ) {
		$this->table = $table;
	}

	public function getTable() :string {
		return $this->table;
	}
}

class AdminBarUsersDbSpy extends Db {

	public int $selectCalls = 0;

	private array $rows;

	public function __construct( array $rows ) {
		$this->rows = $rows;
	}

	public function getTable_Users() :string {
		return 'wp_users';
	}

	public function selectCustom( $query, $format = null ) {
		unset( $query, $format );
		$this->selectCalls++;
		return $this->rows;
	}
}

class AdminBarUsersServiceSpy extends Users {

	public function getAdminUrl_ProfileEdit( $user = null ) :string {
		return '/wp-admin/user-edit.php?user_id='.(int)$user;
	}
}

}
