<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Utilities\SignedFiles;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\SelfTest;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles\{
	Base64,
	EnvelopeVerifier,
	SignedFileRefused,
	TrustedKeys
};
use PHPUnit\Framework\TestCase;

class EnvelopeVerifierTest extends TestCase {

	private const FORMAT = 'test-signed/1';

	private string $secret;

	private array $key;

	protected function setUp() :void {
		parent::setUp();
		$pair = \sodium_crypto_sign_keypair();
		$this->secret = \sodium_crypto_sign_secretkey( $pair );
		$public = \sodium_crypto_sign_publickey( $pair );
		$this->key = [
			'keyId'     => TrustedKeys::keyId( $public ),
			'epoch'     => 1,
			'publicKey' => \base64_encode( $public ),
		];
	}

	public function test_accepts_a_correctly_signed_envelope() :void {
		$verified = $this->verifier()->verify( $this->envelope( 'the payload' ) );

		$this->assertSame( 'the payload', $verified->payload );
		$this->assertSame( $this->key[ 'keyId' ], $verified->keyId );
		$this->assertSame( 1, $verified->epoch );
	}

	public function test_refuses_a_changed_payload() :void {
		$envelope = \json_decode( $this->envelope( 'the payload' ), true );
		$envelope[ 'payload' ] = \base64_encode( 'another payload' );

		$this->assertRefused( 'invalid_signature', \json_encode( $envelope ) );
	}

	public function test_refuses_a_signature_for_another_context() :void {
		$this->assertRefused( 'wrong_context', $this->envelope( 'the payload', 'other' ) );
	}

	public function test_refuses_another_format() :void {
		$this->assertRefused( 'invalid_envelope', $this->envelope( 'the payload', 'ruleset', 'other-signed/1' ) );
	}

	public function test_refuses_a_key_it_does_not_trust() :void {
		$other = \sodium_crypto_sign_keypair();
		$this->secret = \sodium_crypto_sign_secretkey( $other );
		$envelope = \json_decode( $this->envelope( 'the payload' ), true );
		$envelope[ 'keyId' ] = TrustedKeys::keyId( \sodium_crypto_sign_publickey( $other ) );

		$this->assertRefused( 'untrusted_key', \json_encode( $envelope ) );
	}

	public function test_refuses_a_signature_by_another_key_under_a_trusted_key_id() :void {
		$this->secret = \sodium_crypto_sign_secretkey( \sodium_crypto_sign_keypair() );

		$this->assertRefused( 'invalid_signature', $this->envelope( 'the payload' ) );
	}

	public function test_refuses_a_file_over_the_size_limit() :void {
		$verifier = new EnvelopeVerifier( new TrustedKeys( [ $this->key ] ), self::FORMAT, 'ruleset', 100 );
		$this->expectException( SignedFileRefused::class );
		$verifier->verify( $this->envelope( \str_repeat( 'x', 200 ) ) );
	}

	public function test_refuses_text_that_is_not_an_envelope() :void {
		$this->assertRefused( 'invalid_envelope', 'not json' );
		$this->assertRefused( 'invalid_envelope', '[]' );
	}

	public function test_base64_accepts_only_canonical_text() :void {
		$this->assertSame( 'ab', Base64::decode( 'YWI=' ) );
		$this->assertNull( Base64::decode( 'YWI' ) );
		$this->assertNull( Base64::decode( 'YW I=' ) );
		$this->assertNull( Base64::decode( 'YWJ=' ) );
	}

	public function test_trusted_keys_refuse_a_key_id_that_does_not_match_its_key() :void {
		$this->expectException( \InvalidArgumentException::class );
		new TrustedKeys( [ \array_merge( $this->key, [ 'keyId' => '0000000000000000' ] ) ] );
	}

	public function test_trusted_keys_refuse_a_reused_epoch() :void {
		$other = [
			'keyId'     => TrustedKeys::keyId( $public = \sodium_crypto_sign_publickey( \sodium_crypto_sign_keypair() ) ),
			'epoch'     => 1,
			'publicKey' => \base64_encode( $public ),
		];
		$this->expectException( \InvalidArgumentException::class );
		new TrustedKeys( [ $this->key, $other ] );
	}

	public function test_the_firewall_self_test_passes_on_this_host() :void {
		$this->assertTrue( SelfTest::run() );
	}

	private function verifier() :EnvelopeVerifier {
		return new EnvelopeVerifier( new TrustedKeys( [ $this->key ] ), self::FORMAT, 'ruleset', 4096 );
	}

	private function envelope( string $payload, string $context = 'ruleset', string $format = self::FORMAT ) :string {
		return (string)\json_encode( [
			'format'    => $format,
			'keyId'     => $this->key[ 'keyId' ],
			'context'   => $context,
			'payload'   => \base64_encode( $payload ),
			'signature' => \base64_encode( \sodium_crypto_sign_detached( $format."\n".$context."\n".$payload, $this->secret ) ),
		] );
	}

	private function assertRefused( string $reason, string $bytes ) :void {
		try {
			$this->verifier()->verify( $bytes );
			$this->fail( 'Expected the envelope to be refused: '.$reason );
		}
		catch ( SignedFileRefused $e ) {
			$this->assertSame( $reason, $e->reason );
		}
	}
}
