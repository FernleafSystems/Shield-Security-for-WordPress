<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\Bots\Calculator;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\BotSignal\BotSignalRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Components\IpAddressConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\Signals\BotSignalsRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

class CalculateVisitorBotScores {

	use IpAddressConsumer;
	use PluginControllerConsumer;

	private array $scores = [];

	private ?BotSignalRecord $record = null;

	/**
	 * Scores these signals rather than retrieving the address's own, which stores them.
	 */
	public function setRecord( BotSignalRecord $record ) :self {
		$this->record = $record;
		return $this;
	}

	public function scores() :array {
		$this->scores = ( new BuildScores() )
			->setRecord( $this->loadRecord() )
			->build();
		return $this->getActiveScores();
	}

	public function total() :int {
		return (int)\array_sum( $this->scores() );
	}

	public function probability() :int {
		return (int)\max( 0, \min( 100, $this->total() ) );
	}

	private function getActiveScores() :array {
		return \array_filter( $this->scores, fn( $score ) => $score !== -1 );
	}

	private function loadRecord() :BotSignalRecord {
		if ( $this->record !== null ) {
			return $this->record;
		}

		$ip = $this->getIP();
		if ( empty( $ip ) ) {
			$ip = self::con()->this_req->ip;
		}

		try {
			$entry = ( new BotSignalsRecord() )
				->setIP( $ip )
				->retrieve();
		}
		catch ( \Exception $e ) {
			$entry = new BotSignalRecord();
			$entry->ip = $ip;
		}

		return $entry;
	}
}