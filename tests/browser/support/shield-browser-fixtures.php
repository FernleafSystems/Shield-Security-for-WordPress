<?php declare( strict_types=1 );

use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\BrowserFixtureRegistry;

\add_filter( 'shield/central/enabled', static function ( bool $enabled ) :bool {
	return $enabled || (bool)\get_option( 'shield_browser_fixture_central_enabled', false );
} );

\add_action( 'after_setup_theme', static function () :void {
	$timing = \get_option( 'shield_browser_notbot_timing', false );
	if ( $timing !== false && \function_exists( 'shield_security_get_plugin' ) ) {
		$controller = \shield_security_get_plugin()->getController();
		$cfg = $controller->cfg;
		$config = $cfg->configuration;
		$defs = $config->defs;
		$originalTiming = $defs[ 'silentcaptcha_refresh_seconds' ] ?? null;
		$defs[ 'silentcaptcha_refresh_seconds' ] = $timing;
		$config->defs = $defs;
		$cfg->configuration = $config;
		// Keep the fixture override out of Shield's configuration cache on shutdown.
		\add_action( $controller->prefix( 'pre_plugin_shutdown' ), static function () use ( $cfg, $originalTiming ) :void {
			$config = $cfg->configuration;
			$defs = $config->defs;
			$defs[ 'silentcaptcha_refresh_seconds' ] = $originalTiming;
			$config->defs = $defs;
			$cfg->configuration = $config;
		}, \PHP_INT_MIN );
	}
} );

// Before Shield's own IP block response (init priority 3), so any block page can be shown to a blocked visitor.
\add_action( 'init', 'shield_browser_fixture_display_block_page', 0 );

/**
 * Block pages are internal to Shield. Browser tests open a specific one through this test-site-only route.
 */
function shield_browser_fixture_display_block_page() :void {
	$renderSlug = \sanitize_key( (string)( $_GET[ 'shield_browser_block_page' ] ?? '' ) );
	if ( $renderSlug === '' || !\function_exists( 'shield_security_get_plugin' ) ) {
		return;
	}
	$displayBlockPage = \FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\FullPageDisplay\DisplayBlockPage::class;
	if ( \in_array( $renderSlug, $displayBlockPage::allowedRenderSlugs(), true ) ) {
		\shield_security_get_plugin()->getController()->action_router->action( $displayBlockPage, [
			'render_slug' => $renderSlug,
		] );
	}
}

\add_filter( 'pre_http_request', 'shield_browser_fixture_filelocker_api_response', 10, 3 );
// A browser test site never calls the live services: any request to them that no fixture answered fails at once.
\add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	return $pre === false && \preg_match( '#^https?://([^/:]+\.)?(getshieldsecurity\.com|aptoweb\.com|orlesecurity\.com|wphashes\.com|icontrolwp\.com)(:\d+)?(/|$)#i', (string)$url ) === 1
		? new \WP_Error( 'shield_browser_fixture', 'No live services from a browser test site.' )
		: $pre;
}, 100, 3 );
\add_filter( 'pre_wp_mail', 'shield_browser_fixture_login_guard_mail_capture', 10, 2 );
\add_action( 'shield/event', 'shield_browser_fixture_login_guard_event_capture', 10, 3 );
\add_action( 'after_setup_theme', 'shield_browser_fixture_force_restrictions', \PHP_INT_MIN );
\add_action( 'wp_ajax_nopriv_shield_browser_third_party_ping', 'shield_browser_fixture_third_party_ping' );

function shield_browser_fixture_third_party_ping() :void {
	\wp_send_json( [
		'ok'      => true,
		'fixture' => 'third-party-ajax',
	] );
}

