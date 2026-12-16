<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Decisions\Scopes\V2;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Database\CleanIpRules;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Common\IpAddressSql;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\Ops as IpRulesDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\CrowdSecConstants;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;
use IPLib\{
	Factory,
	Range\Type
};

class ProcessIPs extends ProcessBase {

	public const SCOPE = CrowdSecConstants::SCOPE_IP;

	protected function preRun() {
		( new CleanIpRules() )->expired_Crowdsec();
	}

	protected function postRun() {
		( new CleanIpRules() )->duplicates_Crowdsec();
	}

	protected function processNew() :int {
		$DB = Services::WpDb();
		$now = Services::Request()->ts();
		$ipTableName = self::con()->db_con->ips->getTable();
		// Count distinct IPs excluded from insertion, including those with renewed rules.
		$eligible = \count( $this->newDecisions );
		$this->processExistingRules();
		$this->counts[ 'existing' ] = $eligible - \count( $this->newDecisions );

		$total = 0;
		foreach ( \array_chunk( $this->newDecisions, 100, true ) as $slice ) {
			$literals = IpAddressSql::literalsFromIps( \array_keys( $slice ) );
			$inserted = $DB->doSql( sprintf( 'INSERT IGNORE INTO `%s` (`ip`, `created_at`) VALUES %s;',
				$ipTableName,
				\implode( ',', \array_map( fn( $literal ) => sprintf( '(%s, %s)', $literal, $now ), $literals ) )
			) );
			$this->checkQueryResult( $inserted );

			$ipRecords = $DB->selectCustom( sprintf(
				"SELECT `id`, `ip` FROM `%s` WHERE `ip` IN (%s);",
				$ipTableName,
				\implode( ',', $literals )
			) );
			$this->checkQueryResult( $ipRecords );

			$insertValues = [];
			foreach ( $ipRecords as $ipRecord ) {
				$ip = \inet_ntop( $ipRecord[ 'ip' ] );
				if ( isset( $slice[ $ip ] ) ) {
					$insertValues[] = sprintf( "( %s, %s, '%s', %s, %s, %s, %s )",
						$ipRecord[ 'id' ], 32, IpRulesDB\Handler::T_CROWDSEC, $now, $slice[ $ip ][ 'expires_at' ], $now, $now );
				}
			}

			if ( !empty( $insertValues ) ) {
				$inserted = $DB->doSql( sprintf( 'INSERT INTO `%s` (`ip_ref`, `cidr`, `type`, `blocked_at`, `expires_at`, `updated_at`, `created_at`) VALUES %s;',
					self::con()->db_con->ip_rules->getTable(),
					\implode( ', ', $insertValues )
				) );
				$this->checkQueryResult( $inserted );
				$total += (int)$inserted;
			}
		}

		return $total;
	}

	private function processExistingRules() :void {
		$db = self::con()->db_con;
		// Keep the IN list small even when the feed contains long IPv6 addresses.
		foreach ( \array_chunk( $this->newDecisions, 300, true ) as $slice ) {
			$existing = Services::WpDb()->selectCustom( sprintf(
				"SELECT `ips`.`ip`, `ir`.`id`, `ir`.`type`, `ir`.`expires_at`,
				        (`ir`.`is_range`=0 AND `ir`.`blocked_at`>`ir`.`unblocked_at`) AS `active_single`
				 FROM `%s` AS `ips`
				 INNER JOIN `%s` AS `ir` ON `ir`.`ip_ref`=`ips`.`id`
				 WHERE `ips`.`ip` IN (%s) AND `ir`.`type` IN ('%s', '%s', '%s')",
				$db->ips->getTable(),
				$db->ip_rules->getTable(),
				\implode( ',', IpAddressSql::literalsFromIps( \array_keys( $slice ) ) ),
				IpRulesDB\Handler::T_CROWDSEC,
				IpRulesDB\Handler::T_MANUAL_BLOCK,
				IpRulesDB\Handler::T_MANUAL_BYPASS
			) );
			$this->checkQueryResult( $existing );
			// Exclude manual overrides before collecting renewals, regardless of row order.
			foreach ( $existing as $rule ) {
				if ( $rule[ 'type' ] !== IpRulesDB\Handler::T_CROWDSEC ) {
					unset( $slice[ \inet_ntop( $rule[ 'ip' ] ) ] );
				}
			}
			$renewals = [];
			foreach ( $existing as $rule ) {
				$ip = \inet_ntop( $rule[ 'ip' ] );
				unset( $this->newDecisions[ $ip ] );
				if ( $rule[ 'active_single' ] && isset( $slice[ $ip ] ) && $rule[ 'expires_at' ] < $slice[ $ip ][ 'expires_at' ] ) {
					$renewals[ (int)$rule[ 'id' ] ] = $slice[ $ip ][ 'expires_at' ];
				}
			}
			foreach ( \array_chunk( $renewals, 100, true ) as $batch ) {
				$this->extendCrowdsecRules( $batch );
			}
		}
	}

