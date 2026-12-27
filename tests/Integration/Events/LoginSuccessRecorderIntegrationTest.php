<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Events;

use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Events\StatsWriter;
use FernleafSystems\Wordpress\Plugin\Shield\Rules\Responses\UserSessionRotateAuthCookies;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Support\ActivityLogCapture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Support\LoginSuccessFixture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\RuntimeTestState;

class LoginSuccessRecorderIntegrationTest extends ShieldIntegrationTestCase {

	use LoginSuccessFixture;

	public function tear_down() :void {
		$this->stopLoginSuccessFixture();
		parent::tear_down();
	}

	public function test_normal_startup_registers_completed_login_tracking() :void {
		$recorder = $this->requireController()->comps->login_success;
		$this->assertNotNull( $recorder, 'Startup must provide the login success recorder.' );
		$this->assertSame( 5, \has_action( 'set_logged_in_cookie', [ $recorder, 'onSetLoggedInCookie' ] ) );
		$this->assertSame( 0, \has_action( 'clear_auth_cookie', [ $recorder, 'onClearAuthCookie' ] ) );
		$this->assertSame( 20, \has_action( 'wp_login', [ $recorder, 'onWpLogin' ] ) );
		$this->captureShieldEvents();
		$user = $this->passwordLogin();
		$this->runPreShutdown();
		$this->assertInstanceOf( \WP_User::class, $user );
		foreach ( [ 'login_success', 'user_login' ] as $event ) {
			$captured = $this->getCapturedEventsByKey( $event );
			$this->assertCount( 1, $captured );
			$this->assertSame( $user->ID, $captured[ 0 ][ 'meta' ][ 'audit_params' ][ 'subject_user_id' ] );
		}
	}

	public function test_signon_records_once_after_cookie_and_persists_one_count() :void {
		$this->requireDb( 'events' );
		$this->startLoginSuccessFixture();
		$writer = new class extends StatsWriter {
			public function flush() :void {
				$this->onShutdown();
			}
		};
		$before = $this->storedCount();
		$this->passwordLogin();
		$this->assertSame( [ 'cookie', 'login_success' ], $this->loginTimeline );
		$writer->flush();
		$this->assertSame( $before + 1, $this->storedCount() );
		$writer->flush();
		$this->assertSame( $before + 1, $this->storedCount() );
	}

