<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Database;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\{
	LoadIpRules,
	MergeAutoBlockRules,
	Ops as IpRulesDB
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules\IpRulesCache;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;

class CleanIpRules {

	use PluginControllerConsumer;

	public function all() {
		$this->expired();
		$this->duplicates();
	}

	public function duplicates() {
		$this->duplicates_AutoBlock();
		$this->duplicates_Crowdsec();
		$this->manualOverrides_Crowdsec();
	}

	public function expired() {
		$this->expired_AutoBlock();
		$this->expired_Crowdsec();
	}

	public function cleanAutoBlocks() {
		$this->expired_AutoBlock();
		$this->duplicates_AutoBlock();
	}

	private function expired_AutoBlock() {
		// Expired AutoBlock
		/** @var IpRulesDB\Delete $deleter */
		$deleter = self::con()->db_con->ip_rules->getQueryDeleter();
		$deleter
			->filterByType( IpRulesDB\Handler::T_AUTO_BLOCK )
			->addWhereOlderThan(
				Services::Request()->ts() - self::con()->comps->opts_lookup->getIpAutoBlockTTL(),
				'last_access_at'
			)
			->query();
	}

	public function expired_Crowdsec() {
		/** @var IpRulesDB\Delete $deleter */
		$deleter = self::con()->db_con->ip_rules->getQueryDeleter();
		$deleter->filterByType( IpRulesDB\Handler::T_CROWDSEC )
				->addWhereOlderThan( Services::Request()->ts(), 'expires_at' )
				->query();

		/**
		 * @since 18.4 - delete crowdsec IPs that have never been accessed, and that expire within 2 days.
		 */
		$deleter->reset()
				->filterByType( IpRulesDB\Handler::T_CROWDSEC )
				->addWhere( 'last_access_at', 0 )
				->addWhereOlderThan( Services::Request()->ts() + DAY_IN_SECONDS*2, 'expires_at' )
				->query();

		IpRulesCache::Delete( IpRulesCache::COLLECTION_RANGES, IpRulesCache::GROUP_COLLECTIONS );
	}

	public function duplicates_AutoBlock() {
		\array_map(
			function ( $ip ) {
				try {
					( new MergeAutoBlockRules() )->byIP( $ip );
				}
				catch ( \Exception $e ) {
					ErrorLog::write( 'clean duplicate IPs for: '.$ip );
				}
			},
			\array_keys( \array_filter( $this->getIpCountsForType( IpRulesDB\Handler::T_AUTO_BLOCK ), function ( $IDs ) {
				return \count( $IDs ) > 1;
			} ) )
		);
	}

	/**
	 * Find all records that reference duplicate IP addresses and delete surplus.
	 */
	public function duplicates_Crowdsec() {
		// Single IPs have unique references, but different IPs can resolve to the same subnet.
		// Only skip the full comparison on zero rows. A failed query returns false.
		$candidates = Services::WpDb()->doSql( sprintf(
			"SELECT 1 FROM `%s`
			 WHERE `type`='%s'
			 GROUP BY `ip_ref`
			 HAVING COUNT(*) > 1 OR MAX(`is_range`) > 0
			 LIMIT 1",
			self::con()->db_con->ip_rules->getTable(),
			IpRulesDB\Handler::T_CROWDSEC
		) );
		if ( $candidates === 0 ) {
			return;
		}

		$allCounts = \array_filter( $this->getIpCountsForType( IpRulesDB\Handler::T_CROWDSEC ), function ( $IDs ) {
			return \count( $IDs ) > 1;
		} );

		$deleteIDs = [];
		foreach ( $allCounts as $ipIDs ) {
			\array_pop( $ipIDs );
			$deleteIDs = \array_merge( $deleteIDs, $ipIDs );
		}

		if ( !empty( $deleteIDs ) ) {
			/** @var IpRulesDB\Delete $deleter */
			$deleter = self::con()->db_con->ip_rules->getQueryDeleter();
			$deleter
				->filterByType( IpRulesDB\Handler::T_CROWDSEC )
				->addWhereIn( 'id', $deleteIDs )
				->query();
		}
	}

	public function manualOverrides_Crowdsec() {
		$table = self::con()->db_con->ip_rules->getTable();

		$rows = Services::WpDb()->selectCustom( sprintf(
			"SELECT `cs`.`id`
			 FROM `%s` AS `cs`
			 INNER JOIN `%s` AS `manual`
				ON `manual`.`ip_ref`=`cs`.`ip_ref`
				AND `manual`.`cidr`=`cs`.`cidr`
				AND `manual`.`is_range`=`cs`.`is_range`
				AND `manual`.`type` IN ('%s', '%s')
			 WHERE `cs`.`type`='%s'",
			$table,
			$table,
			IpRulesDB\Handler::T_MANUAL_BLOCK,
			IpRulesDB\Handler::T_MANUAL_BYPASS,
			IpRulesDB\Handler::T_CROWDSEC
		) );

		$idsToDelete = \array_values( \array_unique( \array_filter( \array_map(
			fn( array $row ) => (int)( $row[ 'id' ] ?? 0 ),
			$rows
		) ) ) );

		if ( !empty( $idsToDelete ) ) {
			self::con()
				->db_con
				->ip_rules
				->getQueryDeleter()
				->filterByType( IpRulesDB\Handler::T_CROWDSEC )
				->addWhereIn( 'id', $idsToDelete )
				->query();

			IpRulesCache::ResetAll();
		}
	}

	private function getIpCountsForType( string $type ) :array {
		$ipCounts = [];

		$page = 0;
		$pageSize = 250;
		do {
			$loader = new LoadIpRules();
			$loader->wheres = [
				sprintf( "`ir`.`type`='%s'", $type )
			];
			$loader->limit = $pageSize;
			$loader->offset = $page*$pageSize;

			$hasRecords = false;
			foreach ( $loader->select() as $record ) {
				$hasRecords = true;
				$ip = $record->ipAsSubnetRange();
				if ( !isset( $ipCounts[ $ip ] ) ) {
					$ipCounts[ $ip ] = [];
				}
				$ipCounts[ $ip ][] = $record->id;
			}

			$page++;
		} while ( $hasRecords );

		return $ipCounts;
	}
}
