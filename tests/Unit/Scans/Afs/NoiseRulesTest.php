<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Scans\Afs;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Malware\NoiseRules;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\NoiseRulesFixture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class NoiseRulesTest extends BaseUnitTest {

	public function test_initial_font_rule_is_scoped_to_the_retired_skip_and_cannot_override_a_stored_set() :void {
		$dir = \dirname( __DIR__, 3 ).'/fixtures/scans/noise/';
		$published = \array_column( \json_decode( \file_get_contents( $dir.'rules.json' ), true ), null, 'id' );
		$this->assertSame( $published[ 'dompdf_font_metrics_file' ], \json_decode( NoiseRules::INITIAL_FONT_RULE, true ) );
		$bytes = \gzdecode( \file_get_contents( $dir.'Lato-Regular.ufm.php.gz' ) );
		$fixture = new NoiseRulesFixture();
		$client = $fixture->client();
		$path = '/fonts/Lato.UFM.PHP';
		delete_option( NoiseRulesFixture::OPTION );
		$this->assertTrue( ( new NoiseRules( NoiseRulesFixture::OPTION ) )->matches( $bytes, $path ) );
		$this->assertTrue( $client->matches( $bytes, $path ) );
		$this->assertFalse( $client->matches( $bytes, 'other.php' ) );
		$this->assertFalse( $client->matches( $bytes.' echo 1;', $path ) );
		foreach ( [ 'invalid', $fixture->signed( [ 'expiresAt' => 1 ] ), $fixture->signed( [ 'rules' => [] ] ) ] as $stored ) {
			update_option( NoiseRulesFixture::OPTION, $stored );
			$this->assertFalse( $client->matches( $bytes, $path ) );
		}
	}

	public function test_production_keys_load_and_ignore_an_untrusted_set() :void {
		$fixture = new NoiseRulesFixture();
		update_option( NoiseRulesFixture::OPTION, $fixture->signed() );
		$rules = new NoiseRules( NoiseRulesFixture::OPTION );
		$this->assertFalse( $rules->matches( 'SHIELD_TEST_MALWARE_MARKER' ) );
	}

	public function test_refresh_rejects_bad_updates_and_accepts_a_newer_withdrawal() :void {
		$fixture = new NoiseRulesFixture();
		$rules = $fixture->client();
		$body = $fixture->signed();
		$original = $body;
		Functions\when( 'wp_remote_get' )->alias( function ( $url, $args ) use ( &$body ) {
			$this->assertSame( 'https://api.orlesecurity.com/api/apto/v1/client-rules/noise/1', $url );
			$this->assertSame( 0, $args[ 'redirection' ] );
			$this->assertSame( 131073, $args[ 'limit_response_size' ] );
			return [ 'body' => $body ];
		} );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r[ 'body' ] );
		$rules->refresh( 'test' );
		$this->assertTrue( $rules->matches( 'SHIELD_TEST_MALWARE_MARKER' ) );
		$this->assertFalse( $rules->matches( 'SHIELD_TEST_MALWARE_MARKER extra' ) );
		$new = [ 'sequence' => 11 ];
		foreach ( [
			'', 'broken', \str_repeat( 'x', 131073 ),
			$fixture->signed( $new, 'ruleset' ),
			( new NoiseRulesFixture() )->signed( $new ),
			$fixture->signed( [ 'sequence' => 9 ] ),
			$fixture->signed( [ 'rules' => [] ] ),
			$fixture->signed( $new + [ 'schema' => 2 ] ),
			$fixture->signed( $new + [ 'expiresAt' => \time() - 1 ] ),
			$fixture->signed( $new + [ 'rules' => [ [ 'id' => 'x', 'maxBytes' => 2, 'regex' => '~.*~' ] ] ] ),
			$fixture->signed( $new + [ 'rules' => [ [ 'id' => 'x', 'maxBytes' => 2, 'regex' => '~\A(\z~' ] ] ] ),
		] as $body ) {
			$rules->refresh( 'test' );
			$this->assertSame( $original, get_option( NoiseRulesFixture::OPTION ) );
		}
		$body = $fixture->signed( $new + [ 'rules' => [] ] );
		$rules->refresh( 'test' );
		$this->assertSame( $body, get_option( NoiseRulesFixture::OPTION ) );
		$this->assertFalse( $rules->matches( 'SHIELD_TEST_MALWARE_MARKER' ) );
	}

	public function test_stored_signature_expiry_size_and_exact_match_are_enforced_at_use() :void {
		$fixture = new NoiseRulesFixture();
		$rules = $fixture->client();
		$input = 'SHIELD_TEST_MALWARE_MARKER';
		$changed = \json_decode( $fixture->signed(), true );
		$changed[ 'payload' ] = \base64_encode( \base64_decode( $changed[ 'payload' ] ).' ' );
		foreach ( [
			\json_encode( $changed ),
			$fixture->signed( [ 'expiresAt' => 1 ] ),
			$fixture->signed( [ 'rules' => [ [ 'id' => 'x', 'maxBytes' => 2, 'regex' => '~\ASHIELD_TEST_MALWARE_MARKER\z~' ] ] ] ),
			$fixture->signed( [ 'rules' => [ [ 'id' => 'x', 'maxBytes' => 128, 'regex' => '~\ASHIELD|MARKER\z~' ] ] ] ),
		] as $bytes ) {
			update_option( NoiseRulesFixture::OPTION, $bytes );
			$this->assertFalse( $rules->matches( $input ) );
		}
	}
}
