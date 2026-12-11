<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support;

/**
 * A request Central signed for this site. Central signs, with the SHA-256 of the connection's shared secret as the key,
 * one line each of: the protocol version, the REST route, the site's UUID, the time, a nonce and the SHA-256 of the
 * exact body. So a signature is good for one site, one route and one body, and its time and nonce stop it being used
 * twice. The body's parameters are read from the body alone, since nothing else in the request is signed.
 */
class SignedRequest {

	public const VERSION = 'shield-central-v1';

	public const HEADER_TIMESTAMP = 'X-Shield-Central-Timestamp';

	public const HEADER_NONCE = 'X-Shield-Central-Nonce';

	public const HEADER_SIGNATURE = 'X-Shield-Central-Signature';

	private string $route;

	private string $body;

	private array $params;

	private string $timestamp;

	private string $nonce;

	private string $signature;

	public function __construct( \WP_REST_Request $req ) {
		$this->route = \rtrim( (string)$req->get_route(), '/' );
		$this->body = (string)$req->get_body();
		$params = $req->get_json_params() ?? $req->get_body_params();
		$this->params = \is_array( $params ) ? $params : [];
		$this->timestamp = (string)$req->get_header( self::HEADER_TIMESTAMP );
		$this->nonce = (string)$req->get_header( self::HEADER_NONCE );
		$this->signature = \strtolower( (string)$req->get_header( self::HEADER_SIGNATURE ) );
	}

	/**
	 * Whether it carries a signature, right or wrong.
	 */
	public function isSigned() :bool {
		return $this->signature !== '';
	}

	/**
	 * Whether it was signed with $key, with a time and nonce in the form Central sends them.
	 */
	public function isSignedWith( string $key ) :bool {
		return $key !== ''
			   && \preg_match( '#\A[0-9]{1,12}\z#', $this->timestamp ) === 1
			   && \preg_match( '#\A[0-9a-f]{32}\z#', $this->nonce ) === 1
			   && \preg_match( '#\A[0-9a-f]{64}\z#', $this->signature ) === 1
			   && \hash_equals( \hash_hmac( 'sha256', $this->signedText(), $key ), $this->signature );
	}

	public function siteUuid() :string {
		$siteUuid = $this->param( 'site_uuid' );
		return \is_string( $siteUuid ) ? $siteUuid : '';
	}

	/**
	 * @return mixed A parameter from the signed body.
	 */
	public function param( string $key ) {
		return $this->params[ $key ] ?? null;
	}

	public function timestamp() :int {
		return (int)$this->timestamp;
	}

	public function nonce() :string {
		return $this->nonce;
	}

	private function signedText() :string {
		return \implode( "\n", [
			self::VERSION,
			$this->route,
			$this->siteUuid(),
			$this->timestamp,
			$this->nonce,
			\hash( 'sha256', $this->body ),
		] );
	}
}
