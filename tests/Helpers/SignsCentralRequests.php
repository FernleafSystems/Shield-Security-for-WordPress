<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers;

use FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support\SignedRequest;

/**
 * Builds a ShieldCentral route request with a JSON body, signed as Central signs it: with the SHA-256 of the
 * connection's shared secret as the key.
 */
trait SignsCentralRequests {

	private function signedCentralRequest(
		string $route,
		array $body,
		string $sharedSecret,
		?int $timestamp = null,
		?string $nonce = null
	) :\WP_REST_Request {
		$path = '/shield/v1/shield-central/'.\ltrim( $route, '/' );
		$json = (string)\json_encode( $body );
		$timestamp ??= \time();
		$nonce ??= \bin2hex( \random_bytes( 16 ) );

		$req = new \WP_REST_Request( 'POST', $path );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_header( SignedRequest::HEADER_TIMESTAMP, (string)$timestamp );
		$req->set_header( SignedRequest::HEADER_NONCE, $nonce );
		$req->set_header( SignedRequest::HEADER_SIGNATURE, \hash_hmac( 'sha256', \implode( "\n", [
			SignedRequest::VERSION,
			$path,
			(string)( $body[ 'site_uuid' ] ?? '' ),
			(string)$timestamp,
			$nonce,
			\hash( 'sha256', $json ),
		] ), \hash( 'sha256', $sharedSecret ) ) );
		$req->set_body( $json );
		return $req;
	}
}
