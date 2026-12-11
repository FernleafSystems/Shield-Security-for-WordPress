<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\Traffic;

use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\BaseBuildSearchPanesData;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ReqLogs\{
	Ops as ReqLogsDB
};
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\SearchPanes\BuildDataForDays;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\SearchPanes\BuildDataForUsers;
use FernleafSystems\Wordpress\Services\Services;

class BuildSearchPanesData extends BaseBuildSearchPanesData {

	private ?array $distinctQueryResult = null;

	public function build() :array {
		return [
			'options' => \array_map( '\array_values', [
				'day'     => $this->buildForDay(),
				'type'    => $this->buildForType(),
				'offense' => $this->buildForOffense(),
				'code'    => $this->buildForCodes(),
				'user'    => $this->buildForUsers(),
			] )
		];
	}

	private function buildForDay() :array {
		$first = self::con()
			->db_con
			->req_logs
			->getQuerySelector()
			->setOrderBy( 'created_at', 'ASC' )
			->first();
		return ( new BuildDataForDays() )->buildFromOldestToNewest(
			empty( $first ) ? Services::Request()->ts() : $first->created_at
		);
	}

	private function buildForUsers() :array {
		return ( new BuildDataForUsers() )->build( $this->getDistinctQueryResult()[ 'uid' ] );
	}

	/**
	 * Type and code have few values between them, so one scan of the requests table collects both. Users are
	 * read on their own from the (uid, created_at) index, so the user count never multiplies the rows returned.
	 * @return array{type:list<string>, code:list<string>, uid:list<string>}
	 */
	protected function getDistinctQueryResult() :array {
		if ( $this->distinctQueryResult === null ) {
			$table = self::con()->db_con->req_logs->getTableSchema()->table;
			$typesAndCodes = $this->distinctRows( \sprintf( 'SELECT DISTINCT `type`, `code` FROM `%s`', $table ) );
			$this->distinctQueryResult = [
				'type' => $this->columnValues( $typesAndCodes, 'type' ),
				'code' => $this->columnValues( $typesAndCodes, 'code' ),
				'uid'  => $this->columnValues( $this->distinctRows( \sprintf( 'SELECT DISTINCT `uid` FROM `%s`', $table ) ), 'uid' ),
			];
		}
		return $this->distinctQueryResult;
	}

	private function distinctRows( string $query ) :array {
		$rows = Services::WpDb()->selectCustom( $query );
		return \is_array( $rows ) ? $rows : [];
	}

	/**
	 * @return list<string>
	 */
	private function columnValues( array $rows, string $column ) :array {
		return \array_values( \array_unique( \array_map( '\strval', \array_column( $rows, $column ) ) ) );
	}

	private function buildForCodes() :array {
		return \array_values( \array_filter( \array_map(
			fn( $code ) => empty( $code ) ? null : [ 'label' => $code, 'value' => $code, ],
			$this->getDistinctQueryResult()[ 'code' ]
		) ) );
	}

	private function buildForOffense() :array {
		return [
			[
				'label' => __( 'Offense', 'wp-simple-firewall' ),
				'value' => 1,
			],
			[
				'label' => __( 'Not Offense', 'wp-simple-firewall' ),
				'value' => 0,
			]
		];
	}

	private function buildForType() :array {
		return \array_values( \array_filter( \array_map(
			fn( $t ) => empty( $t ) ? null : [ 'label' => ReqLogsDB\Handler::GetTypeName( $t ), 'value' => $t, ],
			$this->getDistinctQueryResult()[ 'type' ]
		) ) );
	}
}