function shield_browser_fixture_force_restrictions() :void {
	if ( !\in_array( 'Y', [
			\get_option( 'shield_browser_fixture_security_admin_force_restrictions' ),
			\get_option( 'shield_browser_fixture_force_restrictions' ),
		], true )
		 || !\function_exists( 'shield_security_get_plugin' )
	) {
		return;
	}

	$plugin = \shield_security_get_plugin();
	$controller = \is_object( $plugin ) && \method_exists( $plugin, 'getController' )
		? $plugin->getController()
		: null;
	if ( \is_object( $controller ) && isset( $controller->this_req ) ) {
		$controller->this_req->request_bypasses_all_restrictions = false;
		$controller->this_req->request_subject_to_shield_restrictions = true;
	}
}

\add_action( 'rest_api_init', static function () :void {
	\register_rest_route( 'shield-browser-test/v1', '/fixture', [
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => static function ( \WP_REST_Request $request ) :\WP_REST_Response {
			try {
				$token = (string)$request->get_header( 'X-Shield-Browser-Fixture-Token' );
				$storedToken = \is_file( WP_CONTENT_DIR.'/.shield-browser-fixture-token' )
					? (string)\file_get_contents( WP_CONTENT_DIR.'/.shield-browser-fixture-token' )
					: '';
				if ( $token === '' || $storedToken === '' || !\hash_equals( \trim( $storedToken ), $token ) ) {
					return shield_browser_fixture_error_response( 'forbidden', 'Invalid browser fixture token.', 403 );
				}

				$params = $request->get_json_params();
				$params = \is_array( $params ) ? $params : [];
				$fixture = \trim( (string)( $params[ 'fixture' ] ?? '' ) );
				$action = \trim( (string)( $params[ 'action' ] ?? '' ) );
				$args = $params[ 'args' ] ?? [];
				$args = \is_array( $args ) ? \array_values( \array_filter(
					$args,
					static fn( $value ) :bool => \is_string( $value ) && $value !== ''
				) ) : [];

				if ( $fixture === '' || $action === '' ) {
					return shield_browser_fixture_error_response( 'invalid_request', 'Fixture and action are required.', 400 );
				}
				$allowedActions = shield_browser_fixture_allowed_actions();
				if ( !isset( $allowedActions[ $fixture ] ) ) {
					return shield_browser_fixture_error_response( 'invalid_fixture', 'Unknown browser fixture.', 400 );
				}
				if ( !\in_array( $action, $allowedActions[ $fixture ], true ) ) {
					return shield_browser_fixture_error_response( 'invalid_action', 'Unknown browser fixture action.', 400 );
				}

				shield_browser_fixture_require_helpers();
				return shield_browser_fixture_success_response(
					$fixture,
					$action,
					BrowserFixtureRegistry::run( $fixture, $action, $args )
				);
			}
			catch ( \Throwable $throwable ) {
				return shield_browser_fixture_error_response(
					'fixture_error',
					$throwable->getMessage(),
					500
				);
			}
		},
	] );
} );

/**
 * @param mixed                $preempt
 * @param array<string,mixed>  $args
 * @return mixed
 */
function shield_browser_fixture_filelocker_api_response( $preempt, array $args, string $url ) {
	if ( \strpos( $url, '/filelocker/' ) === false ) {
		return $preempt;
	}

	$mock = \get_option( 'shield_browser_fixture_filelocker_api', [] );
	if ( !\is_array( $mock ) || ( $mock[ 'enabled' ] ?? false ) !== true ) {
		return $preempt;
	}

	if ( \strpos( $url, '/filelocker/ciphers' ) !== false ) {
		$ciphers = \is_array( $mock[ 'ciphers' ] ?? null ) ? \array_values( \array_filter(
			$mock[ 'ciphers' ],
			static fn( $cipher ) :bool => \is_string( $cipher ) && $cipher !== ''
		) ) : [];
		if ( $ciphers === [] ) {
			return $preempt;
		}
		return shield_browser_fixture_http_response( [
			'ciphers' => $ciphers,
		] );
	}

	if ( \strpos( $url, '/filelocker/public_key' ) !== false ) {
		$publicKey = (string)( $mock[ 'public_key' ] ?? '' );
		if ( $publicKey === '' ) {
			return $preempt;
		}
		return shield_browser_fixture_http_response( [
			'key_id'  => (int)( $mock[ 'key_id' ] ?? 9001 ),
			'pub_key' => $publicKey,
		] );
	}

	if ( \strpos( $url, '/filelocker/decrypt' ) !== false ) {
		$originalContent = $mock[ 'original_content' ] ?? null;
		if ( !\is_string( $originalContent ) || $originalContent === '' ) {
			return $preempt;
		}
		return shield_browser_fixture_http_response( [
			'error_code'  => 0,
			'opened_data' => \base64_encode( $originalContent ),
		] );
	}

	return $preempt;
}

