<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Queue;

/**
 * WordPress discards the response for non-blocking requests. Read the transport result while
 * Requests still owns the handle (on PHP 7 it may already be closed when dispatch returns).
 */
final class QueueDispatch {

	/**
	 * @param callable():(array|\WP_Error|false) $dispatch
	 * @return array|\WP_Error|false
	 */
	public static function observe( string $action, callable $dispatch ) {
		$handle = null;
		$errno = 0;
		$status = 0;
		$requestBytes = null;
		$capture = static function ( $curl, $args = [], $url = '' ) use ( $action, &$handle ) :void {
			QueueLog::attempt( static function () use ( $curl, $args, $url, $action, &$handle ) {
				if ( \is_array( $args ) && \is_string( $url ) && ( $args[ 'method' ] ?? '' ) === 'POST'
					 && ( $args[ 'blocking' ] ?? true ) === false && \function_exists( 'parse_url' )
					 && \in_array( 'action='.$action, \explode( '&', (string)\parse_url( $url, \PHP_URL_QUERY ) ), true ) ) {
					$handle = $curl;
				}
			} );
		};
		$read = static function () use ( &$handle, &$errno, &$status, &$requestBytes ) :void {
			// cURL uses resources on PHP 7 and objects on PHP 8. Skip closed resources.
			if ( \is_resource( $handle ) || \is_object( $handle ) ) {
				try {
					if ( \function_exists( 'curl_errno' ) ) {
						$errno = (int)\curl_errno( $handle );
					}
					if ( \function_exists( 'curl_getinfo' ) ) {
						$status = (int)\curl_getinfo( $handle, \CURLINFO_HTTP_CODE );
						$size = \curl_getinfo( $handle, \CURLINFO_REQUEST_SIZE );
						$requestBytes = \is_int( $size ) ? $size : null;
					}
				}
				catch ( \Throwable $e ) {
					// Diagnostics must not interrupt dispatch if another hook closed the handle.
				}
				finally {
					// Another HTTP request can fire this hook before dispatch returns.
					$handle = null;
				}
			}
		};

		QueueLog::attempt( static fn() => add_action( 'http_api_curl', $capture, 10, 3 ) );
		QueueLog::attempt( static fn() => add_action( 'requests-curl.after_request', $read, 10, 0 ) );
		try {
			$result = $dispatch();
		}
		finally {
			QueueLog::attempt( static fn() => remove_action( 'requests-curl.after_request', $read ) );
			QueueLog::attempt( static fn() => remove_action( 'http_api_curl', $capture ) );
		}

		QueueLog::attempt( static function () use ( $result, $action, $errno, $status, $requestBytes ) {
			if ( $result instanceof \WP_Error ) {
				QueueLog::dispatchFailed( $action, $result );
			}
			else {
				QueueLog::transportResult( $action, $errno, $status, $requestBytes );
			}
		} );
		return $result;
	}
}
