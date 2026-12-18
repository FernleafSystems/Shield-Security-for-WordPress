<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\SecurityAdmin\Lib\SecurityAdmin\Restrictions;

/**
 * Protect persistent grants, leaving ordinary role assignments and runtime capability filters alone.
 * SecurityAdminController installs these restrictions only for non-Security Admin requests.
 */
class PrivilegedCapabilities extends Base {

	private const PROTECTED = [
		'manage_options',
		'promote_users',
		'install_plugins',
		'activate_plugins',
		'edit_plugins',
		'edit_themes',
	];

	// Per-site snapshots allow a reset to restore grants removed earlier in this request.
	private array $originalRoles = [];
	private array $originalUsers = [];
	private array $pendingRoles = [];

	protected function canRun() :bool {
		return self::con()->opts->optIs( 'admin_access_restrict_privileges', 'Y' );
	}

	protected function run() {
		( new RoleAssignmentChecks( $this ) )->register();
		// These actions see the final write, including updates by metadata ID, after the short-circuit filters.
		add_action( 'add_user_meta', [ $this, 'checkUserGrant' ], \PHP_INT_MAX, 3 );
		add_action( 'update_user_meta', [ $this, 'checkUserUpdate' ], \PHP_INT_MAX, 4 );
		add_action( 'delete_user_meta', [ $this, 'beforeUserDelete' ], \PHP_INT_MAX, 3 );
		// The generic filter runs after the option-specific filter.
		add_filter( 'pre_update_option', [ $this, 'restrictRoleGrants' ], \PHP_INT_MAX, 3 );
		add_action( 'delete_option', [ $this, 'beforeDelete' ], \PHP_INT_MAX );
		$this->watchRoleOption();
		add_action( 'switch_blog', [ $this, 'watchRoleOption' ] );
	}

	public function checkUserUpdate( $metaID, $userID, $key, $value ) :void {
		$this->checkUserGrant( $userID, $key, $value );
	}

	public function beforeUserDelete( $metaIDs, $userID, $key ) :void {
		// WP_User::remove_all_caps() deletes the row instead of saving an empty list.
		if ( $userID && !wp_installing() && self::siteForKey( $key ) ) {
			$this->rememberUser( $userID, $key );
		}
	}

	public function checkUserGrant( $userID, $key, $value ) :void {
		$site = self::siteForKey( $key );
		if ( !$site || wp_installing() ) {
			return;
		}

		$original = $this->rememberUser( $userID, $key );
		if ( !\is_array( $value ) || $value === $original ) {
			return;
		}

		if ( $this->wouldGrant( $site, $original, $value, $this->siteRoles( $site ) ) ) {
			// WP_User ignores a failed metadata save and would continue using the modified object.
			wp_die( self::denialMessage(), '', [ 'response' => 403 ] );
		}
	}

	public static function denialMessage() :string {
		return esc_html__( 'Only a Security Admin can grant these user permissions.', 'wp-simple-firewall' );
	}

