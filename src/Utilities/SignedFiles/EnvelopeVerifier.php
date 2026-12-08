<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles;

/**
 * Checks a signed envelope: { format, keyId, context, payload, signature }, with the payload and signature in
 * base64. The signature covers `<format>\n<context>\n` followed by the exact payload bytes, so nothing is
 * canonicalised, and the format and context names keep a signature for one kind of file from passing as another.
 *
 * Only the envelope is checked here. Each kind of file checks its own payload.
 */
final class EnvelopeVerifier {

	private TrustedKeys $keys;

	private string $format;

	private string $context;

	private int $maxBytes;

	public function __construct( TrustedKeys $keys, string $format, string $context, int $maxBytes ) {
		$this->keys = $keys;
		$this->format = $format;
		$this->context = $context;
		$this->maxBytes = $maxBytes;
	}

	/**
	 * @throws SignedFileRefused
	 */
	public function verify( string $bytes ) :VerifiedEnvelope {
		if ( \strlen( $bytes ) > $this->maxBytes ) {
			throw new SignedFileRefused( 'file_too_large' );
		}
		$envelope = \json_decode( $bytes, false, 8 );
		if ( !$envelope instanceof \stdClass || ( $envelope->format ?? null ) !== $this->format
			 || !\is_string( $envelope->keyId ?? null ) || !\is_string( $envelope->context ?? null )
			 || !\is_string( $envelope->payload ?? null ) || !\is_string( $envelope->signature ?? null ) ) {
			throw new SignedFileRefused( 'invalid_envelope' );
		}
		$key = $this->keys->find( $envelope->keyId );
		if ( $key === null ) {
			throw new SignedFileRefused( 'untrusted_key' );
		}
		$payload = Base64::decode( $envelope->payload );
		$signature = Base64::decode( $envelope->signature );
		if ( $payload === null || $signature === null
			 || !SignatureCheck::verifies( $signature, $this->format."\n".$envelope->context."\n".$payload, $key[ 'key' ] ) ) {
			throw new SignedFileRefused( 'invalid_signature' );
		}
		if ( $envelope->context !== $this->context ) {
			throw new SignedFileRefused( 'wrong_context' );
		}
		return new VerifiedEnvelope( $envelope->keyId, $key[ 'epoch' ], $payload );
	}
}
