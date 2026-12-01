<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Rest;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Components\AnonRestApiDisable;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ServicesState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Core\Rest;

class AnonymousRestApiDisableIntegrationTest extends ShieldIntegrationTestCase {

	private array $hookSnapshots = [];

	private array $optionSnapshot = [];

	private array $servicesSnapshot = [];

	public function set_up() {
		parent::set_up();

		$this->optionSnapshot = $this->snapshotSelectedOptions( [
			'disable_anonymous_restapi',
			'api_namespace_exclusions',
		] );
		$this->servicesSnapshot = ServicesState::snapshot();
		$this->snapshotHook( 'init' );
		$this->snapshotHook( 'rest_authentication_errors' );
		$this->snapshotHook( 'wp_is_application_passwords_available' );
		$this->snapshotHook( 'application_password_is_api_request' );

		\wp_set_current_user( 0 );
		$this->setRestOptions();
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->optionSnapshot );
		ServicesState::restore( $this->servicesSnapshot );
		$this->restoreHooks();
		unset( $_SERVER[ 'PHP_AUTH_USER' ], $_SERVER[ 'PHP_AUTH_PW' ] );
		$GLOBALS[ 'wp_rest_application_password_status' ] = null;
		$GLOBALS[ 'wp_rest_application_password_uuid' ] = null;
		$GLOBALS[ 'wp_rest_server' ] = null;
		\wp_set_current_user( 0 );

