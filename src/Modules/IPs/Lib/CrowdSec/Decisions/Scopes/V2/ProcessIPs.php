<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Decisions\Scopes\V2;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Database\CleanIpRules;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Common\IpAddressSql;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\{
	LoadIpRules,
	Ops as IpRulesDB
};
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

	/**
	 * NOTE: little or no handling for IP ranges
	 *
	 * 1. First removes all potential duplicates from the decision stream.
	 * 2. Creates any missing records in the IP table to support all the new CS IP Rules
	 * 3. Selects all the IP table records required to support all the new CS IP Rules
	 * 4. Create new IP Rules records.
	 */
	protected function processNew() :int {
		$DB = Services::WpDb();
		$now = Services::Request()->ts();

		$this->removeDuplicatesFromNewStream();

		$total = 0;

		$ipTableName = self::con()->db_con->ips->getTableSchema()->table;
		$pageSize = 100;
		do {
			$slice = \array_splice( $this->newDecisions, 0, $pageSize );
			$hasRecords = !empty( $slice );
			if ( $hasRecords ) {

				// 2. Insert all new IP addresses into the IP table that don't already exist.
				$DB->doSql( sprintf( 'INSERT IGNORE INTO `%s` (`ip`, `created_at`) VALUES %s;',
					$ipTableName,
					\implode( ',', \array_map(
						fn( $ip ) => sprintf( '(%s, %s)', IpAddressSql::literalFromIp( $ip ), $now ),
						\array_keys( $slice )
					) )
				) );

				// 3. Select the IP records required to insert the new CS records.
				$ipRecords = $DB->selectCustom(
					sprintf( "SELECT `id`, INET6_NTOA(`ip`) as `ip` FROM `%s` WHERE `ip` IN (%s);",
						$ipTableName,
						\implode( ',', IpAddressSql::literalsFromIps( \array_keys( $slice ) ) )
					)
				);

				$insertValues = [];
				foreach ( $ipRecords as $ipRecord ) {
					$recordIP = $ipRecord[ 'ip' ];

					/**
					 * PIA!
					 * IPv6 IPs can't be compared with simple string comparison, and we've no way to know what format
					 * the IPs will be in from CrowdSec vs from the MySQL DB.  E.g.
					 * 2400:8100:ffff::117:120:13:52  ===  2400:8100:ffff:0:117:120:13:52
					 *
					 * So we have to search for it using the "long"/verbose IP address format.
					 */
					if ( !isset( $slice[ $recordIP ] ) ) {
						$found = false;
						foreach ( \array_keys( $slice ) as $sliceIP ) {
							if ( Factory::parseAddressString( $sliceIP )->toString( true )
								 === Factory::parseAddressString( $recordIP )->toString( true ) ) {
								$slice[ $recordIP ] = $slice[ $sliceIP ];
								unset( $slice[ $sliceIP ] );
								$found = true;
								break;
							}
						}
						if ( !$found ) {
							//weird! We couldn't find an IP address that we had earlier inserted?
							continue;
						}
					}

					$insertValues[] = sprintf( "( %s, %s, '%s', %s, %s, %s, %s )",
						$ipRecord[ 'id' ], 32, IpRulesDB\Handler::T_CROWDSEC, $now, $slice[ $recordIP ][ 'expires_at' ], $now, $now );
					unset( $slice[ $recordIP ] );
				}

				// 4. Insert the new IP Rules records.
				$DB->doSql( sprintf( 'INSERT INTO `%s` (`ip_ref`, `cidr`, `type`, `blocked_at`, `expires_at`, `updated_at`, `created_at`) VALUES %s;',
					self::con()->db_con->ip_rules->getTable(),
					\implode( ', ', $insertValues )
				) );

				$total += \count( $insertValues );
			}
		} while ( $hasRecords );

		return $total;
	}

	/**
	 * Loop through all existing CS rules and if a new rule/decision already exists, remove it from the new stream.
	 */
	protected function removeDuplicatesFromNewStream() {
		$duplicates = [];

		$page = 0;
		$pageSize = 250;
		do {
			$slice = \array_slice( $this->newDecisions, $page*$pageSize, $pageSize );
			if ( !empty( $slice ) ) {

				$singles = \array_keys( $slice );
				$loader = new LoadIpRules();
				$loader->wheres = [
					sprintf( "`ips`.`ip` IN (%s)",
						\implode( ',', IpAddressSql::literalsFromIps( $singles ) )
					),
					sprintf( "`ir`.`type` IN ('%s')", \implode( "','", [
						IpRulesDB\Handler::T_CROWDSEC,
						IpRulesDB\Handler::T_MANUAL_BLOCK,
						IpRulesDB\Handler::T_MANUAL_BYPASS,
					] ) )
				];

				foreach ( $loader->select() as $preExistingRule ) {
					if ( \in_array( $preExistingRule->ip, $singles ) ) {
						$duplicates[] = $preExistingRule->ip;
					}
					elseif ( \str_contains( $preExistingRule->ip, ':' ) ) {
						$preExistingIPv6 = Factory::parseAddressString( $preExistingRule->ip )->toString( true );
						// handle variance of IPv6 notation.
						foreach ( $singles as $sliceIP ) {
							if ( \str_contains( $sliceIP, ':' ) &&
								 Factory::parseAddressString( $sliceIP )->toString( true ) === $preExistingIPv6 ) {
								$duplicates[] = $sliceIP;
								break;
							}
						}
					}
				}

			}

			$page++;
		} while ( !empty( $slice ) );

		$this->newDecisions = \array_diff_key( $this->newDecisions, \array_flip( $duplicates ) );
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
		foreach ( \array_filter( $rawDecisionsGroups, '\is_array' ) as $decisionsGroup ) {
			try {
				$decisions = $this->getDecisionValuesFromGroup( $decisionsGroup );
			}
			catch ( \Exception $e ) {
				continue;
			}

			foreach ( $decisions as $decision ) {
				try {
					$expiresAt = $this->getDecisionExpiresAt( $decision );
				}
				catch ( \Exception $e ) {
					continue;
				}
				$decisionsByIP[ $decision[ 'value' ] ] = [ 'expires_at' => $expiresAt ];
			}
		}
		return $decisionsByIP;
	}

	protected function extractScopeDecisionData_Deleted( array $rawDecisionsGroups ) :array {
		$ips = [];
		foreach ( $rawDecisionsGroups as $group ) {
			if ( ( $group[ 'scope' ] ?? null ) !== static::SCOPE || !\is_array( $group[ 'decisions' ] ?? null ) ) {
				continue;
			}

			foreach ( $group[ 'decisions' ] as $value ) {
				if ( !\is_string( $value ) ) {
					continue;
				}
				$ip = Factory::parseRangeString( $this->normaliseDecisionValue( $value ) );
				if ( $ip !== null && $ip->getRangeType() === Type::T_PUBLIC && $ip->getSize() === 1 ) {
					$ips[ $ip->getStartAddress()->toString() ] = true;
				}
			}
		}
		return \array_keys( $ips );
	}

	/**
	 * @return string
	 */
	protected function normaliseDecisionValue( $value ) {
		return \trim( (string)$value );
	}
}
