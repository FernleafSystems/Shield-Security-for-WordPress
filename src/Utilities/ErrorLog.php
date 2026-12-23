<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Utilities;

/**
 * Shield's one route to the PHP error log. The only direct call left is plugin_init.php's last-resort report
 * that the plugin failed to load, because a failed upgrade can leave this class missing.
 */
class ErrorLog {

	/**
	 * Records a failure that a site owner or support needs to be able to find.
	 */
	public static function write( string $message ) :void {
		try {
			if ( \function_exists( 'error_log' ) ) {
				@\error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Shield's single route to the PHP error log.
			}
		}
		catch ( \Throwable $e ) {
			// A host's error handler can throw even for a suppressed warning. Never retry a failed log write.
		}
	}

	/**
	 * A readable rendering of any value for a log or exception message, including values JSON can't encode.
	 * @param mixed $value
	 */
	public static function describe( $value ) :string {
		return \var_export( $value, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Renders a value as text for a log or exception message; nothing is printed.
	}

	/**
	 * The named entries of a failure's context as one line, "key=value; key=value", in the order given. Each value
	 * is kept to one short line, and a path loses its query string.
	 * @param array<string,mixed> $context
	 * @param list<string>        $keys
	 */
	public static function context( array $context, array $keys ) :string {
		return \implode( '; ', \array_map(
			static fn( string $key ) :string => \sprintf( '%s=%s', $key, self::contextValue( $context[ $key ] ?? '' ) ),
			$keys
		) );
	}

	/**
	 * @param mixed $value
	 */
	private static function contextValue( $value ) :string {
		$value = (string)\preg_replace( '/[\r\n\t;]+/', ' ', \trim( \is_scalar( $value ) ? (string)$value : '' ) );
		$queryPos = \strpos( $value, '?' );
		if ( $queryPos !== false && \str_starts_with( $value, '/' ) ) {
			$value = \substr( $value, 0, $queryPos );
		}
		return \substr( $value, 0, 300 );
	}
}
