<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	RuleSetStore,
	Schema
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\FirewallRulesFixture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles\{
	EnvelopeVerifier,
	SignedFileRefused,
	TrustedKeys
};

/**
 * Downloaded rule sets: only a set whose signature verifies is stored, a set never replaces a newer one, and a refused
 * set leaves the stored one in place. A key made for the test stands in for the production key.
 */
class FirewallRuleSetStoreTest extends ShieldIntegrationTestCase {

	private string $secret;

	private RuleSetStore $store;

	public function set_up() {
		parent::set_up();
		$pair = \sodium_crypto_sign_keypair();
		$this->secret = \sodium_crypto_sign_secretkey( $pair );
		$public = \sodium_crypto_sign_publickey( $pair );
		$keys = new TrustedKeys( [ [
			'keyId'     => TrustedKeys::keyId( $public ),
			'epoch'     => 1,
			'publicKey' => \base64_encode( $public ),
		] ] );
		// No bundled set, so only downloads are in play.
		$this->store = new RuleSetStore(
			new EnvelopeVerifier( $keys, Schema::FORMAT, Schema::CONTEXT, Schema::MAX_BYTES ),
			\trailingslashit( \get_temp_dir() ).'shield-no-bundled-rules.json'
		);
		$this->store->clear();
	}

	public function tear_down() {
		$this->store->clear();
		parent::tear_down();
	}

	public function test_a_verified_set_is_stored_and_read_back() :void {
		$this->store->storeDownload( $this->envelope( 2 ) );

		$this->assertSame( 2, $this->store->current()->sequence );
	}

	public function test_an_older_set_never_replaces_a_newer_one() :void {
		$this->store->storeDownload( $this->envelope( 2 ) );

		$this->assertRefused( 'older_sequence', $this->envelope( 1 ) );
		$this->assertSame( 2, $this->store->current()->sequence );

		$this->store->storeDownload( $this->envelope( 3 ) );
		$this->assertSame( 3, $this->store->current()->sequence );
	}

	public function test_a_refused_set_leaves_the_stored_set_in_place() :void {
		$this->store->storeDownload( $this->envelope( 2 ) );

		$tampered = \json_decode( $this->envelope( 5 ), true );
		$tampered[ 'payload' ] = \base64_encode( (string)\wp_json_encode( FirewallRulesFixture::payload( [ 'sequence' => 6 ] ) ) );
		$this->assertRefused( 'invalid_signature', (string)\wp_json_encode( $tampered ) );

		$this->assertRefused( 'schema_mismatch', $this->envelope( 7, [ 'schema' => Schema::VERSION + 1 ] ) );

		$this->assertSame( 2, $this->store->current()->sequence );
	}

	private function envelope( int $sequence, array $overrides = [] ) :string {
		$payload = (string)\wp_json_encode( FirewallRulesFixture::payload( \array_merge( [ 'sequence' => $sequence ], $overrides ) ) );
		$public = \sodium_crypto_sign_publickey_from_secretkey( $this->secret );
		return (string)\wp_json_encode( [
			'format'    => Schema::FORMAT,
			'keyId'     => TrustedKeys::keyId( $public ),
			'context'   => Schema::CONTEXT,
			'payload'   => \base64_encode( $payload ),
			'signature' => \base64_encode( \sodium_crypto_sign_detached( Schema::FORMAT."\n".Schema::CONTEXT."\n".$payload, $this->secret ) ),
		] );
	}

	private function assertRefused( string $reason, string $envelope ) :void {
		try {
			$this->store->storeDownload( $envelope );
			$this->fail( 'Expected the set to be refused: '.$reason );
		}
		catch ( SignedFileRefused $e ) {
			$this->assertSame( $reason, $e->reason );
		}
	}
}
