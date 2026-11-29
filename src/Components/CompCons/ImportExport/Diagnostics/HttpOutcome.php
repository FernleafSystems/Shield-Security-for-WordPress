<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics;

class HttpOutcome {

	private string $body;
	private bool $hasResponse;
	private ?int $status;
	private string $errorMessage;

	public function __construct( string $body, bool $hasResponse, ?int $status = null, string $errorMessage = '' ) {
		$this->body = $body;
		$this->hasResponse = $hasResponse;
		$this->status = $status;
		$this->errorMessage = $errorMessage;
	}

	public static function fromRequest( string $body, object $request ) :self {
		$response = $request->lastResponse ?? null;
		$status = $response ? (int)$response->getCode() : null;
		$error = $request->lastError ?? null;
		// The request helper reports every failure under one error code, so the transport's message is all there is.
		$errorMessage = $response === null && \is_object( $error ) && \is_callable( [ $error, 'get_error_message' ] )
			? \trim( (string)$error->get_error_message() )
			: '';

		return new self( $body, $response !== null, $status && $status > 0 ? $status : null, $errorMessage );
	}

	public function body() :string {
		return $this->body;
	}

	public function hasResponse() :bool {
		return $this->hasResponse;
	}

	public function status() :?int {
		return $this->status;
	}

	/**
	 * Why there was no response, in the transport's own words. Empty when there was a response.
	 */
	public function errorMessage() :string {
		return $this->errorMessage;
	}

	/**
	 * Whether the wait ran out after the connection was made. The other site may have received and acted on such a
	 * request; it hasn't received one that failed to resolve or connect, including a connection that timed out.
	 * cURL and PHP streams each word this case their own way, and cURL words a stalled TLS handshake the same way,
	 * so that rare case reads as a possible delivery.
	 */
	public function timedOutAwaitingResponse() :bool {
		return !$this->hasResponse
			   && \preg_match( '#operation timed out|fsocket timed out#i', $this->errorMessage ) === 1;
	}

	public function observationFields() :array {
		$fields = [];
		if ( $this->status !== null ) {
			$fields[ 'http_status' ] = $this->status;
		}
		if ( $this->timedOutAwaitingResponse() ) {
			$fields[ 'error_category' ] = SyncObservation::ERROR_TIMEOUT;
		}
		return $fields;
	}
}
