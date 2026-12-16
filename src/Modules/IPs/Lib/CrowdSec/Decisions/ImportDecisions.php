<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Decisions;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

class ImportDecisions {

	use ExecOnce;
	use PluginControllerConsumer;

	protected function canRun() :bool {
		return Services::Request()->ts() - $this->getImportInterval()
			   > self::con()->comps->crowdsec->cfg()->decisions_update_attempt_at;
	}

	protected function run() {
		$csCon = self::con()->comps->crowdsec;

		$cfg = $csCon->cfg();
		$cfg->decisions_update_attempt_at = Services::Request()->ts();
		$csCon->storeCfg( $cfg );

		$counts = $this->importDecisions();
		if ( $counts !== null ) {
			$cfg = $csCon->cfg();
			$cfg->decisions_updated_at = Services::Request()->ts();
			$cfg->decisions_ip_counts = $counts;
			$csCon->storeCfg( $cfg );
		}
	}

	public function runImport() :bool {
		return $this->importDecisions() !== null;
	}

	private function importDecisions() :?array {
		try {
			$processor = new Scopes\V2\ProcessIPs();
			$processor->minimum_expires_at = Services::Request()->ts() + 3*\DAY_IN_SECONDS;
			return $processor->run( self::con()->comps->crowdsec->getCApiWatcher()->getStreamDecisions() );
		}
		catch ( \Throwable $e ) {
			// The client can also throw a TypeError for scalar JSON. Leave the next attempt to cron.
			return null;
		}
	}

	private function getImportInterval() :int {
		$pro = self::con()->isPremiumActive();
		return (int)\max( \HOUR_IN_SECONDS, $pro ? apply_filters( 'shield/crowdsec/decisions_update_interval', \HOUR_IN_SECONDS*2 ) : \WEEK_IN_SECONDS );
	}
}
