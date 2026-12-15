<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\ProfileRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcutMenu;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcuts;

class SidebarShortcutUpdate extends BaseAction {

	use Traits\SecurityAdminRequired;

	public const SLUG = 'sidebar_shortcut_update';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$menu = new SidebarShortcutMenu();
		$destinations = $menu->destinations();
		$op = $this->fields()->string( 'op', '' );
		$success = self::con()->isPluginAdmin() && ( new SidebarShortcuts() )->change(
			$op, $this->fields()->string( 'shortcut', '' ), $destinations
		);
		if ( $success ) {
			try {
				$sync = self::con()->comps->import_export;
				if ( $sync->isSyncEnabled() && ( new ProfileRepository() )->defaultProfileSharesShortcuts() ) {
					$sync->queueAllActiveSitesForSync( \MINUTE_IN_SECONDS );
				}
			}
			catch ( \Throwable $e ) {
				// The local change is saved. The next regular sync also pulls the latest list.
			}
		}

		$this->response()->setPayload( [
			'items'   => $menu->items( $destinations ),
			'message' => $success
				? ( $op === 'add' ? __( 'Shortcut added.', 'wp-simple-firewall' ) : __( 'Shortcut removed.', 'wp-simple-firewall' ) )
				: __( 'Could not update the shortcut. Check the current list and try again.', 'wp-simple-firewall' ),
		] )->setPayloadSuccess( $success );
	}
}
