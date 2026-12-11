<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Firewall events from the activity log, each as its log ID with the meta asked for. Read on the cron and in the admin
 * pages, never on a visitor's request.
 */
class LogRows {

	use PluginControllerConsumer;

	public const BLOCKS = [ 'firewall_block', 'firewall_offense' ];

	/**
	 * The meta each Block and Offense row is read with.
	 */
	public const BLOCK_META = [ 'rule_id', 'action', 'path', 'arg', 'visitor', 'captcha', 'standing' ];

	/**
	 * The newest rows of these events from $from up to $to, at most $limit, and only those whose meta has each of the
	 * values in $where.
	 *
	 * @param string[]              $events
	 * @param string[]              $metaKeys
	 * @param array<string, string> $where meta key => value
	 * @return array[] each `id` and `created_at`, plus the meta keys the row has
	 * @throws \RuntimeException when a query fails, so nothing is reported from part of the rows
	 */
	public function read( array $events, array $metaKeys, int $from, int $to, int $limit, array $where = [] ) :array {
		$wpdb = Services::WpDb()->loadWpdb();
		$dbCon = self::con()->db_con;
		$logs = $dbCon->activity_logs->getTableSchema()->table;
		$meta = $dbCon->activity_logs_meta->getTableSchema()->table;
		$in = \implode( ',', \array_fill( 0, \count( $events ), '%s' ) );
		$whereSql = \str_repeat( " AND `id` IN (SELECT `log_ref` FROM `{$meta}` WHERE `meta_key` = %s AND `meta_value` = %s)", \count( $where ) );
		$whereArgs = [];
		foreach ( $where as $key => $value ) {
			\array_push( $whereArgs, $key, $value );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Shield's own log tables; every value goes through prepare().
		$logRows = $wpdb->get_results( $wpdb->prepare(
			"SELECT `id`, `created_at` FROM `{$logs}` WHERE `event_slug` IN ({$in}) AND `created_at` >= %d AND `created_at` < %d{$whereSql}
			ORDER BY `id` DESC LIMIT %d",
			...\array_merge( $events, [ $from, $to ], $whereArgs, [ $limit ] )
		), ARRAY_A );
		self::failIfQueryFailed( $wpdb );
		$createdAt = \array_map( 'intval', \array_column( $logRows, 'created_at', 'id' ) );
		$rows = [];
		$keyIn = \implode( ',', \array_fill( 0, \count( $metaKeys ), '%s' ) );
		foreach ( \array_chunk( \array_map( 'intval', \array_column( $logRows, 'id' ) ), 1000 ) as $chunk ) {
			$idIn = \implode( ',', \array_fill( 0, \count( $chunk ), '%d' ) );
			$metas = $wpdb->get_results( $wpdb->prepare(
				"SELECT `log_ref`, `meta_key`, `meta_value` FROM `{$meta}` WHERE `log_ref` IN ({$idIn}) AND `meta_key` IN ({$keyIn})",
				...\array_merge( $chunk, $metaKeys )
			), ARRAY_A );
			// Each query clears the last one's error, so each is checked before the next runs.
			self::failIfQueryFailed( $wpdb );
			foreach ( $chunk as $id ) {
				$rows[ $id ] = [ 'id' => $id, 'created_at' => $createdAt[ $id ] ];
			}
			foreach ( $metas as $m ) {
				$rows[ (int)$m[ 'log_ref' ] ][ $m[ 'meta_key' ] ] = $m[ 'meta_value' ];
			}
		}
		// phpcs:enable
		return \array_values( $rows );
	}

	/**
	 * @throws \RuntimeException
	 */
	private static function failIfQueryFailed( \wpdb $wpdb ) :void {
		if ( $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Firewall log rows could not be read.' );
		}
	}

	/**
	 * One row of a firewall event, with its event and creation time, or null when the row isn't one of these events.
	 *
	 * @param string[] $events
	 */
	public function one( int $logId, array $events ) :?array {
		$log = self::con()->db_con->activity_logs->getQuerySelector()->byId( $logId );
		if ( empty( $log ) || !\in_array( $log->event_slug, $events, true ) ) {
			return null;
		}
		$row = [ 'id' => $logId, 'event' => $log->event_slug, 'created_at' => (int)$log->created_at ];
		foreach ( self::con()->db_con->activity_logs_meta->getQuerySelector()->filterByLogRefs( [ $logId ] )->queryWithResult() as $meta ) {
			$row[ $meta->meta_key ] = $meta->meta_value;
		}
		return $row;
	}
}