	/** Check the same writes before a form, REST request or invitation has side effects. */
	public function wouldGrantRoles( int $userID, int $site, array $assignments ) :bool {
		global $wpdb;
		$key = $wpdb->get_blog_prefix( $site ).'capabilities';
		$roles = $this->siteRoles( $site );
		$original = $userID ? $this->rememberUser( $userID, $key ) : [];
		// WP_User::set_role() replaces role keys but retains direct overrides.
		$candidate = \array_diff_key( $original, $roles );
		foreach ( $assignments as $role ) {
			if ( \is_string( $role ) && $role !== '' ) {
				$candidate[ $role ] = true;
				// REST adds each role separately.
				if ( $this->wouldGrant( $site, $original, $candidate, $roles ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private function siteRoles( int $site ) :array {
		global $wpdb;
		$key = $wpdb->get_blog_prefix( $site ).'user_roles';
		return (array)( $site === get_current_blog_id() ? get_option( $key ) : get_blog_option( $site, $key ) );
	}

	private function wouldGrant( int $site, array $original, array $value, array $roles ) :bool {
		global $wpdb;
		$startingRoles = $this->originalRoles[ $wpdb->get_blog_prefix( $site ).'user_roles' ] ?? $roles;
		$before = self::effectiveCaps( $original, $startingRoles );

		// A direct grant persists even after the user loses the role that supplied it.
		// Also check the original registry in case a role is being temporarily rebuilt.
		return self::newGrants( $original, $value )
			   || self::newGrants( $before, self::effectiveCaps( $value, $roles ) )
			   || ( $startingRoles !== $roles && self::newGrants( $before, self::effectiveCaps( $value, $startingRoles ) ) );
	}

	private function rememberUser( $userID, $key ) :array {
		if ( !isset( $this->originalUsers[ $key ][ $userID ] ) ) {
			$stored = get_user_meta( $userID, $key, true );
			$this->originalUsers[ $key ][ $userID ] = \is_array( $stored ) ? $stored : [];
		}
		return $this->originalUsers[ $key ][ $userID ];
	}

	// Match WP_User::get_role_caps(): role keys in metadata order, then direct overrides.
	private static function effectiveCaps( array $userCaps, array $roles ) :array {
		$caps = [];
		foreach ( \array_keys( $userCaps ) as $role ) {
			if ( isset( $roles[ $role ][ 'capabilities' ] ) ) {
				$caps = \array_merge( $caps, (array)$roles[ $role ][ 'capabilities' ] );
			}
		}
		return \array_merge( $caps, $userCaps );
	}

	// A WP_User on multisite can write another site's metadata without switching blogs.
	private static function siteForKey( $key ) :int {
		global $wpdb;
		if ( $key === $wpdb->get_blog_prefix().'capabilities' ) {
			return get_current_blog_id();
		}
		if ( is_multisite() && \preg_match( '/^'.\preg_quote( $wpdb->base_prefix, '/' ).'(?:(\d+)_)?capabilities$/D', $key, $matches ) ) {
			return (int)( $matches[ 1 ] ?? 1 );
		}
		return 0;
	}

	public function watchRoleOption() :void {
		global $wpdb;
		add_filter( 'sanitize_option_'.$wpdb->get_blog_prefix().'user_roles', [ $this, 'filterNewRegistry' ], \PHP_INT_MAX, 2 );
	}

	public function beforeDelete( $key ) :void {
		global $wpdb;
		if ( $key === $wpdb->get_blog_prefix().'user_roles' && !wp_installing() ) {
			$this->originalRoles[ $key ] ??= (array)get_option( $key );
		}
	}

	// add_option() has no pre-update filter. Leave updates to the later pre_update_option hook.
	public function filterNewRegistry( $value, $key ) {
		return !wp_installing() && get_option( $key ) === false ? $this->restrictRoleGrants( $value, $key, [] ) : $value;
	}

	/**
	 * Plugins can update roles on every request. Keep their unrelated changes, including revocations,
	 * without interrupting the site or allowing a new privileged grant.
	 */
	public function restrictRoleGrants( $value, $key, $old ) {
		global $wpdb;
		if ( $key !== $wpdb->get_blog_prefix().'user_roles' || !\is_array( $value ) || wp_installing() ) {
			return $value;
		}

		$this->originalRoles[ $key ] ??= (array)$old;
		foreach ( $value as $role => $definition ) {
			$caps = $definition[ 'capabilities' ] ?? null;
			if ( !\is_array( $caps ) ) {
				continue;
			}
			$before = (array)( $old[ $role ][ 'capabilities' ] ?? [] );
			$original = $this->originalRoles[ $key ][ $role ][ 'capabilities' ] ?? [];
			$grants = self::newGrants( $before, $caps, (array)$original );
			if ( empty( $grants ) ) {
				continue;
			}
			// Only undo the denied grants. A raw option update need not match the active role object.
			$roles = wp_roles();
			$object = $roles->role_key === $key ? $roles->get_role( $role ) : null;
			if ( $object === null && isset( $roles->roles[ $role ] ) && $roles->role_key === $key ) {
				// add_role() constructs its object from the original input AFTER update_option() returns.
				$this->pendingRoles[ $key ][ $role ] = \array_fill_keys( $grants, true ) + ( $this->pendingRoles[ $key ][ $role ] ?? [] );
				add_filter( 'role_has_cap', [ $this, 'checkRoleCaps' ], 0, 3 );
				add_filter( 'user_has_cap', [ $this, 'checkInheritedCaps' ], 0, 4 );
			}
			foreach ( $grants as $cap ) {
				self::restoreCap( $value[ $role ][ 'capabilities' ], $before, $cap );
				if ( $roles->role_key === $key && isset( $roles->roles[ $role ] ) ) {
					self::restoreCap( $roles->roles[ $role ][ 'capabilities' ], $before, $cap );
				}
				if ( $object !== null ) {
					self::restoreCap( $object->capabilities, $before, $cap );
				}
			}
			self::con()->comps->events->fireEvent( 'role_grant_blocked', [
				'audit_params' => [
					'role'         => sanitize_text_field( (string)$role ),
					'capabilities' => \implode( ', ', $grants ),
				],
			] );
		}
		return $value;
	}

	public function checkRoleCaps( $caps, $cap, $role ) :array {
		$denied = $this->pendingRoles[ wp_roles()->role_key ][ $role ] ?? [];
		if ( $denied ) {
			$this->cleanRoleObject( $role, $denied );
			$caps = \array_diff_key( $caps, $denied );
		}
		return $caps;
	}

	public function checkInheritedCaps( $caps, $required, $args, $user ) :array {
		global $wpdb;
		$key = $wpdb->get_blog_prefix( $user->get_site_id() ).'user_roles';
		$denied = [];
		foreach ( $user->roles as $role ) {
			$pending = $this->pendingRoles[ $key ][ $role ] ?? [];
			if ( $pending ) {
				$denied += $pending;
				if ( wp_roles()->role_key === $key ) {
					$this->cleanRoleObject( $role, $pending );
				}
			}
		}
		if ( $denied && \array_intersect_key( $caps, $denied ) ) {
			// Ask core to resolve other roles and direct grants without resetting unrelated runtime caps.
			$clean = ( clone $user )->get_role_caps();
			foreach ( \array_keys( $denied ) as $cap ) {
				if ( empty( $clean[ $cap ] ) ) {
					unset( $caps[ $cap ], $user->allcaps[ $cap ] );
				}
			}
		}
		return $caps;
	}

	private function cleanRoleObject( string $role, array $denied ) :void {
		$object = get_role( $role );
		if ( $object !== null ) {
			$object->capabilities = \array_diff_key( $object->capabilities, $denied );
		}
	}

	private static function restoreCap( array &$caps, array $before, string $cap ) :void {
		if ( isset( $before[ $cap ] ) ) {
			$caps[ $cap ] = $before[ $cap ];
		}
		else {
			unset( $caps[ $cap ] );
		}
	}

	private static function newGrants( array $old, array $new, array $original = [] ) :array {
		return \array_filter( self::PROTECTED, static function ( string $cap ) use ( $old, $new, $original ) {
			return !empty( $new[ $cap ] ) && empty( $old[ $cap ] ) && empty( $original[ $cap ] );
		} );
	}
}
