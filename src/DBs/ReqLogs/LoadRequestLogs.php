<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\DBs\ReqLogs;

use FernleafSystems\Wordpress\Plugin\Core\Databases\Common\TableSchema;
use FernleafSystems\Wordpress\Services\Services;

class LoadRequestLogs extends \FernleafSystems\Wordpress\Plugin\Shield\DBs\Common\BaseLoadRecordsForIPJoins {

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
	public function select() :array {
		$results = [];
		foreach ( $this->selectRaw() as $raw ) {
			$results[ $raw[ 'id' ] ] = new LogRecord( $raw );
		}
		return $results;
	}

	/**
	 * Every request has its IP (a NOT NULL foreign key that cascades on delete), so the IP table is joined only
	 * when a filter uses it.
	 */
	public function countAll() :int {
		$where = $this->buildWhereClause();
		return (int)Services::WpDb()->getVar( \sprintf( 'SELECT COUNT(*) FROM `%s` as `req`%s %s',
			$this->getTableSchemaForJoinedTable()->table,
			$this->whereUsesIps( $where ) ? $this->buildIpsJoin() : '',
			$where
		) );
	}

	/**
	 * The page of request IDs is chosen first, from the requests table alone unless a filter needs the IP, and only
	 * those rows are then read in full and joined to their IP. Choosing the page from the joined tables made MySQL
	 * read and sort every full row before it could skip to an offset, which took seconds on large logs.
	 * @return array[]
	 */
	protected function selectRaw() :array {
		$where = $this->buildWhereClause();
		$orderBy = $this->buildOrderBy();
		$selectFields = \array_merge(
			$this->getSelectFieldsForIPTable(),
			\array_map( fn( string $field ) => '`req`.'.$field, $this->getSelectFieldsForJoinedTable() ),
			\array_map( fn( string $field ) => '`ipm`.'.$field, $this->getSelectFieldsForIPMetaTable() )
		);
		$table = $this->getTableSchemaForJoinedTable()->table;

		return Services::WpDb()->selectCustom( \sprintf(
			'SELECT %s FROM (SELECT `req`.`id` FROM `%s` as `req`%s %s %s %s %s) as `page`
				INNER JOIN `%s` as `req` ON `req`.`id` = `page`.`id`%s
				%s
				%s',
			\implode( ', ', $selectFields ),
			$table,
			$this->whereUsesIps( $where ) ? $this->buildIpsJoin() : '',
			$where,
			$orderBy,
			isset( $this->limit ) ? \sprintf( 'LIMIT %d', $this->limit ) : '',
			isset( $this->offset ) ? \sprintf( 'OFFSET %d', $this->offset ) : '',
			$table,
			$this->buildIpsJoin(),
			$this->buildIpMetaSQL(),
			$orderBy
		) );
	}

	/**
	 * The ID tie-break keeps paging stable when requests share a timestamp.
	 */
	protected function buildOrderBy() :string {
		$orderBy = parent::buildOrderBy();
		if ( empty( $orderBy ) || \str_starts_with( $orderBy, 'ORDER BY `req`.`id` ' ) ) {
			return $orderBy;
		}
		return \sprintf( '%s, `req`.`id` %s', $orderBy, \str_ends_with( $orderBy, ' ASC' ) ? 'ASC' : 'DESC' );
	}

	private function buildWhereClause() :string {
		$wheres = $this->buildWheres();
		return empty( $wheres ) ? '' : 'WHERE '.\implode( ' AND ', $wheres );
	}

	private function buildIpsJoin() :string {
		return \sprintf( ' INNER JOIN `%s` as `ips` ON `ips`.`id` = `req`.`ip_ref`',
			self::con()->db_con->ips->getTableSchema()->table
		);
	}

	private function whereUsesIps( string $where ) :bool {
		return \preg_match( '#(?<![\w`])`?ips`?\.#', $where ) === 1;
	}

	protected function getJoinedTableAbbreviation() :string {
		return 'req';
	}

	protected function getDefaultSelectFieldsForJoinedTable() :array {
		return [
			'id',
			'req_id as rid',
			'uid',
			'type',
			'path',
			'code',
			'verb',
			'meta',
			'offense',
			'created_at',
		];
	}

	protected function getFallbackOrderByColumn() :string {
		return 'created_at';
	}

	protected function getTableSchemaForJoinedTable() :TableSchema {
		return self::con()->db_con->req_logs->getTableSchema();
	}
}
