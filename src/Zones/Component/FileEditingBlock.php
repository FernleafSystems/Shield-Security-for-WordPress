<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class FileEditingBlock extends Base {

	public function title() :string {
		return __( 'Restrict WP File Editing', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Restrict the ability to edit files from within the WordPress admin area.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Turn off file editing in the WordPress dashboard', 'wp-simple-firewall' ),
			'why'    => __( 'WordPress lets administrators edit plugin and theme code from the dashboard. Anyone who gets into an administrator account could use it to add malicious code to this site.', 'wp-simple-firewall' ),
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function status() :array {
		$status = parent::status();

		if ( self::con()->opts->optIs( 'disable_file_editing', 'Y' ) ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
		}
		elseif ( !$this->administratorCanEditFiles() ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
			$status[ 'exp' ][] = __( 'WordPress already blocks file editing on this site, without this setting.', 'wp-simple-firewall' );
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = __( "It's possible to edit files from within the WordPress admin area.", 'wp-simple-firewall' );
		}

		return $status;
	}

	/**
	 * WordPress's own answer to whether an administrator may use the plugin and theme file editors. It takes in
	 * DISALLOW_FILE_EDIT, DISALLOW_FILE_MODS, and whatever a host or another plugin does through WordPress's
	 * capability filters. It's asked of an administrator, not whoever is looking, as this status is also built where
	 * nobody is logged in, such as for reports. Shield's own setting is checked before this, as Shield doesn't enforce
	 * it on whitelisted requests, so WordPress's answer here can be yes while the setting is on. With no administrator
	 * to ask about, it's taken as yes, so the item is raised as it was before WordPress was asked.
	 */
	private function administratorCanEditFiles() :bool {
		$admin = $this->anAdministrator();
		return $admin === null || user_can( $admin, 'edit_plugins' ) || user_can( $admin, 'edit_themes' );
	}

	/**
	 * On multisite only a super admin may ever use the file editors, so that's who is asked about. WordPress keeps
	 * the list's keys when it removes one, so the first isn't always at 0.
	 */
	private function anAdministrator() :?\WP_User {
		if ( is_multisite() ) {
			$login = (string)\current( get_super_admins() );
			$user = $login === '' ? false : get_user_by( 'login', $login );
		}
		else {
			$user = \current( get_users( [
				'role'   => 'administrator',
				'number' => 1,
			] ) );
		}
		return $user instanceof \WP_User ? $user : null;
	}
}
