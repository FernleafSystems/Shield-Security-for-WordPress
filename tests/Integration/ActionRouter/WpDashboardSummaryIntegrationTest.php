<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\{
	ActionProcessor,
	ActionResponse,
	Exceptions\UserAuthRequiredException
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\{
	MaintenanceIssueStateProvider,
	WpDashboardSummary
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class WpDashboardSummaryIntegrationTest extends ShieldIntegrationTestCase {

	private int $adminUserId;
	private array $optionsSnapshot = [];

	public function set_up() {
		parent::set_up();

		$this->requireDb( 'scans' );
		$this->requireDb( 'scan_results' );
		$this->requireDb( 'scan_result_items' );
		$this->requireDb( 'scan_result_item_meta' );
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [
			'admin_access_key',
			MaintenanceIssueStateProvider::OPT_KEY,
		] );

		$this->adminUserId = $this->loginAsSecurityAdmin();
		$this->enablePremiumCapabilities( [
			'scan_malware_local',
			'scan_vulnerabilities',
		] );

		self::con()->opts
			->optSet( 'enable_core_file_integrity_scan', 'Y' )
			->optSet( 'enable_wpvuln_scan', 'Y' )
			->optSet( 'enabled_scan_apc', 'Y' )
			->optSet( 'file_scan_areas', [ 'wp', 'malware_php' ] )
			->optSet(
				MaintenanceIssueStateProvider::OPT_KEY,
				( new MaintenanceIssueStateProvider() )->currentIssueIdentifiersByKey()
			)
			->store();

		\delete_site_transient( 'update_plugins' );
	}

	public function tear_down() {
		\delete_site_transient( 'update_plugins' );
		if ( static::con() !== null ) {
			$this->restoreSelectedOptions( $this->optionsSnapshot );
		}
		parent::tear_down();
	}

	private function processor() :ActionProcessor {
		return new ActionProcessor();
	}

	private function renderSummary() :ActionResponse {
		return $this->processor()->processAction( WpDashboardSummary::SLUG );
	}

	private function renderSummaryPayload() :array {
		$payload = $this->renderSummary()->payload();

		$this->assertArrayHasKey( 'render_data', $payload );
		$this->assertIsArray( $payload[ 'render_data' ] );
		$this->assertArrayHasKey( 'render_template', $payload );
		$this->assertArrayHasKey( 'render_output', $payload );
		$this->assertIsString( $payload[ 'render_output' ] );

		return $payload;
	}

	private function renderSummaryPayloadWithPluginAdminBypass() :array {
		$filter = self::con()->prefix( 'bypass_is_plugin_admin' );
		\add_filter( $filter, '__return_true', 1000 );

		try {
			return $this->renderSummaryPayload();
		}
		finally {
			\remove_filter( $filter, '__return_true', 1000 );
		}
	}

	private function renderSummaryData() :array {
		return $this->renderSummaryPayload()[ 'render_data' ];
	}

	private function expectedActionsQueueHref() :string {
		$entry = PluginNavs::defaultEntryForMode( PluginNavs::MODE_ACTIONS );
		return self::con()->plugin_urls->adminTopNav( $entry[ 'nav' ], $entry[ 'subnav' ] );
	}

	private function card( array $renderData ) :array {
		$this->assertNull( $renderData[ 'vars' ][ 'pointer' ] );
		$this->assertIsArray( $renderData[ 'vars' ][ 'card' ] );
		return $renderData[ 'vars' ][ 'card' ];
	}

	private function setPluginUpdateAvailable() :void {
		$updates = new \stdClass();
		$updates->response = [
			self::con()->base_file => (object)[
				'plugin'      => self::con()->base_file,
				'new_version' => self::con()->cfg->version().'.1',
			],
		];
		\set_site_transient( 'update_plugins', $updates );
	}

	private function ignoreCurrentMaintenanceIssues() :void {
		self::con()->opts
			->optSet(
				MaintenanceIssueStateProvider::OPT_KEY,
				( new MaintenanceIssueStateProvider() )->currentIssueIdentifiersByKey()
			)
			->store();
	}

	public function test_render_returns_the_dashboards_card() :void {
		$payload = $this->renderSummaryPayloadWithPluginAdminBypass();
		$card = $this->card( $payload[ 'render_data' ] );

		$this->assertSame( '/wpadmin/components/widget/dashboard_actions_queue.twig', $payload[ 'render_template' ] );
		$this->assertSame( $this->expectedActionsQueueHref(), $card[ 'launchpad' ][ 'queue_href' ] );
	}

	public function test_all_clear_renders_green_with_nothing_listed() :void {
		$this->ignoreCurrentMaintenanceIssues();

		$card = $this->card( $this->renderSummaryData() );

		$this->assertSame( 'good', $card[ 'dashboard_strip' ][ 'overall' ][ 'status' ] );
		$this->assertSame( [], $card[ 'launchpad' ][ 'items' ] );
	}

	public function test_scan_findings_are_listed_critical_from_the_shared_queue_builder() :void {
		$afsId = TestDataFactory::insertCompletedScan( 'afs' );
		TestDataFactory::insertScanResultMeta( $afsId, 'is_mal' );
		TestDataFactory::insertScanResultMeta( $afsId, 'is_mal' );

		$wpvId = TestDataFactory::insertCompletedScan( 'wpv' );
		TestDataFactory::insertScanResultMeta( $wpvId, 'is_vulnerable' );

		$card = $this->card( $this->renderSummaryData() );
		$items = $card[ 'launchpad' ][ 'items' ];

		$this->assertSame( 'critical', $card[ 'dashboard_strip' ][ 'overall' ][ 'status' ] );
		$this->assertSame( [ 2, 1 ], \array_column( $items, 'count' ) );
		$this->assertSame( [ 'critical', 'critical' ], \array_column( $items, 'severity' ) );
	}

	public function test_an_operational_to_do_is_listed_as_a_to_do() :void {
		$this->setPluginUpdateAvailable();

		$card = $this->card( $this->renderSummaryData() );

		$this->assertSame( 'warning', $card[ 'dashboard_strip' ][ 'overall' ][ 'status' ] );
		$this->assertNotEmpty( $card[ 'launchpad' ][ 'items' ] );
		$this->assertSame( [ 'warning' ], \array_unique( \array_column( $card[ 'launchpad' ][ 'items' ], 'severity' ) ) );
	}

	public function test_wp_admin_without_security_admin_feature_renders_actions_queue_link() :void {
		$this->setPluginUpdateAvailable();
		self::con()->opts
			->optSet( 'admin_access_key', '' )
			->store();
		\wp_set_current_user( $this->adminUserId );
		$this->setSecurityAdminContext( false );

		$forceNotPluginAdmin = static fn() :bool => false;
		\add_filter( self::con()->prefix( 'is_plugin_admin' ), $forceNotPluginAdmin, \PHP_INT_MAX );

		try {
			$payload = $this->renderSummaryPayload();
			$card = $this->card( $payload[ 'render_data' ] );
			$expectedHref = $this->expectedActionsQueueHref();
			$xpath = $this->dashboardWidgetXPath( $payload[ 'render_output' ] );

			$this->assertSame( $expectedHref, $card[ 'launchpad' ][ 'queue_href' ] );
			$this->assertSame(
				1,
				$xpath->query(
					'//a[@href='.$this->xpathLiteral( $expectedHref ).' and contains(concat(" ", normalize-space(@class), " "), " shield-dashboard-widget__cta ")]'
				)->length
			);
		}
		finally {
			\remove_filter( self::con()->prefix( 'is_plugin_admin' ), $forceNotPluginAdmin, \PHP_INT_MAX );
		}
	}

	/**
	 * Without a Security Admin session, the widget only points to Shield: nothing of what's waiting is shown.
	 */
	public function test_wp_admin_without_security_admin_session_receives_only_a_pointer() :void {
		$afsId = TestDataFactory::insertCompletedScan( 'afs' );
		TestDataFactory::insertScanResultMeta( $afsId, 'is_mal' );
		TestDataFactory::insertScanResultMeta( $afsId, 'is_mal' );

		self::con()->opts
			->optSet( 'admin_access_key', \wp_hash_password( 'dashboard-widget-pin' ) )
			->store();
		\wp_set_current_user( $this->adminUserId );
		$this->setSecurityAdminContext( false );

		$forceNotPluginAdmin = static fn() :bool => false;
		\add_filter( self::con()->prefix( 'is_plugin_admin' ), $forceNotPluginAdmin, \PHP_INT_MAX );

		try {
			$payload = $this->renderSummaryPayload();
			$vars = $payload[ 'render_data' ][ 'vars' ];
			$expectedHref = self::con()->plugin_urls->adminHome();
			$xpath = $this->dashboardWidgetXPath( $payload[ 'render_output' ] );

			$this->assertNull( $vars[ 'card' ] );
			$this->assertSame( $expectedHref, $vars[ 'pointer' ][ 'href' ] );
			$this->assertSame( 1, $xpath->query( '//a[@href='.$this->xpathLiteral( $expectedHref ).']' )->length );
			$this->assertSame( 1, $xpath->query( '//a' )->length );
			foreach ( [ 'shield-dashboard-widget__items', 'shield-dashboard-widget__count', 'shield-dashboard-widget__summaries' ] as $class ) {
				$this->assertSame(
					0,
					$xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")]' )->length
				);
			}
		}
		finally {
			\remove_filter( self::con()->prefix( 'is_plugin_admin' ), $forceNotPluginAdmin, \PHP_INT_MAX );
		}
	}

	private function dashboardWidgetXPath( string $html ) :\DOMXPath {
		$dom = new \DOMDocument();
		$previous = \libxml_use_internal_errors( true );
		try {
			$dom->loadHTML( '<?xml encoding="utf-8" ?><div>'.$html.'</div>', \LIBXML_HTML_NOIMPLIED | \LIBXML_HTML_NODEFDTD );
		}
		finally {
			\libxml_clear_errors();
			\libxml_use_internal_errors( $previous );
		}
		return new \DOMXPath( $dom );
	}

	private function xpathLiteral( string $value ) :string {
		return \strpos( $value, "'" ) !== false
			? 'concat(\''.implode( '\',"\'",\'', \explode( "'", $value ) ).'\')'
			: '\''.$value.'\'';
	}

	public function test_non_admin_user_cannot_render_dashboard_summary() :void {
		$subscriberId = self::factory()->user->create( [
			'role' => 'subscriber',
		] );
		\wp_set_current_user( $subscriberId );

		$this->expectException( UserAuthRequiredException::class );

		$this->renderSummary();
	}
}
