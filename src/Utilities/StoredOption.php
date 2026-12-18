<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Utilities;

use FernleafSystems\Wordpress\Services\Services;

/**
 * An option as the database holds it, past WordPress's option caches, which can be stale or wrongly hold an option as
 * missing. On a multisite network it's the network's option.
 */
class StoredOption {

	/**
	 * @return string|null the stored value, still serialized ('' when the row holds none), or null when there's no
	 *                     such option
	 * @throws \RuntimeException when the database can't be read
	 */
	public function read( string $key ) :?string {
		global $wpdb;

		try {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- WordPress's own options or sitemeta table put in with sprintf(), whose %% leaves the placeholders for prepare(); every value goes through prepare().
			$query = \is_multisite()
				? $wpdb->prepare(
					\sprintf( "SELECT `meta_value` AS `option_value` FROM `%s` WHERE `site_id`=%%d AND `meta_key`=%%s LIMIT 1;", $wpdb->sitemeta ),
					\get_current_network_id(),
					$key
				)
				: $wpdb->prepare(
					\sprintf( "SELECT `option_value` FROM `%s` WHERE `option_name`=%%s LIMIT 1;", $wpdb->options ),
					$key
				);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$rows = Services::WpDb()->selectCustom( $query );
		}
		catch ( \Throwable $e ) {
			throw new \RuntimeException( 'Stored option query failed.', 0, $e );
		}

		if ( !\is_array( $rows ) || $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Stored option query failed.' );
		}
		return $rows === [] ? null : (string)( $rows[ 0 ][ 'option_value' ] ?? '' );
	}
}
