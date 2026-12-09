<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\DBs\ActivityLogs;

use FernleafSystems\Utilities\Data\Adapter\DynPropertiesClass;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Common\IpAddressSql;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Components\IpAddressConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * @property int      $limit
 * @property int      $offset
 * @property string[] $wheres
 * @property string   $order_by
 * @property string   $order_dir
 */
class LoadLogs extends DynPropertiesClass {

	use PluginControllerConsumer;
	use IpAddressConsumer;

	public function forUserId( int $userId ) :self {
		if ( $userId > 0 ) {
			$wheres = \is_array( $this->wheres ) ? $this->wheres : [];
			$wheres[] = \sprintf( '`req`.`uid`=%d', $userId );
			$this->wheres = $wheres;
		}
		return $this;
	}

	/**
	 * @return LogRecord[]
	 */
	public function run( bool $includeMeta = true ) :array {
		$stdKeys = \array_flip( \array_unique( \array_merge(
			self::con()
				->db_con
				->activity_logs
				->getTableSchema()
				->getColumnNames(),
			self::con()
				->db_con
				->ips
				->getTableSchema()
				->getColumnNames(),
			[
				'rid'
			]
		) ) );

		$results = [];
		foreach ( $this->selectRaw() as $raw ) {
			$results[ $raw[ 'id' ] ] = new LogRecord( \array_intersect_key( $raw, $stdKeys ) );
		}

		if ( $includeMeta && !empty( $results ) ) {
			$this->attachMetaToRecords( $results );
		}

		return $results;
	}

	/**
	 * https://stackoverflow.com/questions/55347251/cannot-select-where-ip-inet-ptonip
	 * We use MySQL built-in IP conversion, not PHPs, as it wasn't working as expected and return 0 results.
	 * Note: reverse is INET6_ATON
	 *
	 * The page of log IDs is chosen first, from the log table alone unless a filter needs the request or IP, and only
	 * those rows are then joined for their request and IP. With every join in one query, MySQL can pick a join order
	 * that walks the IP table for each candidate log, which gets very slow on large logs.
	 * @return array[]
	 */
	private function selectRaw() :array {
		$con = self::con();
		$where = $this->buildWhere();

		$selectFields = [
			'log.id',
			'log.site_id',
			'log.event_slug',
			'log.updated_at',
			'log.created_at',
			'ips.ip',
			'req.req_id as rid',
		];

		return Services::WpDb()->selectCustom( \sprintf(
			'SELECT %s FROM (SELECT log.id FROM `%s` as log%s %s %s %s %s) as `page`
				INNER JOIN `%s` as log ON log.id = `page`.id%s
				%s',
			\implode( ', ', $selectFields ),
			$con->db_con->activity_logs->getTable(),
			$this->buildJoins( ...$this->joinsNeededFor( $where ) ),
			$where,
			$this->buildOrderBy(),
			isset( $this->limit ) ? \sprintf( 'LIMIT %s', $this->limit ) : '',
			isset( $this->offset ) ? \sprintf( 'OFFSET %s', $this->offset ) : '',
			$con->db_con->activity_logs->getTable(),
			$this->buildJoins( true, true ),
			$this->buildOrderBy()
		) );
	}

	private function buildOrderBy() :string {
		// The ID tie-break keeps paging stable when logs share a timestamp.
		$dir = $this->order_dir ?? 'DESC';
		return \sprintf( 'ORDER BY `log`.`updated_at` %s, `log`.`id` %s', $dir, $dir );
	}

	public function countAll() :int {
		$where = $this->buildWhere();
		return (int)Services::WpDb()->getVar( \sprintf( 'SELECT COUNT(*) FROM `%s` as log%s %s',
			self::con()->db_con->activity_logs->getTable(),
			$this->buildJoins( ...$this->joinsNeededFor( $where ) ),
			$where
		) );
	}

	private function buildWhere() :string {
		return empty( $this->wheres ) ? '' : 'WHERE '.\implode( ' AND ', $this->wheres );
	}

	/**
	 * Every log has its request, and every request its IP (NOT NULL foreign keys that cascade on delete), so leaving
	 * out a join no filter uses never changes which logs match.
	 * @return array{0:bool, 1:bool} [join requests, join IPs]
	 */
	private function joinsNeededFor( string $where ) :array {
		$joinIps = !empty( $this->getIP() ) || $this->whereUsesAlias( $where, 'ips' );
		return [ $joinIps || $this->whereUsesAlias( $where, 'req' ), $joinIps ];
	}

	private function buildJoins( bool $joinReq, bool $joinIps ) :string {
		$con = self::con();
		$joins = '';
		if ( $joinReq || $joinIps ) {
			$joins .= \sprintf( ' INNER JOIN `%s` as `req` ON log.req_ref = `req`.id', $con->db_con->req_logs->getTable() );
		}
		if ( $joinIps ) {
			$joins .= \sprintf( ' INNER JOIN `%s` as `ips` ON `ips`.id = `req`.ip_ref%s',
				$con->db_con->ips->getTable(),
				empty( $this->getIP() ) ? '' : \sprintf( ' AND %s', IpAddressSql::equality( 'ips.ip', $this->getIP() ) )
			);
		}
		return $joins;
	}

	private function whereUsesAlias( string $where, string $alias ) :bool {
		return \preg_match( \sprintf( '#(?<![\w`])`?%s`?\.#', $alias ), $where ) === 1;
	}

	private function attachMetaToRecords( array $records ) :void {
		$metaRecords = self::con()
			->db_con
			->activity_logs_meta
			->getQuerySelector()
			->filterByLogRefs( \array_keys( $records ) )
			->queryWithResult();

		if ( !empty( $metaRecords ) ) {
			static::applyMetaToRecords( $records, $metaRecords );
		}
	}

	protected static function applyMetaToRecords( array $records, array $metaRecords ) :void {
		foreach ( $metaRecords as $metaRecord ) {
			if ( isset( $records[ $metaRecord->log_ref ] ) ) {
				$record = $records[ $metaRecord->log_ref ];
				$meta = $record->meta_data ?? [];
				$meta[ $metaRecord->meta_key ] = $metaRecord->meta_value;
				$record->meta_data = $meta;
			}
		}
	}
}
