<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

class NotifyWhitelist {

	use ExecOnce;
	use PluginControllerConsumer;

	protected function canRun() :bool {
		return true;
	}

	protected function run() {
		$legacyCronHook = self::con()->prefix( SiteRepository::OLD_NOTIFY_CRON );

		// Client sites receive the sync profile, not this site's own settings, so saving those settings syncs nothing.
		// Bypass IPs are sent to client sites along with the profile, so a new one is synced.
		add_action( 'shield/event', function ( string $event ) {
			if ( $event === 'ip_bypass_add' ) {
				$this->queueActiveSitesForSync();
			}
		} );

		add_action( $legacyCronHook, function () {
			$this->queueActiveSitesForSync();
		} );
	}

	private function queueActiveSitesForSync() :void {
		try {
			self::con()->comps->import_export->queueAllActiveSitesForSync();
		}
		catch ( \Throwable $e ) {
		}
	}
}
