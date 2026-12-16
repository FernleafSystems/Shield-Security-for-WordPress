<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Database;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\{
	Mfa\Ops as MfaDB,
	Reports\Ops as ReportsDB,
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\ActivityLogRetentionPolicy;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Provider\Email;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Traffic\Lib\RequestLogRetentionPolicy;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

class CleanDatabases {

	use PluginControllerConsumer;

	/**
	 * Holds when the request and activity logs were last cleared of every expired row.
	 */
	public const LOGS_CLEANED_AT_OPTION = 'logs_cleaned_at';

	/**
	 * Seconds one clean may spend deleting, kept well inside typical host request and query limits.
	 */
	private const CLEAN_TIME_BUDGET = 20;

	private const ID_RANGE = 10000;

	private const IPS_DELETE_LIMIT = 10000;

	public function all() {
		( new CleanIpRules() )->all();
		$this->cleanBotSignals();
		$this->cleanUserMeta();
		$this->cleanOldEmail2FA();
		$this->cleanStaleReports();
		( new CleanScansDB() )->run();
		( new CleanMalwareDB() )->run();
		$this->purgeUnreferencedIPs();
		$this->purgeNotRequiredDBs();
	}

	public function cleanBotSignals() :void {
		self::con()
			->db_con
			->bot_signals
			->getQueryDeleter()
			->addWhereOlderThan( Timestamp::Shift( Services::Request()->ts(), '-2 weeks' ), 'updated_at' )
			->query();
	}

	/**
	 * Runs hourly, so each run has little to delete. A run that can't finish within its time budget leaves the rest
	 * to the next one.
	 */
	public function cleanRequestLogs() :void {
		$deadline = \microtime( true ) + self::CLEAN_TIME_BUDGET;
		$activityCleaned = $this->cleanActivityLogsByPolicy( $deadline );
		// Not skipped when the activity logs fail, so one table's failure can't leave the other uncleaned.
		$requestsCleaned = $this->cleanUnreferencedRequestLogsByPolicy( $deadline );
		if ( $activityCleaned && $requestsCleaned ) {
			\update_option( self::con()->prefix( self::LOGS_CLEANED_AT_OPTION ), Services::Request()->ts(), false );
		}
	}

	/**
	 * When the logs were last cleared of every expired row, or 0 if that hasn't happened yet.
	 */
	public function logsCleanedAt() :int {
		return (int)\get_option( self::con()->prefix( self::LOGS_CLEANED_AT_OPTION ), 0 );
	}

	/**
	 * Whether expired logs have gone uncleared for over 2 days, counting from installation if they never have been.
	 */
	public function isLogsCleanOverdue() :bool {
		$since = \max( $this->logsCleanedAt(), self::con()->comps->opts_lookup->getInstalledAt() );
		return Services::Request()->ts() - $since > 2*\DAY_IN_SECONDS;
	}

	private function cleanActivityLogsByPolicy( float $deadline ) :bool {
		$policy = new ActivityLogRetentionPolicy();
		$retentionByEvent = $policy->retentionSecondsByEvent();
		$now = Services::Request()->ts();
		$table = self::con()->db_con->activity_logs->getTable();

		$groupedEvents = [];
		foreach ( $retentionByEvent as $event => $seconds ) {
			$groupedEvents[ $seconds ][] = esc_sql( $event );
		}

		$expired = [];
		foreach ( $groupedEvents as $seconds => $events ) {
			$expired[] = sprintf( "( `created_at` < %d AND `event_slug` IN ('%s') )", $now - $seconds, \implode( "','", $events ) );
		}
		$expired[] = empty( $retentionByEvent ) ?
			sprintf( '`created_at` < %d', $now - $policy->defaultRetentionSeconds() )
			: sprintf( "( `created_at` < %d AND `event_slug` NOT IN ('%s') )",
				$now - $policy->defaultRetentionSeconds(),
				\implode( "','", \array_merge( ...\array_values( $groupedEvents ) ) )
			);

		return $this->deleteInIdRanges(
			$table,
			\implode( ' OR ', $expired ),
			$this->selectId( sprintf( 'SELECT MIN(`id`) FROM `%s`', $table ) ),
			$this->lastIdCreatedBefore(
				$table,
				$now - \min( \array_merge( [ $policy->defaultRetentionSeconds() ], \array_keys( $groupedEvents ) ) )
			),
			$deadline
		);
	}

	private function cleanUnreferencedRequestLogsByPolicy( float $deadline ) :bool {
		$con = self::con();
		$retention = ( new RequestLogRetentionPolicy() )->retentionSeconds();
		$now = Services::Request()->ts();
		$reqTable = $con->db_con->req_logs->getTable();
		$activityTable = $con->db_con->activity_logs->getTable();

		// The lookups below can take a moment on a large table, so don't start them once the time is spent.
		if ( \microtime( true ) >= $deadline ) {
			return false;
		}

		return $this->deleteInIdRanges(
			$reqTable,
			sprintf( '( `created_at` < %d OR ( `transient`=1 AND `created_at` < %d ) )
				AND NOT EXISTS ( SELECT 1 FROM `%s` AS `activity` WHERE `activity`.`req_ref`=`%s`.`id` )',
				$now - $retention[ 'standard' ],
				$now - $retention[ 'transient' ],
				$activityTable,
				$reqTable
			),
			// Rows that activity logs reference are kept, so start from the oldest row none references.
			$this->selectId( sprintf(
				'SELECT `req`.`id` FROM `%s` AS `req`
					LEFT JOIN `%s` AS `activity` ON `activity`.`req_ref`=`req`.`id`
					WHERE `activity`.`id` IS NULL
					ORDER BY `req`.`id` ASC LIMIT 1',
				$reqTable,
				$activityTable
			) ),
			$this->lastIdCreatedBefore( $reqTable, $now - $retention[ 'transient' ] ),
			$deadline
		);
	}

	private function lastIdCreatedBefore( string $table, int $timestamp ) :?int {
		return $this->selectId( sprintf( 'SELECT MAX(`id`) FROM `%s` WHERE `created_at` < %d', $table, $timestamp ) );
	}

	/**
	 * @return ?int null if the query failed, so a failed lookup can't pass for an empty table.
	 */
	private function selectId( string $sql ) :?int {
		$WPDB = Services::WpDb()->loadWpdb();
		$id = $WPDB->get_var( $sql );
		return empty( $WPDB->last_error ) ? (int)$id : null;
	}

	/**
	 * Log ids rise with created_at, so expired rows are deleted by walking the primary key in fixed ranges, from
	 * $fromId to $toId. Each statement stays small, so a host's query time limit can't roll the whole clean back.
	 * @return bool whether the walk reached $toId
	 */
	private function deleteInIdRanges( string $table, string $where, ?int $fromId, ?int $toId, float $deadline ) :bool {
		if ( $fromId === null || $toId === null ) {
			return false;
		}
		$id = $fromId;
		while ( $id > 0 && $id <= $toId ) {
			if ( \microtime( true ) >= $deadline ) {
				return false;
			}
			$deleted = Services::WpDb()->doSql( sprintf( 'DELETE FROM `%s` WHERE `id` >= %d AND `id` < %d AND ( %s )',
				$table,
				$id,
				$id + self::ID_RANGE,
				$where
			) );
			if ( $deleted === false ) {
				return false;
			}
			// Skip straight past any stretch of ids that has already been deleted.
			$id = $this->selectId( sprintf( 'SELECT MIN(`id`) FROM `%s` WHERE `id` >= %d', $table, $id + self::ID_RANGE ) );
			if ( $id === null ) {
				return false;
			}
		}
		return true;
	}

	public function cleanStaleReports() :void {
		/** @var ReportsDB\Delete $deleter */
		$deleter = self::con()->db_con->reports->getQueryDeleter();
		$deleter->filterByProtected( false )
				->addWhereOlderThan( Timestamp::Shift( Timestamp::StartOf( 'day', Services::Request()->ts() ), '-1 day' ) )
				->query();
	}

	/**
	 * Delete all the user meta rows where there is no corresponding User ID.
	 * WARNING: GREAT CARE MUST ALWAYS BE TAKEN WHEN EDITING THIS QUERY TO ENSURE WE DELETE ONLY FROM `meta`
	 */
	private function cleanUserMeta() {
		Services::WpDb()->doSql( sprintf(
			'DELETE `meta` FROM `%s` as `meta`
				LEFT JOIN `%s` as `users` on `users`.`ID`=`meta`.`user_id`
				WHERE `users`.`ID` IS NULL;',
			self::con()->db_con->user_meta->getTable(),
			Services::WpDb()->getTable_Users()
		) );
	}

	private function cleanOldEmail2FA() {
		/** @var MfaDB\Delete $deleter */
		$deleter = self::con()->db_con->mfa->getQueryDeleter();
		$deleter->filterBySlug( Email::ProviderSlug() )
				->addWhereOlderThan( Services::Request()->ts() - 10*\MINUTE_IN_SECONDS )
				->query();
	}

	public function purgeNotRequiredDBs() :void {
		$con = self::con();
		if ( empty( $con->comps->file_locker->getFilesToLock() ) ) {
			$con->comps->file_locker->purge();
		}
	}

	/**
	 * IPs created in the last hour are left alone: the request that created one may not have written its log yet.
	 */
	public function purgeUnreferencedIPs() :void {
		$con = self::con();
		$ipsTable = $con->db_con->ips->getTable();

		$notReferenced = \implode( ' ', \array_map(
			fn( string $table ) => sprintf( 'AND NOT EXISTS ( SELECT 1 FROM `%s` AS `ref` WHERE `ref`.`ip_ref`=`%s`.`id` )', $table, $ipsTable ),
			[
				$con->db_con->req_logs->getTable(),
				$con->db_con->bot_signals->getTable(),
				$con->db_con->ip_rules->getTable(),
				$con->db_con->user_meta->getTable(),
			]
		) );

		$deadline = \microtime( true ) + self::CLEAN_TIME_BUDGET;
		do {
			$deleted = Services::WpDb()->doSql( sprintf( 'DELETE FROM `%s` WHERE `created_at` < %d %s LIMIT %d',
				$ipsTable,
				Services::Request()->ts() - \HOUR_IN_SECONDS,
				$notReferenced,
				self::IPS_DELETE_LIMIT
			) );
		} while ( $deleted === self::IPS_DELETE_LIMIT && \microtime( true ) < $deadline );
	}
}