/**
 * @param array<string,mixed> $body
 * @return array<string,mixed>
 */
function shield_browser_fixture_http_response( array $body ) :array {
	return [
		'headers'  => [],
		'body'     => \wp_json_encode( $body ),
		'response' => [
			'code'    => 200,
			'message' => 'OK',
		],
		'cookies'  => [],
		'filename' => null,
	];
}

function shield_browser_fixture_login_guard_runtime_option_key() :string {
	return 'shield_browser_fixture_login_guard_core_runtime';
}

function shield_browser_fixture_login_guard_runtime() :array {
	$runtime = \get_option( shield_browser_fixture_login_guard_runtime_option_key(), [] );
	return \is_array( $runtime ) ? $runtime : [];
}

function shield_browser_fixture_login_guard_store_runtime( array $runtime ) :void {
	\update_option( shield_browser_fixture_login_guard_runtime_option_key(), $runtime, false );
}

/**
 * @param mixed $preempt
 * @param array<string,mixed> $atts
 * @return mixed
 */
function shield_browser_fixture_login_guard_mail_capture( $preempt, array $atts ) {
	$runtime = shield_browser_fixture_login_guard_runtime();
	if ( ( $runtime[ 'capture_mail' ] ?? false ) !== true ) {
		return $preempt;
	}

	$mails = \is_array( $runtime[ 'mails' ] ?? null ) ? $runtime[ 'mails' ] : [];
	$to = $atts[ 'to' ] ?? [];
	$to = \is_array( $to ) ? \array_values( \array_map( 'strval', $to ) ) : [ (string)$to ];
	$mails[] = [
		'to'               => \array_values( \array_filter( $to ) ),
		'auto_login_query' => shield_browser_fixture_login_guard_auto_login_query(
			(string)( $atts[ 'message' ] ?? '' )
		),
	];
	$runtime[ 'mails' ] = $mails;
	shield_browser_fixture_login_guard_store_runtime( $runtime );

	return true;
}

/**
 * @param mixed $meta
 * @param mixed $def
 */
function shield_browser_fixture_login_guard_event_capture( $event, $meta = [], $def = [] ) :void {
	unset( $meta, $def );
	$runtime = shield_browser_fixture_login_guard_runtime();
	if ( ( $runtime[ 'capture_events' ] ?? false ) !== true ) {
		return;
	}

	$events = \is_array( $runtime[ 'events' ] ?? null ) ? $runtime[ 'events' ] : [];
	$events[] = (string)$event;
	$runtime[ 'events' ] = $events;
	shield_browser_fixture_login_guard_store_runtime( $runtime );
}

function shield_browser_fixture_login_guard_auto_login_query( string $message ) :array {
	$message = \html_entity_decode( $message, \ENT_QUOTES | \ENT_HTML5, 'UTF-8' );
	\preg_match_all( '#https?://[^"\'<>\s]+#', $message, $matches );

	foreach ( $matches[ 0 ] ?? [] as $url ) {
		$query = [];
		\parse_str( (string)\wp_parse_url( $url, \PHP_URL_QUERY ), $query );
		if ( (string)( $query[ 'ex' ] ?? '' ) === 'mfa_email_auto_login' ) {
			return $query;
		}
	}

	return [];
}

/**
 * @return array<string,list<string>>
 */
