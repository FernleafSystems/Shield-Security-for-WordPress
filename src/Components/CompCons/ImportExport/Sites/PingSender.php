<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginImportExport_UpdateNotified;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\{
	HttpOutcome,
	SyncObservation
};
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\URL;

class PingSender {

	private SyncSiteUrlValidator $urlValidator;

	public function __construct( ?SyncSiteUrlValidator $urlValidator = null ) {
		$this->urlValidator = $urlValidator ?? new SyncSiteUrlValidator();
	}

	/**
	 * The ping carries nothing: it can only make the site pull from its own master. Clients before 22.5.3 ignore a
	 * ping naming their master at a different address (http or https, "www.") or with an import ID other than theirs.
	 * Each ping's address is unique, so a page cache in front of the site can't answer it in the site's place.
	 *
	 * @return array{success:bool,http_code:int,error:string,observation:?array}
	 */
	public function send( string $url, int $timeout = QueueProcessor::NOTIFY_TIMEOUT ) :array {
		try {
			$url = $this->urlValidator->validateTrustedSyncUrl( $url );
		}
		catch ( \InvalidArgumentException $e ) {
			return self::result( false, 0, $e->getMessage(), self::observation(
				SyncObservation::RESULT_LOCAL_TARGET_VALIDATION_FAILED
			) );
		}

		$targetUrl = URL::Build( $url, ActionData::Build( PluginImportExport_UpdateNotified::class, false, [], true ) );
		return ( new ScopedTargetHostRequest() )->run( $targetUrl, static function () use ( $targetUrl, $url, $timeout ) :array {
			$http = Services::HttpRequest();
			$http->get( $targetUrl, [
				'timeout'            => $timeout,
				'reject_unsafe_urls' => true,
			] );
			$outcome = HttpOutcome::fromRequest( '', $http );
			$status = $outcome->status() ?? 0;
			// A site that takes the ping answers 2xx: a linked client its own reply, an earlier version its ordinary
			// page. Any other answer comes from something in the way. A request that was sent but not answered in time
			// may still have been received, so it counts as sent.
			$sent = ( $status >= 200 && $status < 300 ) || $outcome->timedOutAwaitingResponse();
			if ( $sent ) {
				$error = '';
			}
			elseif ( $outcome->hasResponse() ) {
				/* translators: %d: HTTP status code */
				$error = \sprintf( __( 'The site answered with HTTP status %d.', 'wp-simple-firewall' ), $status );
			}
			else {
				// WordPress quotes the whole request URL when it blocks an outbound request; the site's address is enough.
				$error = \str_replace( $targetUrl, $url, $outcome->errorMessage() );
			}
			return self::result(
				$sent,
				$status,
				$error,
				self::observation(
					$outcome->hasResponse()
						? SyncObservation::RESULT_HTTP_RESPONSE_RECEIVED
						: SyncObservation::RESULT_NO_HTTP_RESPONSE,
					$outcome->observationFields()
				)
			);
		} );
	}

	/**
	 * @return array{success:bool,http_code:int,error:string,observation:?array}
	 */
	private static function result( bool $success, int $httpCode, string $error, ?array $observation ) :array {
		return [
			'success'   => $success,
			'http_code' => $httpCode,
			'error'     => $error,
			'observation' => $observation,
		];
	}

	private static function observation( string $result, array $optional = [] ) :?array {
		return SyncObservation::create(
			Services::Request()->ts(),
			SyncObservation::PHASE_NOTIFICATION,
			$result,
			SyncObservation::VERIFICATION_NOT_APPLICABLE,
			$optional
		);
	}
}
