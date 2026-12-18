<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\SecurityAdmin\Lib\SecurityAdmin\Restrictions;

/** Validate the inviter or editor before WordPress saves a partial change or sends an invitation. */
class RoleAssignmentChecks {

	private PrivilegedCapabilities $grants;
	private array $networkAdmins = [];

	public function __construct( PrivilegedCapabilities $grants ) {
		$this->grants = $grants;
	}

	public function register() :void {
		add_action( 'user_profile_update_errors', [ $this, 'checkProfile' ], \PHP_INT_MAX, 3 );
		add_filter( 'wp_pre_insert_user_data', [ $this, 'checkUserData' ], \PHP_INT_MAX, 4 );
		add_filter( 'rest_dispatch_request', [ $this, 'checkRest' ], \PHP_INT_MAX, 4 );
		add_action( 'check_admin_referer', [ $this, 'checkBulk' ], \PHP_INT_MAX, 2 );
		if ( is_multisite() ) {
			add_filter( 'signup_user_meta', [ $this, 'checkSignup' ], \PHP_INT_MAX );
			add_action( 'add_option', [ $this, 'checkInvitation' ], \PHP_INT_MAX, 2 );
			add_filter( 'pre_update_site_option_site_admins', [ $this, 'checkNetworkAdmins' ], \PHP_INT_MAX, 4 );
			add_filter( 'pre_add_site_option_site_admins', [ $this, 'checkNewNetworkAdmins' ], \PHP_INT_MAX, 3 );
		}
	}

	public function checkProfile( $errors, $update, $user ) :void {
		if ( isset( $user->role ) && $this->grants->wouldGrantRoles( (int)( $user->ID ?? 0 ), get_current_blog_id(), [ $user->role ] ) ) {
			$errors->add( 'shield_security_admin_required', PrivilegedCapabilities::denialMessage() );
		}
	}

	// The fourth filter argument is available from WordPress 5.8. The metadata guard covers older versions.
	public function checkUserData( $data, $update, $userID, $input = null ) {
		if ( $input !== null && !wp_installing() ) {
			$role = $input[ 'role' ] ?? ( $update ? '' : get_option( 'default_role' ) );
			if ( $role && $this->grants->wouldGrantRoles( (int)$userID, get_current_blog_id(), [ $role ] ) ) {
				return []; // wp_insert_user() rejects empty data before writing the user row.
			}
		}
		return $data;
	}

	// The users controller expects an object from rest_pre_insert_user, so return errors at dispatch.
	public function checkRest( $result, $request, $route, $handler ) {
		$callback = $handler[ 'callback' ] ?? null;
		if ( $result !== null || !\is_array( $callback ) || !$callback[ 0 ] instanceof \WP_REST_Users_Controller
			 || !\in_array( $callback[ 1 ], [ 'create_item', 'update_item', 'update_current_item' ], true )
			 || empty( $request[ 'roles' ] ) ) {
			return $result;
		}
		$id = $callback[ 1 ] === 'update_current_item' ? get_current_user_id() : (int)$request[ 'id' ];
		return $this->grants->wouldGrantRoles( $id, get_current_blog_id(), (array)$request[ 'roles' ] )
			? new \WP_Error( 'shield_security_admin_required', PrivilegedCapabilities::denialMessage(), [ 'status' => 403 ] )
			: $result;
	}

	public function checkBulk( $action, $valid ) :void {
		if ( $action === 'bulk-users' && $valid && isset( $_REQUEST[ 'new_role' ], $_REQUEST[ 'users' ] )
			 && ( isset( $_REQUEST[ 'changeit' ] ) || ( $_REQUEST[ 'action' ] ?? '' ) === 'promote' )
			 && current_user_can( 'promote_users' ) ) {
			foreach ( (array)$_REQUEST[ 'users' ] as $id ) {
				$this->checkAssignment( (int)$id, get_current_blog_id(), $_REQUEST[ 'new_role' ] );
			}
		}
	}

	public function checkSignup( $meta ) {
		if ( !empty( $meta[ 'add_to_blog' ] ) && isset( $meta[ 'new_role' ] ) ) {
			$this->checkAssignment( 0, (int)$meta[ 'add_to_blog' ], $meta[ 'new_role' ] );
		}
		return $meta;
	}

	public function checkInvitation( $key, $value ) :void {
		// Core's invite_user action fires after the invitation has already been saved.
		if ( \strpos( $key, 'new_user_' ) === 0 && isset( $value[ 'user_id' ], $value[ 'email' ], $value[ 'role' ] ) ) {
			$this->checkAssignment( (int)$value[ 'user_id' ], get_current_blog_id(), $value[ 'role' ] );
		}
	}

	private function checkAssignment( int $id, int $site, $role ) :void {
		if ( $this->grants->wouldGrantRoles( $id, $site, [ $role ] ) ) {
			wp_die( PrivilegedCapabilities::denialMessage(), '', [ 'response' => 403 ] );
		}
	}

	public function checkNewNetworkAdmins( $value, $key, $network ) {
		return $this->checkNetworkAdmins( $value, false, $key, $network );
	}

	public function checkNetworkAdmins( $value, $old, $key, $network ) {
		if ( !wp_installing() && \is_array( $value ) ) {
			$this->networkAdmins[ $network ] ??= $old === false ? [ 'admin' ] : (array)$old;
			if ( \array_diff( $value, $this->networkAdmins[ $network ] ) ) {
				wp_die( PrivilegedCapabilities::denialMessage(), '', [ 'response' => 403 ] );
			}
		}
		return $value;
	}
}
