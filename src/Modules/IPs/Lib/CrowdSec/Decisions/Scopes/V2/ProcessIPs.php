<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Decisions\Scopes\V2;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Database\CleanIpRules;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Common\IpAddressSql;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\Ops as IpRulesDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\CrowdSecConstants;
use FernleafSystems\Wordpress\Services\Services;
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
		$this->removeDuplicatesFromNewStream();

		$total = 0;
		foreach ( \array_chunk( $this->newDecisions, 100, true ) as $slice ) {
			$literals = IpAddressSql::literalsFromIps( \array_keys( $slice ) );
			$DB->doSql( sprintf( 'INSERT IGNORE INTO `%s` (`ip`, `created_at`) VALUES %s;',
				$ipTableName,
				\implode( ',', \array_map( fn( $literal ) => sprintf( '(%s, %s)', $literal, $now ), $literals ) )
			) );

			$ipRecords = $DB->selectCustom( sprintf(
				"SELECT `id`, `ip` FROM `%s` WHERE `ip` IN (%s);",
				$ipTableName,
				\implode( ',', $literals )
			) );

			$insertValues = [];
			foreach ( $ipRecords as $ipRecord ) {
				$ip = \inet_ntop( $ipRecord[ 'ip' ] );
				if ( isset( $slice[ $ip ] ) ) {
					$insertValues[] = sprintf( "( %s, %s, '%s', %s, %s, %s, %s )",
						$ipRecord[ 'id' ], 32, IpRulesDB\Handler::T_CROWDSEC, $now, $slice[ $ip ][ 'expires_at' ], $now, $now );
				}
			}

			if ( !empty( $insertValues ) ) {
				$DB->doSql( sprintf( 'INSERT INTO `%s` (`ip_ref`, `cidr`, `type`, `blocked_at`, `expires_at`, `updated_at`, `created_at`) VALUES %s;',
					self::con()->db_con->ip_rules->getTable(),
					\implode( ', ', $insertValues )
				) );
				$total += \count( $insertValues );
			}
		}

		return $total;
	}

	protected function removeDuplicatesFromNewStream() {
		$db = self::con()->db_con;
		// Keep the IN list small even when the feed contains long IPv6 addresses.
		foreach ( \array_chunk( \array_keys( $this->newDecisions ), 300 ) as $ips ) {
			$existing = Services::WpDb()->loadWpdb()->get_col( sprintf(
				"SELECT `ips`.`ip` FROM `%s` AS `ips`
				 INNER JOIN `%s` AS `ir` ON `ir`.`ip_ref`=`ips`.`id`
				 WHERE `ips`.`ip` IN (%s) AND `ir`.`type` IN ('%s', '%s', '%s')",
				$db->ips->getTable(),
				$db->ip_rules->getTable(),
				\implode( ',', IpAddressSql::literalsFromIps( $ips ) ),
				IpRulesDB\Handler::T_CROWDSEC,
				IpRulesDB\Handler::T_MANUAL_BLOCK,
				IpRulesDB\Handler::T_MANUAL_BYPASS
			) );
			foreach ( $existing as $ip ) {
				unset( $this->newDecisions[ \inet_ntop( $ip ) ] );
			}
		}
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
			if ( !empty( $ids ) ) {
				$total += (int)$db->ip_rules
					->getQueryDeleter()
					->setNoOrderBy()
					->filterByType( IpRulesDB\Handler::T_CROWDSEC )
					->addWhereEquals( 'is_range', 0 )
					->addWhereIn( 'ip_ref', $ids )
					->queryWithResult();
			}
		}
		return $total;
	}

	protected function extractScopeDecisionData_New( array $rawDecisionsGroups ) :array {
		$decisionsByIP = [];
		foreach ( \array_filter( $rawDecisionsGroups, '\is_array' ) as $group ) {
			foreach ( $this->getDecisionValuesFromGroup( $group ) as $decision ) {
				if ( !\is_array( $decision ) || !\is_string( $decision[ 'value' ] ?? null ) ) {
					continue;
				}
				$ip = \trim( $decision[ 'value' ] );
				if ( \filter_var( $ip, \FILTER_VALIDATE_IP ) === false ) {
					continue;
				}
				try {
					$expiresAt = $this->getDecisionExpiresAt( $decision );
				}
				catch ( \Exception $e ) {
					continue;
				}
				// Use the same spelling as the packed database address, before splitting into batches.
				$decisionsByIP[ \inet_ntop( \inet_pton( $ip ) ) ] = [ 'expires_at' => $expiresAt ];
			}
		}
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
