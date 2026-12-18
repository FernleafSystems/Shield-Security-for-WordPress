<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\SecurityAdmin\Lib\SecurityAdmin\Restrictions;

use FernleafSystems\Wordpress\Services\Services;

class AdminApplicationPasswords extends Base {

	protected function canRun() :bool {
		return self::con()->opts->optIs( 'admin_access_restrict_privileges', 'Y' )
			   && \class_exists( \WP_Application_Passwords::class );
	}

	protected function run() {
		add_filter( 'map_meta_cap', [ $this, 'restrictCreation' ], \PHP_INT_MAX, 4 );
		add_action( 'wp_authorize_application_password_request_errors', [ $this, 'explainRestriction' ], 10, 3 );
		add_action( 'wp_create_application_password_form', [ $this, 'showUnlockLink' ] );
		// The application passwords API can also be called without a capability check.
		add_filter( 'add_user_metadata', [ $this, 'checkCredentials' ], \PHP_INT_MAX, 4 );
		add_filter( 'update_user_metadata', [ $this, 'checkCredentials' ], \PHP_INT_MAX, 4 );
		add_filter( 'update_user_metadata_by_mid', [ $this, 'checkByID' ], \PHP_INT_MAX, 4 );
	}

	public function restrictCreation( $caps, $cap, $userID, $args ) {
		if ( $cap === 'create_app_password' && $this->isAdmin( $args[ 0 ] ?? $userID ) ) {
			$caps[] = 'do_not_allow';
		}
		return $caps;
	}

	public function explainRestriction( $errors, $request, $user ) :void {
		if ( $this->isAdmin( $user->ID ) ) {
			$errors->add( 'shield_security_admin_required', esc_html__( 'Unlock Security Admin in WordPress before connecting this application, then try again.', 'wp-simple-firewall' ) );
		}
	}

	public function showUnlockLink( $user ) :void {
		if ( $this->isAdmin( $user->ID ) ) {
			echo '<p>'.esc_html__( 'Creating an administrator application password requires Security Admin approval.', 'wp-simple-firewall' )
				 .' '.self::con()->comps->sec_admin->unlockLink( __( 'Unlock Now', 'wp-simple-firewall' ) ).'</p>';
		}
	}

	public function checkByID( $check, $metaID, $value, $key ) {
		if ( $check === null && \is_array( $value ) && ( $key === false || $key === \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS ) ) {
			$meta = get_metadata_by_mid( 'user', $metaID );
			if ( $meta ) {
				$check = $this->checkCredentials( $check, $meta->user_id, $key === false ? $meta->meta_key : $key, $value );
			}
		}
		return $check;
	}

	public function checkCredentials( $check, $userID, $key, $value ) {
		if ( $check === null && $key === \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS && \is_array( $value ) ) {
			// Compare hashes only. Renames, usage timestamps, UUID migrations and revocations must still work.
			$stored = (array)get_user_meta( $userID, $key, true );
			if ( \array_diff( \array_column( $value, 'password' ), \array_column( $stored, 'password' ) )
				 && $this->isAdmin( $userID ) ) {
				return false;
			}
		}
		return $check;
	}

	private function isAdmin( $userID ) :bool {
		$user = get_user_by( 'id', $userID );
		if ( !$user instanceof \WP_User ) {
			return false;
		}
		if ( Services::WpUsers()->isUserAdmin( $user ) ) {
			return true;
		}
		// Application passwords are shared across sites. Only check memberships on credential creation.
		if ( is_multisite() ) {
			foreach ( get_blogs_of_user( $user->ID ) as $site ) {
				if ( (int)$site->userblog_id !== get_current_blog_id()
					 && Services::WpUsers()->isUserAdmin( new \WP_User( $user->ID, '', $site->userblog_id ) ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
