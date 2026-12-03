<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\Signals\BotSignalsRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\BotSignal\BotSignalRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Components\IpAddressConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\Bots\Calculator\CalculateVisitorBotScores;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules\IpRuleStatus;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

class IsHighReputationIP {

	use PluginControllerConsumer;
	use IpAddressConsumer;

	private ?BotSignalRecord $signals = null;

	/**
	 * Judges these signals rather than retrieving the address's own, which stores them: for a screen that only looks.
	 */
	public function setSignals( BotSignalRecord $signals ) :self {
		$this->signals = $signals;
		return $this;
	}

	public function query() :bool {
		$calculator = ( new CalculateVisitorBotScores() )->setIP( $this->getIP() );
		if ( $this->signals !== null ) {
			$calculator->setRecord( $this->signals );
		}
		return $calculator->total() > self::con()->comps->opts_lookup->getIpHighReputationMinimum();
	}

	/**
	 * Whether requests from the address are let in although it's blocked, as request handling decides it
	 * (ThisRequest::is_ip_blocked_shield_auto): its only block is an auto-block, and a high reputation exempts it from
	 * that. Its block rule is still in place, so it can still be unblocked.
	 * It's for screens that describe the address, so it only reads the address's signals, never stores them.
	 */
	public function exemptsFromBlock( IpRuleStatus $status ) :bool {
		if ( !$status->isBlocked() || $status->hasManualBlock() || $status->hasCrowdsecBlock() ) {
			return false;
		}
		if ( $this->signals === null ) {
			$this->signals = ( new BotSignalsRecord() )->setIP( $this->getIP() )->load();
		}
		return $this->query();
	}
}