function shield_browser_fixture_allowed_actions() :array {
	return [
		'__all__' => [ 'cleanup' ],
		'actions-queue' => [ 'seed', 'cleanup', 'inspect' ],
		'central' => [ 'reset', 'issue-token', 'revoke-connection', 'inspect', 'cleanup' ],
		'scan-progress' => [ 'render' ],
		'dashboard-activity' => [ 'seed', 'cleanup' ],
		'dashboard-defaults' => [ 'seed', 'cleanup', 'inspect', 'reset-defaults', 'prepare-actions-all-clear', 'prepare-maintenance-warning' ],
		'firewall-rules' => [ 'seed', 'cleanup', 'inspect' ],
		'import-export-file' => [ 'seed', 'cleanup' ],
		'import-export-network' => [ 'seed', 'cleanup' ],
		'ip-analysis-activity-meta' => [ 'seed', 'cleanup', 'inspect' ],
		'ip-detect-background' => [ 'seed', 'cleanup' ],
		'ip-rules-table' => [ 'seed', 'cleanup', 'inspect' ],
		'license-clear' => [ 'seed', 'cleanup', 'inspect' ],
		'live-traffic-toggle' => [ 'seed', 'cleanup', 'inspect' ],
		'login-guard-core' => [ 'seed', 'cleanup', 'inspect' ],
		'mainwp-sites' => [ 'seed', 'cleanup' ],
		'mfa-profile' => [ 'seed', 'cleanup', 'inspect' ],
		'notbot-altcha' => [ 'seed', 'cleanup', 'inspect', 'mode', 'add-ip', 'timing' ],
		'plugin-disabled' => [ 'seed', 'cleanup', 'inspect' ],
		'public-block-recovery' => [ 'seed', 'cleanup' ],
		'report-email-hold' => [ 'seed', 'cleanup', 'inspect' ],
		'security-admin' => [ 'seed', 'cleanup', 'inspect' ],
		'security-headers' => [ 'seed', 'cleanup' ],
		'setup-guide-state' => [ 'seed', 'cleanup' ],
		'unlicensed' => [ 'seed', 'cleanup' ],
		'user-ui-state' => [ 'reset' ],
		'user-timeline' => [ 'seed', 'cleanup' ],
	];
}

function shield_browser_fixture_require_helpers() :void {
	$pluginRoot = WP_PLUGIN_DIR.'/wp-simple-firewall';
	foreach ( [
		'tests/Helpers/RuntimeTestState.php',
		'tests/Helpers/TestDataFactory.php',
		'tests/Helpers/FirewallRulesFixture.php',
		'tests/Helpers/BrowserFixtureRegistry.php',
		'tests/Helpers/ActionRouter/PluginAdminRouteRuntime.php',
		'tests/Helpers/ActionRouter/ActionsQueueRuntimeProbe.php',
		'tests/Helpers/ActionRouter/ActionsQueueFixtureBuilder.php',
		'tests/Helpers/ActionRouter/CentralFixtureBuilder.php',
		'tests/Helpers/ActionRouter/RawOptionStoreSnapshot.php',
		'tests/Helpers/ActionRouter/DashboardActivityFixtureBuilder.php',
		'tests/Helpers/ActionRouter/DashboardDefaultsFixtureBuilder.php',
		'tests/Helpers/ActionRouter/FirewallRulesFixtureBuilder.php',
		'tests/Helpers/ActionRouter/ImportExportFileFixtureBuilder.php',
		'tests/Helpers/ActionRouter/ImportExportNetworkFixtureBuilder.php',
		'tests/Helpers/ActionRouter/IpAnalysisActivityMetaFixtureBuilder.php',
		'tests/Helpers/ActionRouter/IpDetectBackgroundFixtureBuilder.php',
		'tests/Helpers/ActionRouter/IpRulesTableFixtureBuilder.php',
		'tests/Helpers/ActionRouter/LicenseClearFixtureBuilder.php',
		'tests/Helpers/ActionRouter/LiveTrafficToggleFixtureBuilder.php',
		'tests/Helpers/ActionRouter/LoginGuardCoreFixtureBuilder.php',
		'tests/Helpers/ActionRouter/MainwpSitesFixtureBuilder.php',
		'tests/Helpers/ActionRouter/MfaProfileFixtureBuilder.php',
		'tests/Helpers/ActionRouter/NotBotAltchaFixtureBuilder.php',
		'tests/Helpers/ActionRouter/PublicBlockRecoveryFixtureBuilder.php',
		'tests/Helpers/ActionRouter/ReportEmailHoldFixtureBuilder.php',
		'tests/Helpers/ActionRouter/SecurityAdminFixtureBuilder.php',
		'tests/Helpers/ActionRouter/SecurityHeadersFixtureBuilder.php',
		'tests/Helpers/ActionRouter/SetupGuideStateFixtureBuilder.php',
		'tests/Helpers/ActionRouter/UnlicensedFixtureBuilder.php',
		'tests/Helpers/ActionRouter/UserUiStateFixtureBuilder.php',
		'tests/Helpers/ActionRouter/UserTimelineFixtureBuilder.php',
	] as $relativePath ) {
		require_once $pluginRoot.'/'.$relativePath;
	}
}