	public function test_cookie_reissue_after_signon_does_not_duplicate_login_audit() :void {
		$this->startLoginSuccessFixture();
		$this->captureShieldEvents();
		$user = $this->passwordLogin();
		$this->issueCookie( $user );
		$this->runPreShutdown();

		$this->assertLoginSuccessCount( 1 );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'user_login' ) );
	}

	public function test_cookie_for_another_user_after_signon_is_still_audited() :void {
		$this->startLoginSuccessFixture();
		$this->captureShieldEvents();
		$user = $this->passwordLogin();
		$other = self::factory()->user->create_and_get();
		$this->issueCookie( $other );
		$this->runPreShutdown();

		$this->assertLoginSuccessCount( 1 );
		$audits = $this->getCapturedEventsByKey( 'user_login' );
		$this->assertCount( 2, $audits );
		$this->assertSame( $user->ID, $audits[ 0 ][ 'meta' ][ 'audit_params' ][ 'subject_user_id' ] );
		$this->assertSame( $other->ID, $audits[ 1 ][ 'meta' ][ 'audit_params' ][ 'subject_user_id' ] );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'cookieOnlyProvider' )]
	public function test_cookie_only_sign_in_is_audited_once_at_shutdown_without_counting( bool $loginFirst ) :void {
		$this->startLoginSuccessFixture();
		$user = self::factory()->user->create_and_get();
		\wp_set_current_user( $user->ID );
		$this->captureShieldEvents();
		$logger = new ActivityLogCapture();

		if ( $loginFirst ) {
			\do_action( 'wp_login', $user->user_login, $user );
		}
		$this->issueCookie( $user );
		$this->assertSame( [], $this->getCapturedEventsByKey( 'user_login' ) );
		$this->runPreShutdown();
		$this->runPreShutdown();

		$this->assertLoginSuccessCount( 0 );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'user_login' ) );
		$logs = $logger->flushAndRead();
		$this->assertSame( (string)$user->ID, $logs[ 'user_login' ][ 'subject_user_id' ] );
		$this->assertSame( $user->user_login, $logs[ 'user_login' ][ 'user_login' ] );
		$this->assertArrayNotHasKey( 'login_success', $logs );
	}

	public static function cookieOnlyProvider() :array {
		return [ 'cookie only' => [ false ], 'wp_login before cookie' => [ true ] ];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'stringIdLoginProvider' )]
	public function test_decimal_string_cookie_id_records_one_login( bool $withWpLogin ) :void {
		$this->startLoginSuccessFixture();
		$user = self::factory()->user->create_and_get();
		$this->captureShieldEvents();
		\wp_set_auth_cookie( (string)$user->ID );
		if ( $withWpLogin ) {
			\do_action( 'wp_login', $user->user_login, $user );
		}
		$this->assertCount( $withWpLogin ? 1 : 0, $this->getCapturedEventsByKey( 'user_login' ) );
		$this->runPreShutdown();
		$this->runPreShutdown();

		$this->assertLoginSuccessCount( $withWpLogin ? 1 : 0 );
		$audits = $this->getCapturedEventsByKey( 'user_login' );
		$this->assertCount( 1, $audits );
		$this->assertSame( $user->ID, $audits[ 0 ][ 'meta' ][ 'audit_params' ][ 'subject_user_id' ] );
	}

	public static function stringIdLoginProvider() :array {
		return [ 'cookie only' => [ false ], 'cookie followed by wp_login' => [ true ] ];
	}

	public function test_malformed_cookie_user_ids_cannot_claim_a_valid_token() :void {
		$recorder = $this->startLoginSuccessFixture();
		$user = self::factory()->user->create_and_get();
		$this->captureShieldEvents();
		foreach ( [ $user->ID + 0.5, $user->ID.'.5', $user->ID.'e0', $user->ID.'x', \PHP_INT_MAX.'0' ] as $invalidID ) {
			$token = $this->issueCookie( $user );
			$recorder->onSetLoggedInCookie( '', 0, 0, $invalidID, 'logged_in', $token );
			$recorder->recordSuccessfulLogin( $user );
			$this->runPreShutdown();
			$this->assertLoginSuccessCount( 0 );
			$this->assertSame( [], $this->getCapturedEventsByKey( 'user_login' ) );
		}
	}

	public function test_refresh_of_an_incoming_session_does_not_audit_a_new_login() :void {
		$this->startLoginSuccessFixture();
		$con = $this->requireController();
		$user = self::factory()->user->create_and_get();
		\wp_set_current_user( $user->ID );
		$token = \WP_Session_Tokens::get_instance( $user->ID )->create( \time() + 3600 );
		$request = $con->this_req->request;
		$incoming = clone $request;
		$incoming->cookie_copy = [ LOGGED_IN_COOKIE => \wp_generate_auth_cookie( $user->ID, \time() + 3600, 'logged_in', $token ) ];
		$con->this_req->request = $incoming;
		try {
			$this->captureShieldEvents();
			\wp_set_auth_cookie( $user->ID, false, '', $token );
			$this->runPreShutdown();
			$this->assertSame( [], $this->getCapturedEventsByKey( 'user_login' ) );
			$this->assertLoginSuccessCount( 0 );
		}
		finally {
			$con->this_req->request = $request;
		}
	}

	public function test_invalid_password_has_no_success() :void {
		$this->startLoginSuccessFixture();
		$user = self::factory()->user->create_and_get( [ 'user_pass' => 'correct-password' ] );
		$result = \wp_signon( [ 'user_login' => $user->user_login, 'user_password' => 'wrong-password' ], false );
		$this->assertWPError( $result );
		$this->assertLoginSuccessCount( 0 );
	}

	public function test_cookie_only_and_old_browser_cookie_do_not_count() :void {
		$recorder = $this->startLoginSuccessFixture();
		$user = self::factory()->user->create_and_get();
		$this->captureShieldEvents();
		$token = $this->issueCookie( $user );
		$this->assertSame( [], $this->getCapturedEventsByKey( 'user_login' ) );
		$this->assertLoginSuccessCount( 0 );
		\wp_clear_auth_cookie();
		$this->runPreShutdown();
		$this->assertSame( [], $this->getCapturedEventsByKey( 'user_login' ) );
		$previous = $_COOKIE[ LOGGED_IN_COOKIE ] ?? null;
		$_COOKIE[ LOGGED_IN_COOKIE ] = \wp_generate_auth_cookie( $user->ID, \time() + 3600, 'logged_in', $token );
		try {
			$recorder->recordSuccessfulLogin( $user );
			$this->assertLoginSuccessCount( 0 );
		}
		finally {
			if ( $previous === null ) {
				unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
			}
			else {
				$_COOKIE[ LOGGED_IN_COOKIE ] = $previous;
			}
		}
	}

	public function test_destroyed_and_mismatched_tokens_do_not_count() :void {
		$recorder = $this->startLoginSuccessFixture();
		$user = self::factory()->user->create_and_get();
		$other = self::factory()->user->create_and_get();
		$this->captureShieldEvents();
		$token = $this->issueCookie( $user );
		$recorder->recordSuccessfulLogin( $other );
		$this->assertLoginSuccessCount( 0 );
		\WP_Session_Tokens::get_instance( $user->ID )->destroy( $token );
		$recorder->recordSuccessfulLogin( $user );
		$this->runPreShutdown();
		$this->assertSame( [], $this->getCapturedEventsByKey( 'user_login' ) );
		$this->assertLoginSuccessCount( 0 );
	}

	public function test_reentrant_and_replayed_completion_count_once_per_token() :void {
		$recorder = $this->startLoginSuccessFixture();
		$recorder->execute();
		$this->captureShieldEvents();
		$user = self::factory()->user->create_and_get();
		$token = $this->issueCookie( $user );
		\add_action( 'shield/event', static function ( $event ) use ( $recorder, $user ) {
			if ( $event === 'login_success' ) {
				$recorder->recordSuccessfulLogin( $user );
			}
		} );
		\do_action( 'wp_login', $user->user_login, $user );
		$recorder->recordSuccessfulLogin( $user );
		\wp_set_auth_cookie( $user->ID, false, '', $token );
		$recorder->recordSuccessfulLogin( $user );
		$this->runPreShutdown();
		$this->assertLoginSuccessCount( 1 );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'user_login' ) );
		$this->issueCookie( $user );
		$recorder->recordSuccessfulLogin( $user );
		$this->assertLoginSuccessCount( 2 );
		$this->assertCount( 2, $this->getCapturedEventsByKey( 'user_login' ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'disabledRecordingProvider' )]
	public function test_disabled_and_uninitialized_recorders_do_not_emit( bool $execute, bool $enabled, bool $forceOff ) :void {
		$con = $this->requireController();
		$options = $this->snapshotSelectedOptions( [ 'global_enable_plugin_features' ] );
		$previousForceOff = $con->this_req->is_force_off;
		try {
			RuntimeTestState::restoreOptions( [ 'global_enable_plugin_features' => $enabled ? 'Y' : 'N' ], true );
			$con->this_req->is_force_off = $forceOff;
			$recorder = $this->startLoginSuccessFixture( $execute );
			$user = self::factory()->user->create_and_get();
			$token = $this->issueCookie( $user );
			// Direct callers must not bypass the execution or current enabled gates.
			$recorder->onSetLoggedInCookie( '', 0, 0, $user->ID, 'logged_in', $token );
			$recorder->recordSuccessfulLogin( $user );
			$this->assertLoginSuccessCount( 0 );
		}
		finally {
			$con->this_req->is_force_off = $previousForceOff;
			$this->restoreSelectedOptions( $options );
		}
	}

	public static function disabledRecordingProvider() :array {
		return [
			'uninitialized' => [ false, true, false ],
			'disabled' => [ true, false, false ],
			'force off' => [ true, true, true ],
		];
	}

	public function test_malformed_cookie_candidate_cannot_reuse_a_previous_token() :void {
		$recorder = $this->startLoginSuccessFixture();
		$user = self::factory()->user->create_and_get();
		$this->issueCookie( $user );
		$recorder->onSetLoggedInCookie( '', 0, 0, $user->ID, 'logged_in', [] );
		$recorder->recordSuccessfulLogin( $user );
		$this->assertLoginSuccessCount( 0 );
	}

	public function test_session_rotation_keeps_a_valid_session_without_counting_login() :void {
		$this->startLoginSuccessFixture();
		$con = $this->requireController();
		$user = self::factory()->user->create_and_get();
		\wp_set_current_user( $user->ID );
		$token = $this->issueCookie( $user );
		$cookie = \wp_generate_auth_cookie( $user->ID, \time() + 3600, 'logged_in', $token );
		$oldRequest = clone $con->this_req;
		try {
			$con->this_req->session = $con->comps->session->buildSession( $user->ID, $token );
			$request = clone $con->this_req->request;
			$request->cookie_copy = [ LOGGED_IN_COOKIE => $cookie ];
			$con->this_req->request = $request;
			$this->captureShieldEvents();
			( new UserSessionRotateAuthCookies() )->setThisRequest( $con->this_req )->execResponse();
			$this->runPreShutdown();
			$this->assertSame( [], $this->getCapturedEventsByKey( 'user_login' ) );
			$this->assertFalse( \WP_Session_Tokens::get_instance( $user->ID )->verify( $token ) );
			$this->assertTrue( $con->this_req->session->valid );
			$this->assertTrue( \WP_Session_Tokens::get_instance( $user->ID )->verify( $con->this_req->session->token ) );
			$this->assertLoginSuccessCount( 0 );
		}
		finally {
			$con->this_req = $oldRequest;
		}
	}

	private function runPreShutdown() :void {
		\do_action( $this->requireController()->prefix( 'pre_plugin_shutdown' ) );
	}

	private function passwordLogin() :\WP_User {
		$user = self::factory()->user->create_and_get( [ 'user_pass' => 'login-success-test-password' ] );
		\wp_set_current_user( 0 );
		$result = \wp_signon( [ 'user_login' => $user->user_login, 'user_password' => 'login-success-test-password' ], false );
		$this->assertInstanceOf( \WP_User::class, $result );
		return $result;
	}

	private function issueCookie( \WP_User $user ) :string {
		$token = \WP_Session_Tokens::get_instance( $user->ID )->create( \time() + 3600 );
		\wp_set_auth_cookie( $user->ID, false, '', $token );
		return $token;
	}

	private function storedCount() :int {
		global $wpdb;
		$table = $this->requireController()->db_con->events->getTableSchema()->table;
		return (int)$wpdb->get_var( $wpdb->prepare( "SELECT SUM(`count`) FROM `{$table}` WHERE `event` = %s", 'login_success' ) );
	}
}
