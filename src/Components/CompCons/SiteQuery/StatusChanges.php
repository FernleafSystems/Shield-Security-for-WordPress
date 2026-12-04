<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Marks each change to anything the site's status is worked out from, so that a status kept between requests is used
 * only while nothing it was worked out from has changed. The mark is a new value each time, stored on its own, so
 * any request can tell that something changed since a status was kept.
 *
 * Changes made in WordPress are heard here. Shield's own data that the status reads is marked where it's written:
 * scan results, file locks and people's two-factor methods. What changes with no signal at all, such as files edited
 * outside WordPress or a licence running out, is covered by how long a status is kept.
 */
class StatusChanges {

	use ExecOnce;
	use PluginControllerConsumer;

	private const UPDATE_LISTS = [ 'update_core', 'update_plugins', 'update_themes' ];

	protected function run() {
		$onChange = static function () :void {
			self::con()->comps->site_query->statusChanged();
		};
		foreach ( $this->hooks() as $hook ) {
			add_action( $hook, $onChange );
		}

		// Every way a person's roles and capabilities change writes their capabilities, on whichever site it is:
		// a role set, a capability granted directly, or their removal from a site.
		$onCapabilities = static function ( $metaIDs, $userID, $metaKey ) use ( $onChange ) :void {
			if ( \is_string( $metaKey ) && \substr( $metaKey, -\strlen( 'capabilities' ) ) === 'capabilities' ) {
				$onChange();
			}
		};
		foreach ( [ 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ] as $hook ) {
			add_action( $hook, $onCapabilities, 10, 3 );
		}

		// Heard once the updates waiting are deleted, not as they're about to be.
		add_action( 'deleted_site_transient', static function ( $transient ) use ( $onChange ) :void {
			if ( \in_array( $transient, self::UPDATE_LISTS, true ) ) {
				$onChange();
			}
		} );
	}

	public function current() :string {
		return (string)Services::WpGeneral()->getOption( $this->optionKey(), '' );
	}

	public function mark() :void {
		// Deleting the plugin deletes its settings and deactivates it, changes that would otherwise put the mark back.
		if ( !self::con()->plugin_deleting ) {
			Services::WpGeneral()->updateOption( $this->optionKey(), \uniqid( '', true ) );
		}
	}

	public function delete() :void {
		Services::WpGeneral()->deleteOption( $this->optionKey() );
	}

	/**
	 * @return list<string>
	 */
	private function hooks() :array {
		// Shield's settings, heard once they're written, so that no request can read them before the change and
		// keep what it works out from them as if it were after.
		$settings = self::con()->prefix( 'opts_all', '_' );
		return [
			'add_option_'.$settings,
			'update_option_'.$settings,
			'delete_option_'.$settings,
			'add_site_option_'.$settings,
			'update_site_option_'.$settings,
			'delete_site_option_'.$settings,
			// Administrators, the default "admin" username, and who two-factor is required of. Roles and capabilities
			// are heard as they're written, in run().
			'user_register',
			'deleted_user',
			'granted_super_admin',
			'revoked_super_admin',
			// Plugins and themes: those installed, active and inactive, and their scan results.
			'activated_plugin',
			'deactivated_plugin',
			'deleted_plugin',
			'update_option_active_plugins',
			'update_site_option_active_sitewide_plugins',
			'switch_theme',
			'deleted_theme',
			'upgrader_process_complete',
			'_core_updated_successfully',
			// Updates waiting for WordPress, plugins and themes, once they're saved.
			'set_site_transient_update_core',
			'set_site_transient_update_plugins',
			'set_site_transient_update_themes',
		];
	}

	private function optionKey() :string {
		return self::con()->prefix( 'site_query_status_mark', '_' );
	}
}
