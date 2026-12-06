<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\ActivityLog;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\SearchPanes\BuildDataForDays;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\SearchPanes\BuildDataForUsers;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\BaseBuildSearchPanesData;
use FernleafSystems\Wordpress\Services\Services;

class BuildSearchPanesData extends BaseBuildSearchPanesData {
	use PluginControllerConsumer;

	public function build(): array {
		return [
			'options' => \array_map( '\array_values', [
				'day'   => $this->buildForDay(),
				'event' => $this->buildForEvents(),
				'user'  => $this->buildForUsers(),
			] )
		];
	}

	private function buildForUsers(): array {
		return ( new BuildDataForUsers() )->build(
			\array_map(
				fn( $result ) => (int)( $result[ 'uid' ] ?? null ),
				$this->runDistinctUsersQuery()
			)
		);
	}

	private function buildForDay(): array {
		$first = self::con()
			->db_con
			->activity_logs
			->getQuerySelector()
			->setOrderBy( 'created_at', 'ASC' )
			->first();
		return ( new BuildDataForDays() )->buildFromOldestToNewest(
			empty( $first ) ? Services::Request()->ts() : $first->created_at
		);
	}

	private function buildForEvents(): array {
		return \array_values( \array_filter( \array_map(
			function ( $result ) {
				$evt = $result[ 'event' ] ?? null;
				if ( !empty( $evt ) ) {
					$label = self::con()->comps->events->getEventName( $evt );
					$evt = empty( $label ) ? null : [
						'label' => $label,
						'value' => $evt,
					];
				}
				return $evt;
			},
			$this->runDistinctEventsQuery()
		) ) );
	}

	protected function runDistinctEventsQuery(): array {
		$dbCon = self::con()->db_con;
		$results = Services::WpDb()->selectCustom(
			\sprintf( 'SELECT DISTINCT `event_slug` as `event` FROM `%s`',
				$dbCon->activity_logs->getTableSchema()->table
			)
		);
		return \is_array( $results ) ? $results : [];
	}

	/**
	 * Users with at least one activity log. Probes each distinct request user for one log, using the
	 * requests (uid, created_at) index, rather than joining every log to its request. The LIMIT 1 scalar
	 * subquery stops MySQL turning the check into a semijoin that reads the whole activity log again.
	 */
	protected function runDistinctUsersQuery(): array {
		$dbCon = self::con()->db_con;
		$results = Services::WpDb()->selectCustom(
			\sprintf( 'SELECT `u`.`uid` as `uid`
						FROM (SELECT DISTINCT `uid` FROM `%s`) as `u`
						WHERE (
							SELECT 1 FROM `%s` as `req`
							INNER JOIN `%s` as `log` ON `log`.`req_ref` = `req`.`id`
							WHERE `req`.`uid` = `u`.`uid`
							LIMIT 1
						) IS NOT NULL',
				$dbCon->req_logs->getTableSchema()->table,
				$dbCon->req_logs->getTableSchema()->table,
				$dbCon->activity_logs->getTableSchema()->table
			)
		);
		return \is_array( $results ) ? $results : [];
	}
}
