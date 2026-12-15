<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\ProfileRepository;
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
		add_action( 'shield/event', function ( string $event ) {
			if ( $event === 'ip_bypass_add' ) {
				$this->queueActiveSitesForSync( true );
			}
		} );

		add_action( $legacyCronHook, function () {
			$this->queueActiveSitesForSync();
		} );
	}

	private function queueActiveSitesForSync( bool $bypassAdded = false ) :void {
		try {
			if ( $bypassAdded && !( new ProfileRepository() )->defaultProfileSharesIpRules() ) {
				return;
			}
			self::con()->comps->import_export->queueAllActiveSitesForSync();
		}
		catch ( \Throwable $e ) {
		}
	}
}