		parent::tear_down();
	}

	private function snapshotHook( string $hook ) :void {
		if ( \array_key_exists( $hook, $this->hookSnapshots ) ) {
			return;
		}

		$this->hookSnapshots[ $hook ] = \array_key_exists( $hook, $GLOBALS[ 'wp_filter' ] ?? [] )
			? $this->cloneFilterSnapshot( $GLOBALS[ 'wp_filter' ][ $hook ] )
			: null;
	}

	private function cloneFilterSnapshot( $filter ) {
		return \is_object( $filter ) ? clone $filter : $filter;
	}

	private function clearHook( string $hook ) :void {
		$this->snapshotHook( $hook );
		unset( $GLOBALS[ 'wp_filter' ][ $hook ] );
	}

	private function restoreHooks() :void {
		foreach ( $this->hookSnapshots as $hook => $snapshot ) {
			if ( $snapshot === null ) {
				unset( $GLOBALS[ 'wp_filter' ][ $hook ] );
			}
			else {
				$GLOBALS[ 'wp_filter' ][ $hook ] = $snapshot;
			}
		}
	}

	private function setRestOptions( array $overrides = [] ) :void {
		$options = \array_merge( [
			'disable_anonymous_restapi' => 'Y',
			'api_namespace_exclusions'  => [ 'shield' ],
		], $overrides );

		$opts = $this->requireController()->opts;
		foreach ( $options as $key => $value ) {
			$opts->optSet( $key, $value );
		}
	}

	private function setRestNamespace( ?string $namespace ) :void {
		ServicesState::mergeItems( [
			'service_rest' => new class( $namespace ) extends Rest {
				private ?string $namespace;

				public function __construct( ?string $namespace ) {
					$this->namespace = $namespace;
				}

				public function getNamespace() :?string {
					return $this->namespace;
				}
			},
		] );
	}

	public function test_anonymous_non_excluded_namespace_returns_wp_error_and_fires_event() :void {
		$this->setRestNamespace( 'wp' );
		$this->captureShieldEvents();

		$result = ( new AnonRestApiDisable() )->disableAnonymousRestApi( null );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'shield_block_anon_restapi', $result->get_error_code() );
		$this->assertSame(
			rest_authorization_required_code(),
			(int)( $result->get_error_data()[ 'status' ] ?? 0 )
		);

		$events = $this->getCapturedEventsByKey( 'block_anonymous_restapi' );
		$this->assertCount( 1, $events );
		$this->assertSame( 'wp', $events[ 0 ][ 'meta' ][ 'audit_params' ][ 'namespace' ] ?? '' );
	}

	public function test_authenticated_status_passes_through_without_event() :void {
		$this->setRestNamespace( 'wp' );
		$this->captureShieldEvents();

		$this->assertTrue( ( new AnonRestApiDisable() )->disableAnonymousRestApi( true ) );
		$this->assertSame( [], $this->getCapturedEventsByKey( 'block_anonymous_restapi' ) );
	}

	public function test_existing_wp_error_passes_through_without_event() :void {
		$this->setRestNamespace( 'wp' );
		$existing = new \WP_Error( 'existing_rest_error', 'Existing REST error', [ 'status' => 418 ] );
		$this->captureShieldEvents();

		$result = ( new AnonRestApiDisable() )->disableAnonymousRestApi( $existing );

		$this->assertSame( $existing, $result );
		$this->assertSame( [], $this->getCapturedEventsByKey( 'block_anonymous_restapi' ) );
	}

	public function test_excluded_namespace_passes_through_without_event() :void {
		$this->setRestOptions( [
			'api_namespace_exclusions' => [ 'wp' ],
		] );
		$this->setRestNamespace( 'wp' );
		$this->captureShieldEvents();

		$this->assertNull( ( new AnonRestApiDisable() )->disableAnonymousRestApi( null ) );
		$this->assertSame( [], $this->getCapturedEventsByKey( 'block_anonymous_restapi' ) );
	}

	public function test_empty_namespace_passes_through_without_event() :void {
		$this->setRestNamespace( '' );
		$this->captureShieldEvents();

		$this->assertNull( ( new AnonRestApiDisable() )->disableAnonymousRestApi( null ) );
		$this->assertSame( [], $this->getCapturedEventsByKey( 'block_anonymous_restapi' ) );
	}

	public function test_filtered_namespaces_use_shared_normalisation_for_anonymous_access() :void {
		$this->clearHook( 'shield/anonymous_rest_api_exclusions' );
		\add_filter( 'shield/anonymous_rest_api_exclusions', static function ( array $exclusions ) :array {
			return \array_merge( $exclusions, [ ' custom-api! ', 'custom-api', '!!!', 123, null ] );
		} );
		$this->setRestNamespace( 'custom-api' );
		$this->captureShieldEvents();

		$this->assertSame(
			[ 'shield', 'custom-api' ],
			$this->requireController()->comps->opts_lookup->getAnonymousRestApiExclusions()
		);
		$this->assertNull( ( new AnonRestApiDisable() )->disableAnonymousRestApi( null ) );
		$this->assertSame( [], $this->getCapturedEventsByKey( 'block_anonymous_restapi' ) );
	}

	public function test_logged_in_user_passes_through_without_event() :void {
		$this->setRestNamespace( 'wp' );
		\wp_set_current_user( self::factory()->user->create() );
		$this->captureShieldEvents();

		$this->assertNull( ( new AnonRestApiDisable() )->disableAnonymousRestApi( null ) );
		$this->assertSame( [], $this->getCapturedEventsByKey( 'block_anonymous_restapi' ) );
	}

	public function test_application_password_request_is_not_blocked_as_anonymous() :void {
		$userId = self::factory()->user->create();
		$this->sendApplicationPassword( $userId, true );
		$this->captureShieldEvents();

		$result = $this->checkRestAuthentication();

		$this->assertNotWPError( $result );
		$this->assertSame( $userId, \get_current_user_id() );
		$this->assertSame( [], $this->getCapturedEventsByKey( 'block_anonymous_restapi' ) );
	}

	public function test_wrong_application_password_is_blocked_as_anonymous() :void {
		$this->sendApplicationPassword( self::factory()->user->create(), false );
		$this->captureShieldEvents();

		$result = $this->checkRestAuthentication();

		$this->assertWPError( $result );
		$this->assertSame( 'shield_block_anon_restapi', $result->get_error_code() );
		$this->assertSame( 0, \get_current_user_id() );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'block_anonymous_restapi' ) );
	}

	public function test_execute_registers_rest_authentication_filter_on_init_when_enabled() :void {
		$this->setRestOptions( [
			'disable_anonymous_restapi' => 'Y',
		] );

		$component = $this->executeThroughInit();

		$this->assertSame( 99, \has_filter( 'rest_authentication_errors', [ $component, 'disableAnonymousRestApi' ] ) );
	}

	public function test_execute_does_not_register_rest_filter_when_option_is_disabled() :void {
		$this->setRestOptions( [
			'disable_anonymous_restapi' => 'N',
		] );

		$component = $this->executeThroughInit();

		$this->assertFalse( \has_filter( 'rest_authentication_errors', [ $component, 'disableAnonymousRestApi' ] ) );
	}

	/**
	 * Boots the component, then runs only the component's own 'init' work.
	 */
	private function executeThroughInit() :AnonRestApiDisable {
		$this->clearHook( 'init' );

		$component = new AnonRestApiDisable();
		$component->execute();
		\do_action( 'init' );

		return $component;
	}

	/**
	 * Sends Basic Auth credentials for a real Application Password of the user: the right password, or a wrong one.
	 */
	private function sendApplicationPassword( int $userId, bool $correct ) :void {
		\add_filter( 'wp_is_application_passwords_available', '__return_true' );
		// Stands in for REST_REQUEST, which WordPress defines only once it routes a REST request.
		\add_filter( 'application_password_is_api_request', '__return_true' );

		$created = \WP_Application_Passwords::create_new_application_password( $userId, [ 'name' => 'automation' ] );
		$this->assertNotWPError( $created );

		$_SERVER[ 'PHP_AUTH_USER' ] = \get_userdata( $userId )->user_login;
		$_SERVER[ 'PHP_AUTH_PW' ] = $correct ? $created[ 0 ] : \wp_generate_password( 24, false );
	}

	/**
	 * Follows a real REST request: WordPress runs 'init' while the visitor still looks anonymous and sets up
	 * the REST server, then WP_REST_Server::serve_request() drops the cached anonymous user so an
	 * Application Password can authenticate, and checks authentication.
	 * @return \WP_Error|true|null
	 */
	private function checkRestAuthentication() {
		$this->setRestNamespace( 'wp' );
		\wp_set_current_user( 0 );

		$component = $this->executeThroughInit();
		$this->assertSame( 99, \has_filter( 'rest_authentication_errors', [ $component, 'disableAnonymousRestApi' ] ) );

		$server = \rest_get_server();
		$GLOBALS[ 'current_user' ] = null;
		return $server->check_authentication();
	}
}