	/** @param array<int, int> $batch Expiry timestamps keyed by rule ID. */
	private function extendCrowdsecRules( array $batch ) :void {
		$cases = [];
		foreach ( $batch as $id => $expiresAt ) {
			$cases[] = sprintf( 'WHEN %d THEN %d', $id, $expiresAt );
		}
		$expiry = 'CASE `id` '.\implode( ' ', $cases ).' END';
		// Recheck at write time in case another request has lifted or extended a block.
		$updated = Services::WpDb()->doSql( sprintf(
			"UPDATE `%s` SET `expires_at`=%s, `updated_at`=%d
			 WHERE `id` IN (%s) AND `type`='%s' AND `is_range`=0
			   AND `blocked_at`>`unblocked_at` AND `expires_at`<%s",
			self::con()->db_con->ip_rules->getTable(),
			$expiry,
			Services::Request()->ts(),
			\implode( ',', \array_keys( $batch ) ),
			IpRulesDB\Handler::T_CROWDSEC,
			$expiry
		) );
		$this->checkQueryResult( $updated );
		$this->counts[ 'renewed' ] += (int)$updated;
	}

	protected function processDeleted() :int {
		$db = self::con()->db_con;
		$total = 0;
		// A DELETE with an IN subquery can scan every rule on older MySQL and MariaDB.
		foreach ( \array_chunk( $this->deletedDecisions, 250 ) as $ips ) {
			$ids = Services::WpDb()->loadWpdb()->get_col( sprintf(
				"SELECT `id` FROM `%s` WHERE `ip` IN (%s)",
				$db->ips->getTable(),
				\implode( ',', IpAddressSql::literalsFromIps( $ips ) )
			) );
			$this->checkQueryResult( $ids );
			if ( !empty( $ids ) ) {
				$deleter = $db->ip_rules->getQueryDeleter();
				$deleter
					->setNoOrderBy()
					->filterByType( IpRulesDB\Handler::T_CROWDSEC )
					->addWhereEquals( 'is_range', 0 )
					->addWhereIn( 'ip_ref', $ids )
					->query();
				$deleted = $deleter->getLastQueryResult();
				$this->checkQueryResult( $deleted );
				$total += (int)$deleted;
			}
		}
		return $total;
	}

	/** @param array|int|bool|null $result */
	private function checkQueryResult( $result ) :void {
		global $wpdb;
		// A failed wpdb read can return an empty array. Zero affected rows is a successful write.
		if ( $result === false || $result === null || !empty( $wpdb->last_error ) ) {
			throw new \RuntimeException( 'CrowdSec decision query failed.' );
		}
	}

	protected function extractScopeDecisionData_New( array $rawDecisionsGroups ) :array {
		$hourStart = Timestamp::StartOf( 'hour', Services::Request()->ts(), 'UTC' );
		$decisionsByIP = [];
		$eligible = 0;
		foreach ( \array_filter( $rawDecisionsGroups, '\is_array' ) as $group ) {
			$decisions = $this->getDecisionValuesFromGroup( $group );
			$this->counts[ 'received' ] += \count( $decisions );
			foreach ( $decisions as $decision ) {
				if ( !\is_array( $decision ) || !\is_string( $decision[ 'value' ] ?? null ) ) {
					continue;
				}
				$ip = \trim( $decision[ 'value' ] );
				if ( \filter_var( $ip, \FILTER_VALIDATE_IP ) === false ) {
					continue;
				}
				try {
					$expiresAt = $this->getDecisionExpiresAt( $decision, $hourStart );
				}
				catch ( \Exception $e ) {
					continue;
				}
				$eligible++;
				// Use the same spelling as the packed database address, before splitting into batches.
				$ip = \inet_ntop( \inet_pton( $ip ) );
				if ( !isset( $decisionsByIP[ $ip ] ) || $expiresAt > $decisionsByIP[ $ip ][ 'expires_at' ] ) {
					$decisionsByIP[ $ip ] = [ 'expires_at' => $expiresAt ];
				}
			}
		}
		$this->counts[ 'rejected' ] = $this->counts[ 'received' ] - $eligible;
		$this->counts[ 'duplicates' ] = $eligible - \count( $decisionsByIP );
		return $decisionsByIP;
	}

	protected function extractScopeDecisionData_Deleted( array $rawDecisionsGroups ) :array {
		$ips = [];
		foreach ( \array_filter( $rawDecisionsGroups, '\is_array' ) as $group ) {
			foreach ( $this->getDecisionValuesFromGroup( $group ) as $value ) {
				if ( !\is_string( $value ) ) {
					continue;
				}
				$ip = Factory::parseRangeString( \trim( $value ) );
				if ( $ip !== null && $ip->getRangeType() === Type::T_PUBLIC && $ip->getSize() === 1 ) {
					$ips[ $ip->getStartAddress()->toString() ] = true;
				}
			}
		}
		return \array_keys( $ips );
	}
}
