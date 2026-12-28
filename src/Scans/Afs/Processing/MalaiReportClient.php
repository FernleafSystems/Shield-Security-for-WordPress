<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Processing;

use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;
use FernleafSystems\Wordpress\Services\Utilities\Integrations\WpHashes\Malai;

/** Validate the response before WordPress Services 3.18 returns the untyped field as an array. */
final class MalaiReportClient extends Malai\ObtainAcceptableHashes {

	private Malai\MalwareReport $report;

	public function __construct( string $token ) {
		parent::__construct( $token );
		$this->report = new Malai\MalwareReport( $token );
	}

	public function isReady() :bool {
		return $this->isMyRouteAvailable() && $this->report->isMyRouteAvailable();
	}

	public function submit( array $reports ) :void {
		$accepted = $this->getAcceptableHashes( \array_keys( $reports ) );
		if ( !empty( $accepted ) ) {
			$this->report->report( \array_intersect_key( $reports, \array_flip( $accepted ) ) );
		}
	}

	protected function fireRequestDecodeResponse() :?array {
		try {
			// Decoding as objects keeps a JSON object with numeric keys distinct from a list.
			$response = \json_decode( $this->fireRequest() );
		}
		catch ( \Exception $e ) {
			ErrorLog::write( 'Shield malware reporting: acceptance request failed.' );
			return null;
		}
		$accepted = $response->acceptable_hashes ?? null;
		if ( \is_array( $accepted ) && ( $response->error_code ?? null ) === 0 ) {
			$requested = $this->getRequestVO()->hashes_sha256;
			foreach ( $accepted as $hash ) {
				if ( !\is_string( $hash ) || !\in_array( $hash, $requested, true ) ) {
					ErrorLog::write( 'Shield malware reporting: unexpected hash in acceptance list.' );
					return null;
				}
			}
			return [ 'acceptable_hashes' => $accepted ];
		}
		ErrorLog::write( 'Shield malware reporting: missing or invalid acceptance list.' );
		return null;
	}
}
