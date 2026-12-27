<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\AuditTrail;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Auditors\Users;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\Snapshots\DiffVO;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Support\ActivityLogCapture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Support\CurrentRequestFixture;

class UserAuditSubjectIntegrationTest extends ShieldIntegrationTestCase {

	use CurrentRequestFixture;

	private array $requestSnapshot = [];

	public function set_up() :void {
		parent::set_up();
		foreach ( [ 'ips', 'req_logs', 'activity_logs', 'activity_logs_meta' ] as $db ) {
			$this->requireDb( $db );
		}
		$this->requestSnapshot = $this->snapshotCurrentRequestState();
		$this->applyCurrentRequestState( [] );
		\wp_set_current_user( 0 );
	}

	public function tear_down() :void {
		$this->restoreCurrentRequestState( $this->requestSnapshot );
		parent::tear_down();
	}

	public function test_self_service_password_change_keeps_actor_and_subject() :void {
		$user = \get_user_by( 'email', \get_option( 'admin_email' ) );
		\wp_set_current_user( $user->ID );
		$logger = new ActivityLogCapture();
		$this->captureShieldEvents();

		$result = \wp_update_user( [ 'ID' => $user->ID, 'user_pass' => \wp_generate_password() ] );

		$this->assertSame( $user->ID, $result );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'user_password_updated' ) );
		$logs = $logger->flushAndRead();
		$this->assertSame( (string)$user->ID, $logs[ 'user_password_updated' ][ 'uid' ] );
		$this->assertSame( (string)$user->ID, $logs[ 'user_password_updated' ][ 'subject_user_id' ] );
	}

	public function test_admin_registering_and_updating_another_user_keeps_both_identities() :void {
		$actor = $this->loginAsAdministrator();
		$logger = new ActivityLogCapture();
		$user = self::factory()->user->create_and_get( [ 'role' => 'subscriber' ] );

		$this->assertSame( $user->ID, \wp_update_user( [
			'ID'         => $user->ID,
			'user_email' => 'changed@example.org',
			'role'       => 'administrator',
		] ) );
		$this->assertSame( $user->ID, \wp_update_user( [ 'ID' => $user->ID, 'role' => 'subscriber' ] ) );

		$logs = $logger->flushAndRead();
		foreach ( [ 'user_registered', 'user_email_updated', 'user_promoted', 'user_demoted' ] as $event ) {
			$this->assertSame( (string)$actor, $logs[ $event ][ 'uid' ], $event );
			$this->assertSame( (string)$user->ID, $logs[ $event ][ 'subject_user_id' ], $event );
			$this->assertSame( $user->user_login, $logs[ $event ][ 'user_login' ], $event );
		}
	}

	public function test_deletion_and_reassignment_identify_their_respective_accounts() :void {
		$actor = $this->loginAsAdministrator();
		$deleted = self::factory()->user->create();
		$recipient = self::factory()->user->create();
		$logger = new ActivityLogCapture();

		$this->assertTrue( \wp_delete_user( $deleted, $recipient ) );

		$logs = $logger->flushAndRead();
		$this->assertSame( (string)$deleted, $logs[ 'user_deleted' ][ 'subject_user_id' ] );
		$this->assertSame( (string)$recipient, $logs[ 'user_deleted_reassigned' ][ 'subject_user_id' ] );
		$this->assertSame( (string)$actor, $logs[ 'user_deleted_reassigned' ][ 'uid' ] );
	}

	public function test_snapshot_discovery_attributes_the_accounts_in_the_snapshot() :void {
		$user = self::factory()->user->create_and_get();
		$diff = new DiffVO();
		$diff->added = [ [ 'uniq' => $user->ID ] ];
		$diff->removed = [ [ 'uniq' => 321, 'user_login' => 'removed' ] ];
		$auditor = new Users();
		$auditor->setIsRunningSnapshotDiscovery( true );
		$logger = new ActivityLogCapture();

		$auditor->snapshotDiffForUsers( $diff );

		$logs = $logger->flushAndRead();
		$this->assertSame( (string)$user->ID, $logs[ 'user_registered' ][ 'subject_user_id' ] );
		$this->assertSame( '321', $logs[ 'user_deleted' ][ 'subject_user_id' ] );
		$this->assertSame( '1', $logs[ 'user_deleted' ][ 'snapshot_discovery' ] );
	}

	public function test_snapshot_changes_use_the_changed_account_and_skip_missing_accounts() :void {
		$promoted = self::factory()->user->create();
		$demoted = self::factory()->user->create();
		$old = [ 'is_admin' => false, 'user_pass' => 'before', 'user_email' => 'before' ];
		$new = [ 'is_admin' => true, 'user_pass' => 'after', 'user_email' => 'after' ];
		$diff = new DiffVO();
		$diff->changed = [
			[ 'old' => [ 'uniq' => $promoted ] + $old, 'new' => $new ],
			[ 'old' => [ 'uniq' => $demoted, 'is_admin' => true ] + $old, 'new' => $old ],
			[ 'old' => [ 'uniq' => 0 ] + $old, 'new' => $new ],
		];
		$auditor = new Users();
		$auditor->setIsRunningSnapshotDiscovery( true );
		$this->captureShieldEvents();

		$auditor->snapshotDiffForUsers( $diff );

		foreach ( [ 'user_promoted', 'user_demoted', 'user_password_updated', 'user_email_updated' ] as $event ) {
			$captured = $this->getCapturedEventsByKey( $event );
			$this->assertCount( 1, $captured );
			$params = $captured[ 0 ][ 'meta' ][ 'audit_params' ];
			$this->assertSame( $event === 'user_demoted' ? $demoted : $promoted, $params[ 'subject_user_id' ] );
			$this->assertSame( 1, $params[ 'snapshot_discovery' ] );
		}
	}

	public function test_signed_out_reset_has_no_actor_and_no_duplicate_update() :void {
		$user = \get_user_by( 'email', \get_option( 'admin_email' ) );
		$logger = new ActivityLogCapture();
		$this->captureShieldEvents();

		$this->assertTrue( \retrieve_password( $user->user_login ) );
		\reset_password( $user, \wp_generate_password() );

		$logs = $logger->flushAndRead();
		foreach ( [ 'user_password_reset_requested', 'user_password_reset' ] as $event ) {
			$this->assertCount( 1, $this->getCapturedEventsByKey( $event ) );
			$this->assertSame( (string)$user->ID, $logs[ $event ][ 'subject_user_id' ] );
			$this->assertArrayNotHasKey( 'uid', $logs[ $event ] );
		}
		$this->assertArrayNotHasKey( 'user_password_updated', $logs );
	}

	public function test_unknown_reset_does_not_use_the_submitted_number_or_the_actor() :void {
		$actor = $this->loginAsAdministrator();
		$this->applyCurrentRequestState( [], [], [ 'user_login' => (string)$actor ] );
		$logger = new ActivityLogCapture();

		$this->assertWPError( \retrieve_password( (string)$actor ) );

		$logs = $logger->flushAndRead();
		$failure = $logs[ 'user_password_reset_request_failed' ];
		$this->assertSame( (string)$actor, $failure[ 'requested_login' ] );
		$this->assertSame( (string)$actor, $failure[ 'uid' ] );
		$this->assertArrayNotHasKey( 'subject_user_id', $failure );
		$this->assertArrayNotHasKey( 'user_password_reset_requested', $logs );
	}

	public function test_application_authentication_is_distinct_from_interactive_login() :void {
		$user = self::factory()->user->create_and_get();
		\add_filter( 'wp_is_application_passwords_available', '__return_true' );
		\add_filter( 'application_password_is_api_request', '__return_true' );
		$logger = new ActivityLogCapture();
		$created = \WP_Application_Passwords::create_new_application_password( $user->ID, [ 'name' => 'test' ] );
		$this->assertNotWPError( $created );
		$this->captureShieldEvents();

		$this->assertWPError( \wp_authenticate_application_password( null, $user->user_login, 'incorrect' ) );
		$this->assertSame( [], $this->getCapturedEventsByKey( 'user_login_app' ) );
		$authenticated = \wp_authenticate_application_password( null, $user->user_login, $created[ 0 ] );
		$this->assertSame( $user->ID, $authenticated->ID );

		$this->assertCount( 1, $this->getCapturedEventsByKey( 'user_login_app' ) );
		$logs = $logger->flushAndRead();
		$this->assertSame( (string)$user->ID, $logs[ 'app_pass_created' ][ 'subject_user_id' ] );
		$this->assertSame( (string)$user->ID, $logs[ 'user_login_app' ][ 'subject_user_id' ] );
		$this->assertSame( $user->user_login, $logs[ 'user_login_app' ][ 'user_login' ] );
		$this->assertArrayNotHasKey( 'subject_user_id', $logs[ 'app_incorrect_password' ] );
		$this->assertArrayNotHasKey( 'user_login', $logs );
		$this->assertArrayNotHasKey( 'login_success', $logs );
	}
}
