<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Queue;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\Scans\Ops\Record;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;

final class QueueLog {

	/** Only wrap diagnostic work. Queue operations must keep their original error handling. */
	public static function attempt( callable $diagnostic ) :void {
		try {
			$diagnostic();
		}
		catch ( \Throwable $e ) {
			// Even preparing a log message can fail. Don't log recursively.
		}
	}

	/** @param array<string,int|string> $details */
	public static function failed( int $scanID, ?Record $scan, int $now, string $message, array $details, bool $updated ) :void {
		$context = [ 'scan_id' => $scanID ];
		if ( $scan !== null ) {
			$context += [
				'scan'    => $scan->scan,
				'scope'   => $scan->scope_type,
				'trigger' => $scan->run_trigger,
				'stage'   => $scan->status,
			];
			if ( !empty( $scan->scope_key ) ) {
				$context[ 'scope_key' ] = $scan->scope_key;
			}
			if ( $scan->created_at > 0 && $scan->created_at <= $now ) {
				$context[ 'scan_age_s' ] = $now - $scan->created_at;
			}
		}
		if ( $message === ReconcileQueue::MESSAGE_TIMED_OUT ) {
			$context[ 'stale_after_s' ] = QueueWatchdog::STALE_AFTER;
			// Explicit recovery overwrites the timestamp on claim. Only report a surviving stale timestamp.
			if ( $scan !== null && $scan->last_process_at > 0 && $now - $scan->last_process_at > QueueWatchdog::STALE_AFTER ) {
				$context[ 'since_last_activity_or_recovery_s' ] = $now - $scan->last_process_at;
			}
		}
		$context += $details + [ 'reason' => $message ];
		$prefix = $updated ? 'Shield scan marked failed: ' : 'Shield scan failure update unconfirmed: ';
		ErrorLog::write( $prefix.ErrorLog::context( $context, \array_keys( $context ) ) );
	}

	/** @return array{exception?:string,origin?:string} */
	public static function exceptionDetails( \Throwable $e ) :array {
		$details = [];
		self::attempt( static function () use ( &$details, $e ) {
			$details[ 'exception' ] = \get_class( $e );
			if ( \function_exists( 'basename' ) ) {
				$details[ 'origin' ] = \basename( $e->getFile() ).':'.$e->getLine();
			}
		} );
		return $details;
	}

	public static function dispatchFailed( string $action, \WP_Error $error ) :void {
		// Dispatch is queue-wide. Never log the request URL, nonce, headers or WP_Error data.
		$context = [
			'action'  => $action,
			'code'    => $error->get_error_code(),
			'message' => \preg_replace( '#https?://\S+#i', '[URL]', $error->get_error_message() ),
		];
		ErrorLog::write( 'Shield scan background request failed: '.ErrorLog::context( $context, \array_keys( $context ) ) );
	}

	public static function transportResult( string $action, int $errno, int $status, ?int $requestBytes = null ) :void {
		// Once sent, the worker may still be running when the dispatcher times out.
		$curlFailed = $errno > 0 && ( $errno !== 28 || $requestBytes === 0 );
		// Requests does not follow redirects for non-blocking dispatches.
		if ( !$curlFailed && $status < 300 ) {
			return;
		}
		$context = [ 'action' => $action ];
		if ( $status >= 300 ) {
			$context[ 'http_status' ] = $status;
		}
		if ( $curlFailed ) {
			$context[ 'curl_errno' ] = $errno;
			if ( $requestBytes !== null ) {
				$context[ 'request_bytes' ] = $requestBytes;
			}
			if ( \function_exists( 'curl_strerror' ) ) {
				self::attempt( static function () use ( &$context, $errno ) {
					$context[ 'message' ] = \curl_strerror( $errno );
				} );
			}
		}
		ErrorLog::write( 'Shield scan background request failed: '.ErrorLog::context( $context, \array_keys( $context ) ) );
	}

	public static function itemFailure( QueueItemVO $item, ?\Throwable $e ) :void {
		$context = [
			'scan_id'  => $item->scan_id,
			'qitem_id' => $item->qitem_id,
			'scan'     => $item->scan,
			'attempt'  => $item->attempts,
		];
		if ( $e === null ) {
			$prefix = 'Shield scan queue item finished_at update unconfirmed (row gone, unchanged or write failed): ';
		}
		else {
			$prefix = 'Shield scan processing exception: ';
			$context += self::exceptionDetails( $e );
			$context[ 'message' ] = $e->getMessage();
		}
		ErrorLog::write( $prefix.ErrorLog::context( $context, \array_keys( $context ) ) );
	}
}