/**
 * @param array<string,mixed> $data
 */
function shield_browser_fixture_success_response(
	string $fixture,
	string $action,
	array $data
) :\WP_REST_Response {
	return new \WP_REST_Response( [
		'ok'      => true,
		'fixture' => $fixture,
		'action'  => $action,
		'data'    => $data,
	] );
}

function shield_browser_fixture_error_response( string $errorCode, string $errorMessage, int $status ) :\WP_REST_Response {
	return new \WP_REST_Response( [
		'ok'    => false,
		'error' => [
			'code'    => $errorCode,
			'message' => $errorMessage,
		],
	], $status );
}

function shield_browser_fixture_mainwp_option_key() :string {
	return 'shield_browser_fixture_mainwp_sites';
}

function shield_browser_fixture_mainwp_runtime() :array {
	$state = \get_option( shield_browser_fixture_mainwp_option_key(), [] );
	if ( !\is_array( $state ) ) {
		return [];
	}

	$runtime = $state[ 'runtime' ] ?? [];
	return \is_array( $runtime ) ? $runtime : [];
}

function shield_browser_fixture_mainwp_active() :bool {
	$runtime = shield_browser_fixture_mainwp_runtime();
	return !empty( $runtime[ 'child_key' ] ) && !empty( $runtime[ 'sites' ] );
}

function shield_browser_fixture_mainwp_page() :string {
	$runtime = shield_browser_fixture_mainwp_runtime();
	return \is_string( $runtime[ 'page' ] ?? null ) ? $runtime[ 'page' ] : 'Extensions-Wp-Simple-Firewall';
}

function shield_browser_fixture_mainwp_child_file() :string {
	$runtime = shield_browser_fixture_mainwp_runtime();
	return \is_string( $runtime[ 'child_file' ] ?? null ) ? $runtime[ 'child_file' ] : '';
}

function shield_browser_fixture_mainwp_child_key() :string {
	$runtime = shield_browser_fixture_mainwp_runtime();
	return \is_string( $runtime[ 'child_key' ] ?? null ) ? $runtime[ 'child_key' ] : '';
}

function shield_browser_fixture_mainwp_sites() :array {
	$runtime = shield_browser_fixture_mainwp_runtime();
	return \is_array( $runtime[ 'sites' ] ?? null ) ? \array_values( $runtime[ 'sites' ] ) : [];
}

function shield_browser_fixture_mainwp_site_id( $website ) :int {
	if ( \is_array( $website ) ) {
		return (int)( $website[ 'id' ] ?? 0 );
	}
	if ( \is_object( $website ) ) {
		return (int)( $website->id ?? 0 );
	}
	return 0;
}

