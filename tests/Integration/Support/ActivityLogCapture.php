<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Support;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\AuditLogger;

/** Flush the real logger once, without running unrelated plugin shutdown hooks. */
class ActivityLogCapture extends AuditLogger {

	public function flushAndRead() :array {
		global $wpdb;
		$db = self::con()->db_con;
		$lastID = (int)$wpdb->get_var( 'SELECT MAX(id) FROM '.$db->activity_logs->getTable() );
		$levels = static fn() => [ 'warning', 'notice', 'info' ];
		\add_filter( 'shield/activity_logs/db_write_levels', $levels );
		try {
			$this->onShutdown();
		}
		finally {
			\remove_filter( 'shield/activity_logs/db_write_levels', $levels );
		}

		$rows = $wpdb->get_results( \sprintf(
			'SELECT l.event_slug, m.meta_key, m.meta_value FROM %s l LEFT JOIN %s m ON m.log_ref = l.id WHERE l.id > %d',
			$db->activity_logs->getTable(),
			$db->activity_logs_meta->getTable(),
			$lastID
		), \ARRAY_A );
		if ( $wpdb->last_error !== '' ) {
			throw new \RuntimeException( $wpdb->last_error );
		}
		$logs = [];
		foreach ( $rows as $row ) {
			$logs[ $row[ 'event_slug' ] ][ $row[ 'meta_key' ] ] = $row[ 'meta_value' ];
		}
		return $logs;
	}
}
