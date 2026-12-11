<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Reports;

/**
 * What a report may say about where a hit was. Paths can hold usernames, tokens, order keys and page slugs, so only
 * WordPress's own entry points are kept: everything else is `{page}`. A WordPress REST route keeps its resource and
 * any `{n}`, and a REST route outside WordPress's own namespaces keeps only its first segment. Names (AJAX actions,
 * parameter names) keep each part that is a plain identifier; a number becomes `{n}`, and any other part `{x}`.
 */
final class Reduce {

	public const PAGE = '{page}';

	private const ENTRY_POINTS = '#^/(?:wp-login|xmlrpc|wp-comments-post|wp-cron)\.php$#';

	private const ADMIN_SCRIPT = '#^/wp-admin/(?:(?:network|user)/)?[a-z0-9_-]+\.php$#';

	private const CORE_REST = [ 'wp/v2', 'oembed/1.0' ];

	/**
	 * The longest name and path a report sends; the API refuses longer.
	 */
	public const MAX_NAME = 100;

	public const MAX_PATH = 200;

	public static function path( string $path ) :string {
		if ( \str_starts_with( $path, '/wp-json/' ) ) {
			return self::rest( \explode( '/', \trim( \substr( $path, \strlen( '/wp-json/' ) ), '/' ) ) );
		}
		[ $script, $query ] = \array_pad( \explode( '?', $path, 2 ), 2, '' );
		if ( \preg_match( self::ENTRY_POINTS, $script ) === 1 ) {
			return $script;
		}
		if ( \preg_match( self::ADMIN_SCRIPT, $script ) === 1 ) {
			return \str_starts_with( $query, 'action=' ) ? $script.'?action='.self::name( \substr( $query, 7 ) ) : $script;
		}
		return self::PAGE;
	}

	/**
	 * A name made of `.`-separated parts, such as `json.post.title`. A part that's a number is `{n}`, as it can be an
	 * ID or part of an IP address used as a key.
	 */
	public static function name( string $name ) :string {
		$reduced = \implode( '.', \array_map(
			fn( string $part ) => $part === '{n}' || \ctype_digit( $part ) ? '{n}' : ( self::isPlain( $part ) ? $part : '{x}' ),
			\explode( '.', $name )
		) );
		// Checked after reducing, as a short part can become the longer `{x}`.
		return \strlen( $reduced ) > self::MAX_NAME ? '{x}' : $reduced;
	}

	/**
	 * @param string[] $segments
	 */
	private static function rest( array $segments ) :string {
		if ( \in_array( \implode( '/', \array_slice( $segments, 0, 2 ) ), self::CORE_REST, true ) && isset( $segments[ 2 ] ) ) {
			$base = '/wp-json/'.\implode( '/', [ $segments[ 0 ], $segments[ 1 ], self::name( $segments[ 2 ] ) ] );
			$route = \array_map( fn( string $seg ) => $seg === '{n}' ? $seg : '{x}', \array_slice( $segments, 3 ) );
			$path = \implode( '/', \array_merge( [ $base ], $route ) );
			return \strlen( $path ) > self::MAX_PATH ? $base.'/{route}' : $path;
		}
		return '/wp-json/'.self::name( $segments[ 0 ] ).'/{route}';
	}

	/**
	 * A plain identifier, without 16 or more hex digits in a row once its separators are taken out, as a UUID or token
	 * has.
	 */
	private static function isPlain( string $part ) :bool {
		return \preg_match( '#^[A-Za-z0-9_-]{1,40}$#', $part ) === 1
			   && \preg_match( '#[0-9a-f]{16,}#i', \str_replace( [ '-', '_' ], '', $part ) ) !== 1;
	}
}
