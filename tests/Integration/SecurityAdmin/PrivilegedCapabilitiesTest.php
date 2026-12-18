<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\SecurityAdmin;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\SecurityAdmin\Lib\SecurityAdmin\Restrictions\PrivilegedCapabilities;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\SecurityAdmin\Lib\SecurityAdmin\SecurityAdminController;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class PrivilegedCapabilitiesTest extends ShieldIntegrationTestCase {

	private \WP_Roles $originalRoles;

	public function set_up() {
		parent::set_up();
		// Database rollbacks do not reset WordPress's global role objects.
		$this->originalRoles = wp_roles();
		$GLOBALS[ 'wp_roles' ] = new \WP_Roles();
	}

	public function tear_down() {
		$GLOBALS[ 'wp_roles' ] = $this->originalRoles;
		parent::tear_down();
	}

	private function restrict( bool $enabled = true, bool $authorised = false ) :void {
		$con = $this->requireController();
		$con->opts->optSet( 'admin_access_restrict_privileges', $enabled ? 'Y' : 'N' );
		add_filter( $con->prefix( 'is_plugin_admin' ), static fn() => $authorised, \PHP_INT_MAX );
		// WordPress has already fired init in the integration bootstrap.
		$setup = new \ReflectionMethod( SecurityAdminController::class, 'setupRestrictions' );
		$setup->setAccessible( true );
		$setup->invoke( $con->comps->sec_admin );
	}

	private function assertDenied( callable $write ) :void {
		try {
			$write();
			$this->fail( 'Expected the privileged grant to be stopped before the write.' );
		}
		catch ( \WPDieException $exception ) {
			$this->assertStringContainsString( 'Security Admin', $exception->getMessage() );
		}
	}

	public function test_direct_grants_are_stopped_before_insert_and_update() :void {
		global $wpdb;
		$id = self::factory()->user->create();
		$key = $wpdb->get_blog_prefix().'capabilities';
		delete_user_meta( $id, $key );
		$this->restrict();
		$this->assertDenied( fn() => add_user_meta( $id, $key, [ 'manage_options' => true ] ) );
		$this->assertFalse( metadata_exists( 'user', $id, $key ) );
		$mid = add_user_meta( $id, $key, [ 'subscriber' => true ] );
		$this->assertIsInt( $mid );
		$this->assertDenied( fn() => ( new \WP_User( $id ) )->add_cap( 'install_plugins' ) );
		$this->assertDenied( fn() => update_metadata_by_mid( 'user', $mid, [ 'activate_plugins' => true ] ) );
		$this->assertSame( [ 'subscriber' => true ], get_user_meta( $id, $key, true ) );
	}

	public function test_existing_grants_revocation_registration_and_unrelated_metadata_still_work() :void {
		$user = new \WP_User( self::factory()->user->create() );
		$user->add_cap( 'edit_themes' );
		$this->restrict();
		$user->add_cap( 'edit_posts' );
		$user->remove_cap( 'edit_themes' );
		$user->add_cap( 'promote_users', false );
		$this->assertTrue( ( new \WP_User( $user->ID ) )->has_cap( 'edit_posts' ) );
		$this->assertArrayNotHasKey( 'edit_themes', ( new \WP_User( $user->ID ) )->caps );
		$this->assertNotFalse( update_user_meta( $user->ID, 'other_capabilities', [ 'edit_plugins' => true ] ) );
		$id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->assertSame( [ 'subscriber' ], ( new \WP_User( $id ) )->roles );
	}

	public function test_existing_role_cannot_grant_new_privileges_by_assignment() :void {
		add_role( 'shield_manager', 'Manager', [ 'manage_options' => true ] );
		$id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->restrict();
		$this->assertDenied( fn() => ( new \WP_User( $id ) )->add_role( 'shield_manager' ) );
		$this->assertDenied( fn() => ( new \WP_User( $id ) )->set_role( 'shield_manager' ) );
		$this->assertDenied( fn() => update_user_meta( $id, ( new \WP_User( $id ) )->cap_key, [ 'administrator' => true ] ) );
		$this->assertSame( [ 'subscriber' ], ( new \WP_User( $id ) )->roles );
	}

	public function test_same_request_restoration_and_equivalent_roles_keep_existing_access() :void {
		add_role( 'shield_manager', 'Manager', [ 'install_plugins' => true ] );
		add_role( 'shield_peer', 'Peer', [ 'install_plugins' => true, 'read' => true ] );
		add_role( 'shield_owner', 'Owner', [ 'install_plugins' => true, 'promote_users' => true ] );
		$user = new \WP_User( self::factory()->user->create( [ 'role' => 'shield_manager' ] ) );
		$other = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->restrict();
		$this->assertTrue( ( new \WP_User( $user->ID ) )->allcaps[ 'install_plugins' ] );
		$user->remove_role( 'shield_manager' );
		$user->add_role( 'shield_manager' );
		$user->set_role( 'shield_peer' );
		$this->assertSame( [ 'shield_peer' ], ( new \WP_User( $user->ID ) )->roles );
		$this->assertDenied( fn() => $user->set_role( 'shield_owner' ) );
		$this->assertDenied( fn() => ( new \WP_User( $other ) )->set_role( 'shield_peer' ) );
	}

	public function test_delete_and_restore_uses_only_the_original_request_snapshot() :void {
		add_role( 'shield_manager', 'Manager', [ 'edit_plugins' => true ] );
		$user = new \WP_User( self::factory()->user->create( [ 'role' => 'shield_manager' ] ) );
		$this->restrict();
		$user->remove_all_caps();
		$this->assertFalse( metadata_exists( 'user', $user->ID, $user->cap_key ) );
		// A fresh restriction instance, as in a subsequent request, has no restoration allowance.
		$fresh = new PrivilegedCapabilities();
		$this->assertDenied( fn() => $fresh->checkUserGrant( $user->ID, $user->cap_key, [ 'shield_manager' => true ] ) );
		$user->add_role( 'shield_manager' );
		$this->assertTrue( ( new \WP_User( $user->ID ) )->allcaps[ 'edit_plugins' ] );
	}

	public function test_direct_overrides_and_multiple_role_order_match_wordpress() :void {
		add_role( 'shield_grant', 'Grant', [ 'edit_plugins' => true ] );
		add_role( 'shield_deny', 'Deny', [ 'edit_plugins' => false ] );
		$user = new \WP_User( self::factory()->user->create( [ 'role' => 'shield_grant' ] ) );
		$user->add_role( 'shield_deny' );
		$this->restrict();
		$this->assertFalse( $user->allcaps[ 'edit_plugins' ] );
		$this->assertDenied( fn() => $user->remove_role( 'shield_deny' ) );
		$masked = [ 'shield_grant' => true, 'edit_plugins' => false ];
		$this->assertTrue( update_user_meta( $user->ID, $user->cap_key, $masked ) );
		$this->assertDenied( fn() => update_user_meta( $user->ID, $user->cap_key, [ 'shield_grant' => true ] ) );
		$this->assertSame( $masked, get_user_meta( $user->ID, $user->cap_key, true ) );
	}

	public function test_admin_users_alone_does_not_enable_admin_privileges() :void {
		$id = $this->loginAsAdministrator();
		add_role( 'shield_manager', 'Manager', [ 'install_plugins' => true ] );
		$con = $this->requireController();
		$con->opts->optSet( 'admin_access_restrict_admin_users', 'Y' );
		$this->assertTrue( $con->opts->optIs( 'admin_access_restrict_privileges', 'N' ) );
		$this->restrict( false );
		$this->assertArrayNotHasKey( 'administrator', apply_filters( 'editable_roles', wp_roles()->roles ) );
		$user = new \WP_User( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$user->set_role( 'shield_manager' );
		$this->assertTrue( ( new \WP_User( $user->ID ) )->allcaps[ 'install_plugins' ] );
		$this->assertIsArray( \WP_Application_Passwords::create_new_application_password( $id, [ 'name' => 'Allowed' ] ) );
	}

	public function test_role_grants_are_filtered_after_other_filters_and_preserve_unrelated_changes() :void {
		$roles = wp_roles();
		$key = $roles->role_key;
		$this->restrict();
		add_filter( 'pre_update_option_'.$key, static function ( $value ) {
			$value[ 'subscriber' ][ 'capabilities' ][ 'edit_plugins' ] = true;
			return $value;
		} );
		$this->captureShieldEvents();
		$value = get_option( $key );
		$value[ 'subscriber' ][ 'capabilities' ][ 'read_private_posts' ] = true;
		$value[ 'administrator' ][ 'capabilities' ][ 'install_plugins' ] = false;
		$value[ 'shop_helper' ] = [ 'name' => 'Helper', 'capabilities' => [ 'read' => true, 'promote_users' => true ] ];
		update_option( $key, $value );
		$saved = get_option( $key );
		$blocked = $this->getCapturedEventsByKey( 'role_grant_blocked' );
		$this->assertCount( 2, $blocked );
		$this->assertTrue( $blocked[ 0 ][ 'def' ][ 'audit_multiple' ] );
		$this->assertSame( [ 'subscriber', 'shop_helper' ], \array_map( static fn( $event ) => $event[ 'meta' ][ 'audit_params' ][ 'role' ], $blocked ) );
		$this->assertArrayNotHasKey( 'edit_plugins', $saved[ 'subscriber' ][ 'capabilities' ] );
		$this->assertTrue( $saved[ 'subscriber' ][ 'capabilities' ][ 'read_private_posts' ] );
		$this->assertFalse( $saved[ 'administrator' ][ 'capabilities' ][ 'install_plugins' ] );
		$this->assertTrue( $saved[ 'administrator' ][ 'capabilities' ][ 'manage_options' ] );
		$this->assertSame( [ 'read' => true ], $saved[ 'shop_helper' ][ 'capabilities' ] );
	}

	public function test_role_reset_preserves_the_original_administrator_privileges() :void {
		$key = wp_roles()->role_key;
		require_once ABSPATH.'wp-admin/includes/schema.php';
		$original = get_option( $key )[ 'administrator' ][ 'capabilities' ];
		$this->restrict();
		remove_role( 'administrator' );
		populate_roles();
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'manage_options' ) );
		$this->assertSame( [], \array_diff_key( $original, get_option( $key )[ 'administrator' ][ 'capabilities' ] ) );
	}

	public function test_rebuilding_the_role_registry_preserves_only_existing_privileges() :void {
		$key = wp_roles()->role_key;
		$roles = get_option( $key );
		$roles[ 'subscriber' ][ 'capabilities' ][ 'manage_options' ] = true;
		$this->restrict();
		$this->assertTrue( delete_option( $key ) );
		$this->assertTrue( add_option( $key, $roles ) );
		$this->assertTrue( get_option( $key )[ 'administrator' ][ 'capabilities' ][ 'manage_options' ] );
		$this->assertArrayNotHasKey( 'manage_options', get_option( $key )[ 'subscriber' ][ 'capabilities' ] );
	}

	public function test_role_creation_saves_only_allowed_grants() :void {
		$admin = new \WP_User( $this->loginAsAdministrator() );
		$this->restrict();
		add_role( 'shield_helper', 'Helper', [ 'read' => true, 'manage_options' => true ] );
		$this->assertSame( [ 'read' => true ], get_option( wp_roles()->role_key )[ 'shield_helper' ][ 'capabilities' ] );
		$this->assertSame( [ 'read' => true ], wp_roles()->roles[ 'shield_helper' ][ 'capabilities' ] );
		$user = new \WP_User( self::factory()->user->create( [ 'role' => 'shield_helper' ] ) );
		$this->assertFalse( $user->has_cap( 'manage_options' ) );
		$admin->add_role( 'shield_helper' );
		$this->assertTrue( $admin->has_cap( 'manage_options' ) );
		$this->assertFalse( get_role( 'shield_helper' )->has_cap( 'manage_options' ) );
		$this->assertTrue( $user->has_cap( 'read' ) );
		$this->assertArrayNotHasKey( 'manage_options', get_role( 'shield_helper' )->capabilities );
		add_filter( 'user_has_cap', static function ( $caps ) {
			$caps[ 'manage_options' ] = true;
			return $caps;
		} );
		$this->assertTrue( $user->has_cap( 'manage_options' ) );
	}

	public function test_security_admin_can_grant_permissions_and_create_credentials() :void {
		$id = $this->loginAsAdministrator();
		$this->restrict( true, true );
		$user = new \WP_User( self::factory()->user->create() );
		$user->add_cap( 'manage_options' );
		$this->assertTrue( ( new \WP_User( $user->ID ) )->has_cap( 'manage_options' ) );
		add_role( 'shield_authorised', 'Authorised', [ 'edit_plugins' => true ] );
		$this->assertTrue( get_option( wp_roles()->role_key )[ 'shield_authorised' ][ 'capabilities' ][ 'edit_plugins' ] );
		$this->assertIsArray( \WP_Application_Passwords::create_new_application_password( $id, [ 'name' => 'Allowed' ] ) );
	}

	public function test_role_object_cannot_carry_the_grant_into_another_write() :void {
		$role = get_role( 'subscriber' );
		$this->restrict();
		$this->captureShieldEvents();
		$role->add_cap( 'activate_plugins' );
		$events = $this->getCapturedEventsByKey( 'role_grant_blocked' );
		$this->assertCount( 1, $events );
		$this->assertSame( 'subscriber', $events[ 0 ][ 'meta' ][ 'audit_params' ][ 'role' ] );
		$this->assertSame( 'activate_plugins', $events[ 0 ][ 'meta' ][ 'audit_params' ][ 'capabilities' ] );
		$this->assertFalse( $role->has_cap( 'activate_plugins' ) );
		$this->assertArrayNotHasKey( 'activate_plugins', wp_roles()->roles[ 'subscriber' ][ 'capabilities' ] );
		$this->assertArrayNotHasKey( 'activate_plugins', get_option( wp_roles()->role_key )[ 'subscriber' ][ 'capabilities' ] );
	}

	public function test_admin_application_password_creation_is_restricted_but_existing_integrations_work() :void {
		$id = $this->loginAsAdministrator();
		$subscriber = self::factory()->user->create();
		$existing = \WP_Application_Passwords::create_new_application_password( $id, [ 'name' => 'Existing' ] );
		$this->assertIsArray( $existing );
		$uuid = $existing[ 1 ][ 'uuid' ];
		$this->restrict();
		$this->assertFalse( current_user_can( 'create_app_password', $id ) );
		ob_start();
		try {
			do_action( 'wp_create_application_password_form', get_userdata( $id ) );
			$this->assertStringContainsString( 'data-shield-secadmin-unlock', ob_get_contents() );
		}
		finally {
			ob_end_clean();
		}
		$errors = new \WP_Error();
		do_action( 'wp_authorize_application_password_request_errors', $errors, [], get_userdata( $id ) );
		$this->assertSame( 'shield_security_admin_required', $errors->get_error_code() );
		$this->assertWPError( \WP_Application_Passwords::create_new_application_password( $id, [ 'name' => 'New' ] ) );
		$this->assertIsArray( \WP_Application_Passwords::create_new_application_password( $subscriber, [ 'name' => 'Allowed' ] ) );
		$this->assertTrue( \WP_Application_Passwords::update_application_password( $id, $uuid, [ 'name' => 'Renamed' ] ) );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'application_password_is_api_request', '__return_true' );
		$status = $GLOBALS[ 'wp_rest_application_password_status' ] ?? null;
		$restUUID = $GLOBALS[ 'wp_rest_application_password_uuid' ] ?? null;
		try {
			$authenticated = wp_authenticate_application_password( null, get_userdata( $id )->user_login, $existing[ 0 ] );
			$this->assertInstanceOf( \WP_User::class, $authenticated );
			$this->assertSame( $id, $authenticated->ID );
		}
		finally {
			$GLOBALS[ 'wp_rest_application_password_status' ] = $status;
			$GLOBALS[ 'wp_rest_application_password_uuid' ] = $restUUID;
		}
		$this->assertNotEmpty( \WP_Application_Passwords::get_user_application_password( $id, $uuid )[ 'last_used' ] );
		$this->assertTrue( \WP_Application_Passwords::delete_application_password( $id, $uuid ) );
		$this->assertSame( [], \WP_Application_Passwords::get_user_application_passwords( $id ) );
	}

	public function test_password_change_by_metadata_id_cannot_add_an_admin_credential() :void {
		$id = $this->loginAsAdministrator();
		$key = \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS;
		$mid = add_user_meta( $id, $key, [] );
		$this->restrict();
		$this->assertFalse( update_metadata_by_mid( 'user', $mid, [ [ 'password' => 'fixture' ] ] ) );
		$this->assertSame( [], get_user_meta( $id, $key, true ) );
	}

	public function test_admin_users_can_restore_a_demotion_with_both_options_enabled() :void {
		$this->loginAsAdministrator();
		$id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->requireController()->opts->optSet( 'admin_access_restrict_admin_users', 'Y' );
		$this->restrict();
		( new \WP_User( $id ) )->set_role( 'subscriber' );
		$this->assertSame( [ 'administrator' ], ( new \WP_User( $id ) )->roles );
	}

	public function test_assignment_during_a_role_rebuild_cannot_acquire_the_restored_grant() :void {
		add_role( 'shield_manager', 'Manager', [ 'edit_themes' => true ] );
		$user = new \WP_User( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->restrict();
		remove_role( 'shield_manager' );
		$this->assertDenied( fn() => $user->set_role( 'shield_manager' ) );
		add_role( 'shield_manager', 'Manager', [ 'edit_themes' => true ] );
		$this->assertSame( [ 'subscriber' ], ( new \WP_User( $user->ID ) )->roles );
	}

	#[\PHPUnit\Framework\Attributes\Group( 'ms-required' )]
	public function test_role_snapshots_and_role_definitions_are_site_specific() :void {
		global $wpdb;
		if ( !is_multisite() ) {
			$this->markTestSkipped( 'Requires WordPress multisite.' );
		}
		$site = self::factory()->blog->create();
		add_role( 'shield_local', 'Local', [ 'manage_options' => true ] );
		$user = new \WP_User( self::factory()->user->create( [ 'role' => 'shield_local' ] ) );
		switch_to_blog( $site );
		try {
			add_role( 'shield_remote', 'Remote', [ 'manage_options' => true ] );
		}
		finally {
			restore_current_blog();
		}
		$this->restrict();
		$user->remove_all_caps();
		$key = $wpdb->get_blog_prefix( $site ).'capabilities';
		$this->assertDenied( fn() => add_user_meta( $user->ID, $key, [ 'shield_remote' => true ] ) );
		$this->assertFalse( metadata_exists( 'user', $user->ID, $key ) );
		$user->add_role( 'shield_local' );
		$this->assertTrue( $user->has_cap( 'manage_options' ) );
	}

	#[\PHPUnit\Framework\Attributes\Group( 'ms-required' )]
	public function test_network_administrator_on_another_site_is_protected() :void {
		global $wpdb;
		if ( !is_multisite() ) {
			$this->markTestSkipped( 'Requires WordPress multisite.' );
		}
		$id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$site = self::factory()->blog->create();
		$this->assertTrue( add_user_to_blog( $site, $id, 'administrator' ) );
		$this->restrict();
		$key = $wpdb->get_blog_prefix( $site ).'capabilities';
		$this->assertDenied( fn() => update_user_meta( $id, $key, [ 'administrator' => true, 'install_plugins' => true ] ) );
		$this->assertWPError( \WP_Application_Passwords::create_new_application_password( $id, [ 'name' => 'Denied' ] ) );
	}

	public function test_rejected_user_saves_do_not_leave_partial_accounts_or_profile_changes() :void {
		$id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$original = get_userdata( $id )->display_name;
		$this->restrict();
		$errors = new \WP_Error();
		do_action( 'user_profile_update_errors', $errors, true, (object)[ 'ID' => $id, 'role' => 'administrator' ] );
		$this->assertSame( 'shield_security_admin_required', $errors->get_error_code() );
		$this->assertWPError( wp_insert_user( [
			'user_login' => 'blocked_user',
			'user_pass'  => wp_generate_password(),
			'role'       => 'administrator',
		] ) );
		$this->assertFalse( username_exists( 'blocked_user' ) );
		$this->assertWPError( wp_update_user( [ 'ID' => $id, 'display_name' => 'Changed', 'role' => 'administrator' ] ) );
		$this->assertSame( $original, get_userdata( $id )->display_name );
	}

	public function test_rest_user_save_checks_roles_before_writing_profile_changes() :void {
		$actor = $this->loginAsAdministrator();
		if ( is_multisite() ) {
			// Core requires network user management to edit another user's profile.
			grant_super_admin( $actor );
		}
		$id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$original = get_userdata( $id )->display_name;
		$this->restrict();
		$request = new \WP_REST_Request( 'POST', '/wp/v2/users/'.$id );
		$request->set_param( 'name', 'Changed' );
		$request->set_param( 'roles', [ 'administrator' ] );
		$denied = rest_do_request( $request );
		$this->assertSame( 403, $denied->get_status() );
		$this->assertSame( 'shield_security_admin_required', $denied->get_data()[ 'code' ] );
		$this->assertSame( $original, get_userdata( $id )->display_name );
		$request->set_param( 'roles', [ 'editor' ] );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 'Changed', get_userdata( $id )->display_name );
	}

	public function test_bulk_role_changes_are_checked_as_a_group() :void {
		$id = $this->loginAsAdministrator();
		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->restrict();
		$previous = $_REQUEST;
		try {
			$_REQUEST = [ 'users' => [ $id, $subscriber ], 'changeit' => 'Change', 'new_role' => 'administrator' ];
			$this->assertDenied( fn() => do_action( 'check_admin_referer', 'bulk-users', 1 ) );
			$_REQUEST[ 'new_role' ] = 'editor';
			do_action( 'check_admin_referer', 'bulk-users', 1 );
			$this->assertSame( [ 'subscriber' ], get_userdata( $subscriber )->roles );
		}
		finally {
			$_REQUEST = $previous;
		}
	}

	#[\PHPUnit\Framework\Attributes\Group( 'ms-required' )]
	public function test_privileged_invitations_are_stopped_before_storage() :void {
		global $wpdb;
		if ( !is_multisite() ) {
			$this->markTestSkipped( 'Requires WordPress multisite.' );
		}
		$id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->restrict();
		$this->assertDenied( fn() => wpmu_signup_user( 'shieldinvite', 'shieldinvite@example.org', [
			'add_to_blog' => get_current_blog_id(),
			'new_role'    => 'administrator',
		] ) );
		$this->assertNull( $wpdb->get_var( "SELECT user_login FROM {$wpdb->signups} WHERE user_login = 'shieldinvite'" ) );
		$key = 'new_user_'.wp_generate_password( 20, false );
		$invite = [ 'user_id' => $id, 'email' => get_userdata( $id )->user_email, 'role' => 'administrator' ];
		$this->assertDenied( fn() => add_option( $key, $invite ) );
		$this->assertFalse( get_option( $key ) );
		$invite[ 'role' ] = 'editor';
		$this->assertTrue( add_option( $key, $invite ) );
	}

	#[\PHPUnit\Framework\Attributes\Group( 'ms-required' )]
	public function test_network_privileges_can_be_restored_but_not_extended() :void {
		if ( !is_multisite() ) {
			$this->markTestSkipped( 'Requires WordPress multisite.' );
		}
		$existing = self::factory()->user->create();
		$other = self::factory()->user->create();
		$this->assertTrue( grant_super_admin( $existing ) );
		$this->restrict();
		$this->assertTrue( revoke_super_admin( $existing ) );
		$this->assertTrue( grant_super_admin( $existing ) );
		$this->assertDenied( fn() => grant_super_admin( $other ) );
		$this->assertFalse( is_super_admin( $other ) );
		$this->assertTrue( is_super_admin( $existing ) );
	}

	public function test_disabled_restriction_leaves_grants_and_credentials_alone() :void {
		$id = $this->loginAsAdministrator();
		$this->restrict( false );
		$user = new \WP_User( self::factory()->user->create() );
		$user->add_cap( 'manage_options' );
		$this->assertTrue( ( new \WP_User( $user->ID ) )->has_cap( 'manage_options' ) );
		$this->assertIsArray( \WP_Application_Passwords::create_new_application_password( $id, [ 'name' => 'Allowed' ] ) );
	}
}