function shield_browser_fixture_mainwp_site_by_id( int $siteID ) :?array {
	foreach ( shield_browser_fixture_mainwp_sites() as $site ) {
		if ( \is_array( $site ) && (int)( $site[ 'id' ] ?? 0 ) === $siteID ) {
			return $site;
		}
	}

	return null;
}

function shield_browser_fixture_mainwp_sync_data_for_site( int $siteID ) :array {
	$runtime = shield_browser_fixture_mainwp_runtime();
	$sync = \is_array( $runtime[ 'sync' ] ?? null ) ? $runtime[ 'sync' ] : [];
	$data = $sync[ (string)$siteID ] ?? [];
	return \is_array( $data ) ? $data : [];
}

function shield_browser_fixture_mainwp_store_sync_data_for_site( int $siteID, array $syncData ) :void {
	$state = \get_option( shield_browser_fixture_mainwp_option_key(), [] );
	if ( !\is_array( $state ) || !\is_array( $state[ 'runtime' ] ?? null ) ) {
		return;
	}

	$sync = \is_array( $state[ 'runtime' ][ 'sync' ] ?? null ) ? $state[ 'runtime' ][ 'sync' ] : [];
	$sync[ (string)$siteID ] = $syncData;
	$state[ 'runtime' ][ 'sync' ] = $sync;
	\update_option( shield_browser_fixture_mainwp_option_key(), $state, false );
}

function shield_browser_fixture_mainwp_register_admin_page() :void {
	if ( !shield_browser_fixture_mainwp_active() || !\function_exists( 'add_menu_page' ) ) {
		return;
	}

	\add_menu_page(
		'MainWP Fixture',
		'MainWP Fixture',
		'manage_options',
		shield_browser_fixture_mainwp_page(),
		'shield_browser_fixture_mainwp_render_admin_page'
	);
}

function shield_browser_fixture_mainwp_render_admin_page() :void {
	$loader = '\FernleafSystems\Wordpress\Plugin\Shield\Modules\Integrations\Lib\MainWP\Server\MwpExtensionLoader';
	if ( \class_exists( $loader ) ) {
		( new $loader() )->run();
	}
}

function shield_browser_fixture_mainwp_bootstrap() :void {
	if ( !shield_browser_fixture_mainwp_active() ) {
		return;
	}

	if ( !\defined( 'MAINWP_VERSION' ) ) {
		\define( 'MAINWP_VERSION', '5.2.0' );
	}

	if ( !\class_exists( 'MainWP\Dashboard\MainWP_Extensions_Handler', false ) ) {
		\class_alias( ShieldBrowserFixtureMainwpExtensionsHandler::class, 'MainWP\Dashboard\MainWP_Extensions_Handler' );
	}
	if ( !\class_exists( 'MainWP\Dashboard\MainWP_DB', false ) ) {
		\class_alias( ShieldBrowserFixtureMainwpDb::class, 'MainWP\Dashboard\MainWP_DB' );
	}
	if ( !\class_exists( 'MainWP\Dashboard\MainWP_Connect', false ) ) {
		\class_alias( ShieldBrowserFixtureMainwpConnect::class, 'MainWP\Dashboard\MainWP_Connect' );
	}
	if ( !\class_exists( 'MainWP\Dashboard\MainWP_Sync', false ) ) {
		\class_alias( ShieldBrowserFixtureMainwpSync::class, 'MainWP\Dashboard\MainWP_Sync' );
	}
	if ( !\class_exists( 'MainWP\Dashboard\MainWP_Extensions_Groups', false ) ) {
		\class_alias( ShieldBrowserFixtureMainwpExtensionsGroups::class, 'MainWP\Dashboard\MainWP_Extensions_Groups' );
	}

	\add_filter( 'mainwp_activated_check', static fn() :bool => true );
	\add_filter( 'mainwp_extension_enabled_check', static fn() :array => [
		'key' => shield_browser_fixture_mainwp_child_key(),
	] );
	\add_filter( 'mainwp_getsites', static fn() :array => shield_browser_fixture_mainwp_sites() );
	\add_filter( 'admin_body_class', static function ( string $classes ) :string {
		return \trim( $classes.' mainwp_page_'.shield_browser_fixture_mainwp_page() );
	} );
	\add_filter( 'shield/custom_enqueue_assets', static function ( array $assets ) :array {
		if ( (string)( $_GET[ 'page' ] ?? '' ) === shield_browser_fixture_mainwp_page() ) {
			$assets[] = 'mainwp_server';
		}
		return \array_values( \array_unique( $assets ) );
	} );
	\add_action( 'admin_menu', 'shield_browser_fixture_mainwp_register_admin_page', 20 );
}

