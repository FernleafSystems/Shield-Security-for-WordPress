<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\DBs\ActivityLogsMeta\Ops;

use FernleafSystems\Wordpress\Services\Services;

class Insert extends \FernleafSystems\Wordpress\Plugin\Core\Databases\Base\Insert {

	public function insertManyForLog( int $logRef, array $metas ) :bool {
		$metas = \array_filter(
			$metas,
			fn( $metaValue, $metaKey ) => (string)$metaKey !== '',
			\ARRAY_FILTER_USE_BOTH
		);
		if ( empty( $metas ) ) {
			return true;
		}

		$wpdb = Services::WpDb()->loadWpdb();

		$values = [];
		foreach ( $metas as $metaKey => $metaValue ) {
			$values[] = $wpdb->prepare(
				'(%d,%s,%s)',
				$logRef,
				(string)$metaKey,
				$this->normaliseMetaValue( $metaValue )
			);
		}

		if ( $this->insertValueRows( $values ) ) {
			return true;
		}
		if ( \count( $values ) === 1 ) {
			return false;
		}

		// One value the table can't store (e.g. invalid text) fails the whole batch, which would lose every key
		// for this log. Save the keys one at a time so only the bad value is lost.
		$failedError = null;
		foreach ( $values as $value ) {
			if ( !$this->insertValueRows( [ $value ] ) && $failedError === null ) {
				$failedError = (string)$wpdb->last_error;
			}
		}
		if ( $failedError !== null ) {
			// A later successful insert clears the error; keep the failure's reason for the caller's diagnostics.
			$wpdb->last_error = $failedError;
		}
		return $failedError === null;
	}

	/**
	 * @param string[] $values rows of values, each already built with prepare()
	 */
	private function insertValueRows( array $values ) :bool {
		$wpdb = Services::WpDb()->loadWpdb();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Shield's own log meta table (prefix plus a fixed name); each row of values was built with prepare().
		return (bool)$wpdb->query( \sprintf(
			'INSERT INTO `%s` (`log_ref`,`meta_key`,`meta_value`) VALUES %s',
			$this->getDbH()->getTable(),
			\implode( ',', $values )
		) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	private function normaliseMetaValue( $metaValue ) :string {
		if ( \is_scalar( $metaValue ) || $metaValue === null ) {
			return (string)$metaValue;
		}

		$encoded = \wp_json_encode( $metaValue );
		return \is_string( $encoded ) ? $encoded : '';
	}
}
