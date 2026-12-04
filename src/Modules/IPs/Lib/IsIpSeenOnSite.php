<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\Signals\BotSignalsRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\BotSignal\BotSignalRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IPs\IPRecords;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ReqLogs\Ops as ReqLogsDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Components\IpAddressConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules\IpRuleStatus;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * Whether Shield has seen the address on the site, for every screen that says so. It has when it holds a record of a
 * request the address made:
 * - a signal of something it did (BotSignalRecord::hasActivity());
 * - the last access on one of its own IP rules, which a request that rule blocks or whitelists records, as the IP Rules
 *   table's "Last Seen" shows. A CrowdSec block kills the request before any signal is recorded, so this is often its
 *   only record. A range rule's last access is a request from any address in the range, so it doesn't count;
 * - the request log, which holds requests whether or not they recorded a signal, and keeps them after signals older
 *   than a month are cleared.
 * It only reads, so it adds no record of the address.
 */
class IsIpSeenOnSite {

	use PluginControllerConsumer;
	use IpAddressConsumer;

	private ?BotSignalRecord $signals = null;

	private ?IpRuleStatus $ruleStatus = null;

	/**
	 * Judges these signals rather than loading the address's own.
	 */
	public function setSignals( BotSignalRecord $signals ) :self {
		$this->signals = $signals;
		return $this;
	}

	public function setRuleStatus( IpRuleStatus $ruleStatus ) :self {
		$this->ruleStatus = $ruleStatus;
		return $this;
	}

	public function query() :bool {
		if ( $this->signals === null ) {
			$this->signals = ( new BotSignalsRecord() )->setIP( $this->getIP() )->load();
		}
		if ( $this->ruleStatus === null ) {
			$this->ruleStatus = new IpRuleStatus( $this->getIP() );
		}
		return $this->signals->hasActivity() || $this->hasOwnRuleAccess() || $this->hasLoggedRequest();
	}

	private function hasOwnRuleAccess() :bool {
		foreach ( $this->ruleStatus->getRules() as $rule ) {
			if ( !$rule->is_range && $rule->last_access_at > 0 ) {
				return true;
			}
		}
		return false;
	}

	private function hasLoggedRequest() :bool {
		try {
			$ipRef = ( new IPRecords() )->loadIP( $this->getIP(), false, false )->id;
		}
		catch ( \Exception $e ) {
			return false;
		}
		/** @var ReqLogsDB\Select $select */
		$select = self::con()->db_con->req_logs->getQuerySelector();
		return $select->filterByIP( (int)$ipRef )->setNoOrderBy()->first() !== null;
	}
}