if ( !\class_exists( 'ShieldBrowserFixtureMainwpExtensionsHandler', false ) ) {
	class ShieldBrowserFixtureMainwpExtensionsHandler {

		public static function get_extensions() :array {
			$extensions = \apply_filters( 'mainwp_getextensions', [] );
			$extensions = \is_array( $extensions ) ? $extensions : [];
			$childFile = shield_browser_fixture_mainwp_child_file();
			$hasShieldExtension = false;

			foreach ( $extensions as $key => $extension ) {
				if ( !\is_array( $extension ) ) {
					unset( $extensions[ $key ] );
					continue;
				}
				if ( (string)( $extension[ 'plugin' ] ?? '' ) === $childFile ) {
					$extension[ 'page' ] = $extension[ 'page' ] ?? shield_browser_fixture_mainwp_page();
					$extensions[ $key ] = $extension;
					$hasShieldExtension = true;
				}
			}

			if ( !$hasShieldExtension && $childFile !== '' ) {
				$extensions[] = [
					'plugin' => $childFile,
					'page'   => shield_browser_fixture_mainwp_page(),
				];
			}

			return \array_values( $extensions );
		}
	}
}

if ( !\class_exists( 'ShieldBrowserFixtureMainwpDb', false ) ) {
	class ShieldBrowserFixtureMainwpDb {

		private static ?self $instance = null;

		public static function instance() :self {
			if ( self::$instance === null ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		public function get_website_by_id( int $siteID ) {
			$site = shield_browser_fixture_mainwp_site_by_id( $siteID );
			return \is_array( $site ) ? (object)$site : null;
		}

		public function get_website_option( $website, string $option ) :string {
			unset( $option );
			$siteID = shield_browser_fixture_mainwp_site_id( $website );
			$encoded = \wp_json_encode( shield_browser_fixture_mainwp_sync_data_for_site( $siteID ) );
			return \is_string( $encoded ) ? $encoded : '[]';
		}

		public function update_website_option( $website, string $option, string $value ) :void {
			unset( $option );
			$siteID = shield_browser_fixture_mainwp_site_id( $website );
			$decoded = \json_decode( $value, true );
			shield_browser_fixture_mainwp_store_sync_data_for_site(
				$siteID,
				\is_array( $decoded ) ? $decoded : []
			);
		}
	}
}

if ( !\class_exists( 'ShieldBrowserFixtureMainwpConnect', false ) ) {
	class ShieldBrowserFixtureMainwpConnect {

		public static function fetch_url_authed( $site, string $action, array $params = [] ) :array {
			unset( $site, $action, $params );
			return [ 'status' => 'SUCCESS' ];
		}
	}
}

if ( !\class_exists( 'ShieldBrowserFixtureMainwpSync', false ) ) {
	class ShieldBrowserFixtureMainwpSync {

		public static function sync_site( $site ) :bool {
			unset( $site );
			return true;
		}
	}
}

if ( !\class_exists( 'ShieldBrowserFixtureMainwpExtensionsGroups', false ) ) {
	class ShieldBrowserFixtureMainwpExtensionsGroups {

		public static function add_extension_menu( array $menu ) :void {
			unset( $menu );
		}
	}
}

shield_browser_fixture_mainwp_bootstrap();
