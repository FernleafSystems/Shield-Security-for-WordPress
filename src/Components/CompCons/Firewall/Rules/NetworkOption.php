<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

/**
 * An option held where Shield's settings are, network-wide on multisite, so every site in a network runs the same
 * rules. On a single site it isn't autoloaded, because a rule set is too large to load on every request.
 */
final class NetworkOption {

	/**
	 * @return mixed false when there's no such option
	 */
	public static function get( string $key ) {
		return is_multisite() ? get_site_option( $key ) : get_option( $key );
	}

	public static function set( string $key, $value ) :void {
		is_multisite() ? update_site_option( $key, $value ) : update_option( $key, $value, false );
	}

	public static function delete( string $key ) :void {
		is_multisite() ? delete_site_option( $key ) : delete_option( $key );
	}
}
