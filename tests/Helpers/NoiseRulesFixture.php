<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers;

use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Malware\NoiseRules;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles\TrustedKeys;

final class NoiseRulesFixture {

	public const OPTION = 'test_noise_rules';

	private string $secret;

	private array $key;

	public function __construct() {
		$pair = \sodium_crypto_sign_keypair();
		$public = \sodium_crypto_sign_publickey( $pair );
		$this->secret = \sodium_crypto_sign_secretkey( $pair );
		$this->key = [ 'keyId' => TrustedKeys::keyId( $public ), 'epoch' => 1, 'publicKey' => \base64_encode( $public ) ];
	}

	public function client() :NoiseRules {
		return new NoiseRules( self::OPTION, [ $this->key ] );
	}

	public function signed( array $changes = [], string $context = 'malware-noise' ) :string {
		$payload = \json_encode( $changes + [
			'schema'    => 1,
			'sequence'  => 10,
			'expiresAt' => \time() + 3600,
			'rules'     => [ [ 'id' => 'sample', 'maxBytes' => 128, 'regex' => '~\ASHIELD_TEST_MALWARE_MARKER\r?\n?\z~' ] ],
		], \JSON_THROW_ON_ERROR );
		return \json_encode( [
			'format'    => 'orle-fw-signed/1',
			'context'   => $context,
			'keyId'     => $this->key[ 'keyId' ],
			'payload'   => \base64_encode( $payload ),
			'signature' => \base64_encode( \sodium_crypto_sign_detached( "orle-fw-signed/1\n".$context."\n".$payload, $this->secret ) ),
		], \JSON_THROW_ON_ERROR );
	}
}
