<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

/**
 * The path an allow or exclusion is matched against: the request path without its query string, relative to where
 * WordPress is installed (on a site in `/blog`, `/blog/wp-login.php` is `/wp-login.php`), with digit-only segments as
 * `{n}`, so one allow covers every post ID. AJAX and admin-post requests carry their `action`, so one allow never
 * covers every AJAX action on the site. REST requests use their route under `/wp-json`, however the site addresses
 * the REST API.
 */
final class PathNormaliser {

	/**
	 * @param string $base the path of the site's WordPress address, such as `/blog`
	 */
	public static function normalise( string $path, string $action = '', string $restRoute = '', string $base = '' ) :string {
		if ( $restRoute !== '' ) {
			$path = '/wp-json/'.\ltrim( $restRoute, '/' );
		}
		$path = '/'.\ltrim( (string)\preg_replace( '#/{2,}#', '/', \explode( '?', $path, 2 )[ 0 ] ), '/' );
		$base = '/'.\trim( $base, '/' );
		if ( $restRoute === '' && $base !== '/' && ( $path === $base || \str_starts_with( $path, $base.'/' ) ) ) {
			$path = '/'.\ltrim( \substr( $path, \strlen( $base ) ), '/' );
		}
		$path = (string)\preg_replace( '#/\d+(?=/|$)#', '/{n}', $path );
		if ( $action !== '' && ( \str_ends_with( $path, '/admin-ajax.php' ) || \str_ends_with( $path, '/admin-post.php' ) ) ) {
			$path .= '?action='.$action;
		}
		return $path;
	}
}
