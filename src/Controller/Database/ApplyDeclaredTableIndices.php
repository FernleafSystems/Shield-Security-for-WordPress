<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Database;

use FernleafSystems\Wordpress\Plugin\Core\Databases\Base\Handler;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Adds the indices the log tables declare in plugin-spec/43_databases.json. Tables are created without them.
 *
 * Indices only make reads faster, so a build that can't run safely is skipped and tried again on the next run.
 */
class ApplyDeclaredTableIndices {

	use PluginControllerConsumer;

	private const DB_KEYS = [
		'activity_logs',
		'activity_logs_meta',
		'req_logs',
	];

	public function all() :void {
		try {
			$wpdb = Services::WpDb()->loadWpdb();
			$suppressed = $wpdb->suppress_errors();
			try {
				if ( !$this->isGaleraCluster() ) {
					foreach ( self::DB_KEYS as $dbKey ) {
						$this->forTable( $dbKey );
					}
				}
			}
			finally {
				$wpdb->suppress_errors( $suppressed );
			}
		}
		catch ( \Throwable $e ) {
		}
	}

	private function forTable( string $dbKey ) :void {
		// The handler is constructed only to read its schema. Executing it runs table checks that can rebuild a table.
		$con = self::con();
		$spec = $con->db_con->getHandlers()[ $dbKey ];
		/** @var Handler $dbh */
		$dbh = new $spec[ 'handler_class' ]( \array_merge( $spec[ 'def' ], [
			'table_prefix' => $con->getPluginPrefix( '_' ),
		] ) );
		$schema = $dbh->getTableSchema();

		$db = Services::WpDb();
		if ( !$db->tableExists( $schema->table ) ) {
			return;
		}
		$existing = \array_map( '\strtolower', \array_column(
			(array)$db->selectCustom( \sprintf( 'SHOW INDEX FROM `%s`', $schema->table ) ),
			'Key_name'
		) );
		$missing = \array_filter( $schema->indices, fn( array $index ) => !\in_array( $index[ 'key_name' ], $existing, true ) );
		if ( empty( $missing ) ) {
			return;
		}

		// An online build lets writes continue, and the server refuses one it can't run online. A short lock wait
		// stops a build queued behind a long transaction (e.g. a backup) from holding up the writes queued behind it.
		$lockWait = (int)$db->getVar( 'SELECT @@SESSION.lock_wait_timeout' );
		if ( $lockWait < 1 || $db->doSql( \sprintf( 'SET SESSION lock_wait_timeout=%d', \min( $lockWait, 5 ) ) ) === false ) {
			return;
		}
		try {
			foreach ( $missing as $index ) {
				$created = $db->doSql( \sprintf( 'CREATE INDEX `%s` ON `%s` (%s) ALGORITHM=INPLACE LOCK=NONE',
					$index[ 'key_name' ],
					$schema->table,
					\implode( ',', \array_map(
						fn( string $col ) => isset( $index[ 'lengths' ][ $col ] ) ? \sprintf( '`%s`(%d)', $col, $index[ 'lengths' ][ $col ] ) : \sprintf( '`%s`', $col ),
						$index[ 'columns' ]
					) )
				) );
				if ( $created === false ) {
					break;
				}
			}
		}
		finally {
			$db->doSql( \sprintf( 'SET SESSION lock_wait_timeout=%d', $lockWait ) );
		}
	}

	/**
	 * Galera clusters run a schema change on every node at once, stalling writes to the table cluster-wide.
	 */
	private function isGaleraCluster() :bool {
		$row = Services::WpDb()->selectRow( "SHOW VARIABLES LIKE 'wsrep_on'" );
		return \is_array( $row ) && \strtoupper( (string)( $row[ 'Value' ] ?? '' ) ) === 'ON';
	}
}
