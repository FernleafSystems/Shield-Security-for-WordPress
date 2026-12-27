<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\{
	Actions\InvestigationTableAction,
	Actions\Render\PluginAdminPages\InvestigateByUserPanelBody,
	Constants
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ReqLogs\Ops\Handler as ReqLogsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter\Support\{
	PluginAdminRouteRenderAssertions
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class InvestigateByUserPageIntegrationTest extends ShieldIntegrationTestCase {

	use PluginAdminRouteRenderAssertions;

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'ips' );
		$this->requireDb( 'req_logs' );
		$this->requireDb( 'user_meta' );

		$this->loginAsSecurityAdmin();
		$this->requireController()->this_req->wp_is_ajax = false;
	}

	private function renderByUserPage( string $lookup = '' ) :array {
		return $this->renderPluginAdminRoutePayload(
			PluginNavs::NAV_ACTIVITY,
			PluginNavs::SUBNAV_ACTIVITY_BY_USER,
			$lookup !== '' ? [ 'user_lookup' => $lookup ] : []
		);
	}

	private function renderByUserPanelBody( string $lookup = '' ) :array {
		$params = [
			Constants::NAV_ID     => PluginNavs::NAV_ACTIVITY,
			Constants::NAV_SUB_ID => PluginNavs::SUBNAV_ACTIVITY_BY_USER,
		];
		if ( $lookup !== '' ) {
			$params[ 'user_lookup' ] = $lookup;
		}
		return $this->processActionPayloadWithAdminBypass( InvestigateByUserPanelBody::SLUG, $params );
	}

	private function seedRequestLogForUser( int $userId, string $ip = '198.51.100.24' ) :void {
		$ipRecord = TestDataFactory::createIpRecord( $ip );

		$record = self::con()->db_con->req_logs->getRecord();
		$record->req_id = \substr( \wp_generate_uuid4(), 0, 10 );
		$record->ip_ref = $ipRecord->id;
		$record->uid = $userId;
		$record->type = ReqLogsHandler::TYPE_HTTP;
		$record->path = '/integration/investigate-by-user';
		$record->verb = 'GET';
		$record->code = 403;
		$record->offense = true;
		$record->meta = [
			'query' => 'from=integration',
		];

		self::con()->db_con->req_logs->getQueryInserter()->insert( $record );
	}

	public function test_valid_lookup_renders_three_investigation_tables_with_expected_types() :void {
		$userId = \get_current_user_id();
		$this->assertGreaterThan( 0, $userId );
		$this->seedRequestLogForUser( $userId );

		$renderData = (array)( $this->renderByUserPanelBody( (string)$userId )[ 'render_data' ] ?? [] );
		$vars = (array)( $renderData[ 'vars' ] ?? [] );
		$tables = (array)( $vars[ 'tables' ] ?? [] );
		$this->assertSame( true, $renderData[ 'flags' ][ 'has_lookup' ] ?? null );
		$this->assertSame( true, $renderData[ 'flags' ][ 'has_subject' ] ?? null );
		$this->assertSame( 'timeline', \array_key_first( $vars[ 'tabs' ] ) );
		$this->assertTrue( $vars[ 'tabs' ][ 'timeline' ][ 'is_active' ] );
		$this->assertFalse( $vars[ 'tabs' ][ 'overview' ][ 'is_active' ] );
		$this->assertSame( $vars[ 'tabs' ][ 'timeline' ][ 'nav_id' ], $vars[ 'rail_nav_items' ][ 0 ][ 'id' ] );
		$this->assertTrue( $vars[ 'rail_nav_items' ][ 0 ][ 'is_focus' ] );
		$this->assertArrayNotHasKey( 'back_to_investigate', $renderData[ 'hrefs' ] ?? [] );
		$this->assertArrayNotHasKey( 'back_to_investigate', $renderData[ 'strings' ] ?? [] );
		$this->assertSame( 'sessions', (string)( $tables[ 'sessions' ][ 'table_type' ] ?? '' ) );
		$this->assertSame( 'activity', (string)( $tables[ 'activity' ][ 'table_type' ] ?? '' ) );
		$this->assertSame( 'traffic', (string)( $tables[ 'requests' ][ 'table_type' ] ?? '' ) );
		$this->assertSame( 'user', (string)( $tables[ 'sessions' ][ 'subject_type' ] ?? '' ) );
		$this->assertSame( $userId, (int)( $tables[ 'sessions' ][ 'subject_id' ] ?? 0 ) );
		$this->assertFalse( (bool)( $tables[ 'sessions' ][ 'show_header' ] ?? true ) );
		$this->assertFalse( (bool)( $tables[ 'activity' ][ 'show_header' ] ?? true ) );
		$this->assertFalse( (bool)( $tables[ 'requests' ][ 'show_header' ] ?? true ) );
		$this->assertArrayNotHasKey( 'full_log_href', $tables[ 'sessions' ] ?? [] );
		$this->assertArrayNotHasKey( 'full_log_href', $tables[ 'activity' ] ?? [] );
		$this->assertArrayNotHasKey( 'full_log_href', $tables[ 'requests' ] ?? [] );

		$routePayload = $this->renderByUserPage( (string)$userId );
		$this->assertRouteRenderOutputHealthy( $routePayload, 'activity by-user route' );
		$this->assertPluginAdminShellRouteState( $routePayload, PluginNavs::SUBNAV_ACTIVITY_BY_USER );
	}

	public function test_panel_timeline_identifies_the_resolved_user_and_site_and_formats_only_allowed_event_details() :void {
		$this->requireDb( 'activity_logs_meta' );
		$logs = $this->requireDb( 'activity_logs' );
		\update_option( 'timezone_string', 'Asia/Tokyo' );
		$userId = self::factory()->user->create( [ 'user_login' => 'delivery-editor', 'user_registered' => '2020-01-01 00:00:00' ] );
		$admin = \wp_get_current_user();
		$events = [
			'post_updated'                  => [ 'uid' => $userId, 'title' => 'Delivery &amp; returns', 'type' => 'page' ],
			'user_email_updated'            => [ 'uid' => $admin->ID, 'subject_user_id' => $userId, 'email' => 'excluded@example.org' ],
			'plugin_upgraded'               => [ 'uid' => $userId, 'plugin' => 'delivery/options.php', 'from' => 'excluded@example.org' ],
			'theme_file_edited'             => [ 'uid' => $userId, 'theme' => 'shopfront', 'file' => 'excluded@example.org' ],
			'plugin_activated'              => [ 'uid' => $userId, 'name' => 'Orders &amp; stock', 'plugin' => 'excluded@example.org' ],
			'user_password_reset_requested' => [ 'subject_user_id' => $userId, 'requested_login' => 'excluded@example.org' ],
			'user_password_reset'           => [ 'subject_user_id' => $userId ],
			'user_login'                    => [ 'user_login' => 'delivery-editor', 'uid' => $userId ],
			'2fa_verify_success'            => [ 'subject_user_id' => $userId ],
		];
		$ts = \strtotime( '2026-01-01 15:00:00 UTC' );
		foreach ( $events as $slug => $meta ) {
			$request = TestDataFactory::insertRequestLog( '203.0.113.44', [ 'uid' => $admin->ID ] );
			$id = TestDataFactory::insertActivityLogForRequest( $request, $slug );
			$logs->getQueryUpdater()->updateById( $id, [ 'updated_at' => $ts-- ] );
			foreach ( $meta as $key => $value ) {
				TestDataFactory::insertActivityLogMeta( $id, $key, (string)$value );
			}
		}

		$vars = $this->renderByUserPanelBody( 'delivery-editor' )[ 'render_data' ][ 'vars' ];
		$action = \json_decode( $vars[ 'timeline' ][ 'action_attr' ], true, 512, \JSON_THROW_ON_ERROR );
		$this->assertSame( $userId, $action[ 'subject_id' ] );
		$this->assertSame( \get_current_blog_id(), $action[ 'site_id' ] );
		$this->assertSame( InvestigationTableAction::SLUG, $action[ 'ex' ] );
		$page = $this->processActionPayloadWithAdminBypass( $action[ 'ex' ], $action );
		$rows = \array_column( $page[ 'entries' ], null, 'event_slug' );
		$this->assertSame( \array_keys( $events ), \array_keys( $rows ) );
		$this->assertSame( '00:00', $rows[ 'post_updated' ][ 'time' ] );
		$this->assertSame( '23:59', $rows[ 'user_email_updated' ][ 'time' ] );
		$this->assertNotSame( $rows[ 'post_updated' ][ 'day' ], $rows[ 'user_email_updated' ][ 'day' ] );
		$this->assertStringContainsString( 'Delivery & returns', $rows[ 'post_updated' ][ 'action' ] );
		$this->assertStringContainsString( 'delivery/options.php', $rows[ 'plugin_upgraded' ][ 'action' ] );
		$this->assertStringContainsString( 'shopfront', $rows[ 'theme_file_edited' ][ 'action' ] );
		$this->assertStringContainsString( 'Orders & stock', $rows[ 'plugin_activated' ][ 'action' ] );
		$this->assertStringContainsString( $admin->user_login, $rows[ 'user_email_updated' ][ 'context' ] );
		$this->assertStringContainsString( 'delivery-editor', $rows[ 'user_email_updated' ][ 'affected' ] );
		$this->assertStringContainsString( 'Requester unknown', $rows[ 'user_password_reset_requested' ][ 'context' ] );
		$this->assertStringContainsString( 'completed', $rows[ 'user_password_reset' ][ 'action' ] );
		$this->assertStringContainsString( 'username', $rows[ 'user_login' ][ 'context' ] );
		$this->assertStringContainsString( 'unconfirmed', $rows[ 'user_login' ][ 'action' ] );
		$this->assertStringNotContainsString( 'Logged in', $rows[ '2fa_verify_success' ][ 'action' ] );
		$this->assertSame( '203.0.113.44', $rows[ 'post_updated' ][ 'ip' ] );
		$this->assertSame( self::con()->plugin_urls->investigateByIp( '203.0.113.44' ), $rows[ 'post_updated' ][ 'ip_href' ] );
		$this->assertStringNotContainsString( 'excluded@example.org', \wp_json_encode( $page ) );
	}

	public function test_no_lookup_route_preloads_user_panel_lookup_form() :void {
		$routePayload = $this->renderByUserPage();
		$this->assertRouteRenderOutputHealthy( $routePayload, 'activity by-user route without lookup' );
		$this->assertPluginAdminShellRouteState( $routePayload, PluginNavs::SUBNAV_ACTIVITY_BY_USER );
	}

	public function test_ip_panel_renders_card_wrapper_status_and_counts_for_related_ip() :void {
		$userId = \get_current_user_id();
		$this->assertGreaterThan( 0, $userId );
		$this->seedRequestLogForUser( $userId, '203.0.113.88' );

		$renderData = (array)( $this->renderByUserPanelBody( (string)$userId )[ 'render_data' ] ?? [] );
		$this->assertSame( true, $renderData[ 'flags' ][ 'has_lookup' ] ?? null );
		$this->assertSame( true, $renderData[ 'flags' ][ 'has_subject' ] ?? null );
		$relatedIps = \array_values(
			\array_filter(
				(array)( $renderData[ 'vars' ][ 'related_ips' ] ?? [] ),
				static fn( $card ) :bool => \is_array( $card ) && ( $card[ 'ip' ] ?? '' ) === '203.0.113.88'
			)
		);
		$this->assertCount( 1, $relatedIps );

		$relatedIp = $relatedIps[ 0 ];
		$this->assertGreaterThanOrEqual( 1, (int)( $relatedIp[ 'requests_count' ] ?? 0 ) );
		$this->assertSame( 'critical', (string)( $relatedIp[ 'status' ] ?? '' ) );

		$query = [];
		\parse_str( (string)\parse_url( (string)( $relatedIp[ 'investigate_href' ] ?? '' ), \PHP_URL_QUERY ), $query );
		$this->assertSame( PluginNavs::SUBNAV_ACTIVITY_BY_IP, (string)( $query[ Constants::NAV_SUB_ID ] ?? '' ) );
		$this->assertSame( '203.0.113.88', (string)( $query[ 'analyse_ip' ] ?? '' ) );
	}

	public function test_lookup_form_includes_route_preservation_contract() :void {
		$renderData = (array)( $this->renderByUserPanelBody()[ 'render_data' ] ?? [] );
		$this->assertSame( PluginNavs::SUBNAV_ACTIVITY_BY_USER, (string)( $renderData[ 'vars' ][ 'lookup_route' ][ Constants::NAV_SUB_ID ] ?? '' ) );
		$this->assertSame( 'shield-investigate-user-lookup-user_lookup-control', (string)( $renderData[ 'vars' ][ 'lookup_field' ][ 'control_id' ] ?? '' ) );
	}

	public function test_panel_body_action_preserves_user_render_contract() :void {
		$userId = \get_current_user_id();
		$this->assertGreaterThan( 0, $userId );
		$this->seedRequestLogForUser( $userId );

		$panelPayload = $this->renderByUserPanelBody( (string)$userId );
		$this->assertRouteRenderOutputHealthy(
			$panelPayload,
			'investigate by-user panel body action'
		);

		$this->assertSame( '/wpadmin/components/investigate/user_body.twig', (string)( $panelPayload[ 'render_template' ] ?? '' ) );
		$this->assertSame(
			[
				'has_subject'       => true,
				'has_lookup'        => true,
				'subject_not_found' => false,
			],
			\array_intersect_key(
				(array)( $panelPayload[ 'render_data' ][ 'flags' ] ?? [] ),
				[
					'has_subject'       => true,
					'has_lookup'        => true,
					'subject_not_found' => true,
				]
			)
		);
		$this->assertArrayHasKey( 'tables', (array)( $panelPayload[ 'render_data' ][ 'vars' ] ?? [] ) );
	}
}
