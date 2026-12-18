<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\Signals;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\BotSignal\{
	BotSignalRecord,
	LoadBotSignalRecords,
	Ops as BotSignalDB
};
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Common\IpAddressSql;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\{
	IpRuleRecord
};
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IPs\IPRecords;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\UserMeta\Ops as UserMetaDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\{
	Components\IpAddressConsumer,
	Lib\IpRules\IpRuleStatus,
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

class BotSignalsRecord {

	use IpAddressConsumer;
	use PluginControllerConsumer;

	public function delete() :bool {
		$thisReq = self::con()->this_req;
		/** @var BotSignalDB\Delete $deleter */
		$deleter = self::con()->db_con->bot_signals->getQueryDeleter();

		if ( $thisReq->ip === $this->getIP() ) {
			unset( $thisReq->botsignal_record );
		}

		try {
			return $deleter->filterByIP( ( new IPRecords() )->loadIP( $this->getIP() )->id )->query();
		}
		catch ( \Exception $e ) {
			return false;
		}
	}

	public function retrieveNotBotAt() :int {
		return (int)Services::WpDb()->getVar(
			\sprintf( "SELECT `bs`.`notbot_at`
						FROM `%s` as `bs`
						INNER JOIN `%s` as `ips`
							ON `ips`.id = `bs`.`ip_ref`
							AND %s
						ORDER BY `bs`.`updated_at` DESC
						LIMIT 1;",
				self::con()->db_con->bot_signals->getTable(),
				self::con()->db_con->ips->getTable(),
				IpAddressSql::equality( '`ips`.`ip`', $this->getIP() )
			)
		);
	}

	/**
	 * The address's signals, as load() gives them, stored.
	 * @throws \Exception
	 */
	public function retrieve() :BotSignalRecord {
		$r = $this->load();
		if ( !$this->store( $r ) ) {
			throw new \Exception( 'Failed to store bot signals.' );
		}
		return $r;
	}

	/**
	 * The address's signals brought up to date with its IP rules and logins, with signals older than a month cleared,
	 * storing nothing: an address with no record gets a new one that isn't saved. For a screen that only looks.
	 */
	public function load() :BotSignalRecord {
		$thisReq = self::con()->this_req;

		if ( $thisReq->ip === $this->getIP() && !empty( $thisReq->botsignal_record ) ) {
			return $thisReq->botsignal_record;
		}

		try {
			$r = ( new LoadBotSignalRecords() )
				->setIP( $this->getIP() )
				->loadRecord();
			$r->modified = false;
		}
		catch ( \Exception $e ) {
			$r = null;
		}

		if ( empty( $r ) ) {
			$r = new BotSignalRecord();
			$r->ip = $this->getIP();
			$r->modified = true;
		}

		$ruleStatus = new IpRuleStatus( $this->getIP() );
		if ( $ruleStatus->hasRules() ) {
			if ( $r->bypass_at === 0 && $ruleStatus->isBypass() ) {
				/** @var IpRuleRecord $ruleRecord */
				$ruleRecord = \current( $ruleStatus->getRulesForBypass() );
				$r->bypass_at = $ruleRecord->created_at;
			}
			if ( $r->offense_at === 0 && $ruleStatus->isAutoBlacklisted() ) {
				$r->offense_at = $ruleStatus->getRuleForAutoBlock()->last_access_at;
			}

			$blockRule = $this->blockRuleForTimes( $ruleStatus );
			if ( $blockRule !== null ) {
				$r->blocked_at = $blockRule->blocked_at;
				$r->unblocked_at = $blockRule->unblocked_at;
			}
		}

		if ( $r->auth_at === 0 && $r->ip_ref >= 0 ) {
			/** @var UserMetaDB\Select $userMetaSelect */
			$userMetaSelect = self::con()->db_con->user_meta->getQuerySelector();
			/** @var ?\stdClass $lastUserMetaLogin */
			$lastUserMetaLogin = $userMetaSelect->filterByIPRef( $r->ip_ref )
												->setColumnsToSelect( [ 'last_login_at' ] )
												->setOrderBy( 'last_login_at' )
												->setResultsAsVo( false )
												->first();
			if ( \is_object( $lastUserMetaLogin ) && !empty( $lastUserMetaLogin->last_login_at ) ) {
				$r->auth_at = \intval( $lastUserMetaLogin->last_login_at );
			}
		}

		/** Clean out old signals that have no bearing on bot calculations */
		foreach ( self::con()->db_con->bot_signals->getTableSchema()->getColumnNames() as $col ) {
			if ( \preg_match( '#_at$#i', $col )
				 && !\in_array( $col, [ 'created_at', 'updated_at', 'deleted_at' ] )
				 && Timestamp::Shift( Services::Request()->ts(), '-1 month', 'UTC' ) > $r->{$col} ) {
				$r->{$col} = 0;
			}
		}

		return $r;
	}

	/**
	 * The block rule whose times the signals carry: while a block is in force, the rule that decides it; once it's
	 * lifted, the block rule lifted most recently, auto-block or CrowdSec (a manual block is deleted when it's lifted).
	 */
	private function blockRuleForTimes( IpRuleStatus $ruleStatus ) :?IpRuleRecord {
		// During an in-place update, a request may still hold the outgoing release's IpRuleStatus, without this method.
		// @phpstan-ignore function.alreadyNarrowedType
		$deciding = \method_exists( $ruleStatus, 'getRuleForBlock' ) ? $ruleStatus->getRuleForBlock() : null;
		if ( $deciding !== null ) {
			return $deciding;
		}

		$lifted = null;
		foreach ( $ruleStatus->getRulesForBlock() as $rule ) {
			if ( $rule->unblocked_at > $rule->blocked_at && ( $lifted === null || $rule->unblocked_at > $lifted->unblocked_at ) ) {
				$lifted = $rule;
			}
		}
		return $lifted;
	}

	/**
	 * @throws \Exception
	 */
	public function store( BotSignalRecord $record ) :bool {

		if ( !isset( $record->id ) ) {
			$record->ip_ref = ( new IPRecords() )->loadIP( $this->getIP() )->id;
			$record->created_at = Services::Request()->ts();
			$record->updated_at = $record->created_at;
			$success = self::con()
				->db_con
				->bot_signals
				->getQueryInserter()
				->insert( $record );
			if ( $success ) {
				$record->id = (int)Services::WpDb()->loadWpdb()->insert_id;
				$success = $record->id > 0;
			}
		}
		elseif ( $record->modified ) {
			$data = $record->getRawData();
			$data[ 'updated_at' ] = Services::Request()->ts();
			$dbh = self::con()->db_con->bot_signals;
			$updater = $dbh->getQueryUpdater();
			// 0 affected rows means the row already holds these values, unless it was deleted.
			$success = $updater->updateById( $record->id, $data )
					   || ( $updater->getLastQueryResult() === 0 && $dbh->getQuerySelector()->addWhereEquals( 'id', $record->id )->count() > 0 );
			if ( $success ) {
				$record->updated_at = $data[ 'updated_at' ];
			}
		}
		else {
			$success = true;
		}

		if ( $success ) {
			$record->modified = false;
			$thisReq = self::con()->this_req;
			if ( $thisReq->ip === $record->ip ) {
				$thisReq->botsignal_record = $record;
			}
		}

		return $success;
	}

	/**
	 * @throws \LogicException
	 * @throws \Exception
	 */
	public function updateSignalFields( array $fields, ?int $ts = null ) :BotSignalRecord {

		foreach ( $fields as $field ) {
			if ( !self::con()->db_con->bot_signals->getTableSchema()->hasColumn( $field ) ) {
				throw new \LogicException( sprintf( '"%s" is not a valid column on Bot Signals', $field ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: caught by BotEventListener and BaseAutoUnblock, which log it with ErrorLog::write(); never shown.
			}
		}

		if ( $ts === null ) {
			$ts = Services::Request()->ts();
		}
		$record = clone $this->retrieve();
		foreach ( $fields as $field ) {
			$record->{$field} = $ts;
		}

		if ( !$this->store( $record ) ) {
			throw new \Exception( 'Failed to store bot signals.' );
		}

		return $record;
	}

	/**
	 * @throws \LogicException
	 * @throws \Exception
	 */
	public function updateSignalField( string $field, ?int $ts = null ) :BotSignalRecord {
		return $this->updateSignalFields( [ $field ], $ts );
	}
}
