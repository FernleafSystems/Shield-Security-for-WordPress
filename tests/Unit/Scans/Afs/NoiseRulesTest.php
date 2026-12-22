<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Scans\Afs;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Malware\NoiseRules;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\NoiseRulesFixture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class NoiseRulesTest extends BaseUnitTest {

	public function test_initial_font_rule_is_scoped_to_the_retired_skip_and_cannot_override_a_stored_set() :void {
		$dir = \dirname( __DIR__, 3 ).'/fixtures/scans/noise/';
		$published = \array_column( NoiseRulesFixture::publishedRules(), null, 'id' );
		$this->assertSame( $published[ 'dompdf_font_metrics_file' ], \json_decode( NoiseRules::INITIAL_FONT_RULE, true ) );
		$this->assertSame( $published[ 'sucuri_log_file' ], \json_decode( NoiseRules::INITIAL_SUCURI_RULE, true ) );
		$this->assertSame( $published[ 'wpbakery_class_map_file' ], \json_decode( NoiseRules::INITIAL_WPBAKERY_RULE, true ) );
		$this->assertSame( $published[ 'wp_toolkit_token' ][ 'signatures' ], \array_keys( NoiseRules::toolkitFields() ) );
		$literals = \json_decode( \file_get_contents( \dirname( __DIR__, 4 ).'/src/Scans/Afs/Malware/literal-signatures.json' ), true, 8, \JSON_THROW_ON_ERROR );
		$this->assertSame( $published[ 'wp_super_cache_image' ][ 'signatures' ], $literals[ 'imageSignatures' ] );
		$bytes = \gzdecode( \file_get_contents( $dir.'Lato-Regular.ufm.php.gz' ) );
		$fixture = new NoiseRulesFixture();
		$client = $fixture->client();
		$path = '/fonts/Lato.UFM.PHP';
		delete_option( NoiseRulesFixture::OPTION );
		$this->assertTrue( ( new NoiseRules( NoiseRulesFixture::OPTION ) )->forFile( $path )->matches( $bytes ) );
		$this->assertTrue( $client->forFile( $path )->matches( $bytes ) );
		$this->assertFalse( $client->forFile( 'other.php' )->matches( $bytes ) );
		$this->assertFalse( $client->forFile( $path )->matches( $bytes.' echo 1;' ) );
		foreach ( [ 'invalid', $fixture->signed( [ 'expiresAt' => 1 ] ), $fixture->signed( [ 'rules' => [] ] ) ] as $stored ) {
			update_option( NoiseRulesFixture::OPTION, $stored );
			$this->assertFalse( $client->forFile( $path )->matches( $bytes ) );
		}
	}

	public function test_production_keys_load_and_ignore_an_untrusted_set() :void {
		$fixture = new NoiseRulesFixture();
		update_option( NoiseRulesFixture::OPTION, $fixture->signed() );
		$rules = new NoiseRules( NoiseRulesFixture::OPTION );
		$this->assertFalse( $rules->forFile( 'test.php' )->matches( 'SHIELD_TEST_MALWARE_MARKER' ) );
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
		$this->assertTrue( $rules->forFile( 'test.php' )->matches( 'SHIELD_TEST_MALWARE_MARKER' ) );
		$this->assertFalse( $rules->forFile( 'test.php' )->matches( 'SHIELD_TEST_MALWARE_MARKER extra' ) );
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
		$scoped = [ 'id' => 'wp_super_cache_image', 'maxBytes' => 1024, 'signatures' => [ 'Nob3' ] ];
		$body = $fixture->signed( $new + [ 'rules' => [ $scoped, [ 'signatures' => [ 'kYXRl' ] ] + $scoped ] ] );
		$rules->refresh( 'test' );
		$this->assertSame( $original, get_option( NoiseRulesFixture::OPTION ) );

		foreach ( [
			[ 'id' => 'unknown' ],
			[ 'id' => 'wp_toolkit_token' ],
			[ 'signatures' => [] ],
			[ 'signatures' => [ 'Nob3', 'Nob3' ] ],
			[ 'signatures' => [ 'Nob3', 1234 ] ],
			[ 'signatures' => [ 'a.*b' ] ],
			[ 'signatures' => [ 'abc123' ] ],
			[ 'signatures' => \array_map( 'strval', \range( 1000, 1256 ) ) ],
			[ 'regex' => '~\Aany\z~' ],
		] as $change ) {
			$body = $fixture->signed( $new + [ 'rules' => [ $change + $scoped ] ] );
			$rules->refresh( 'test' );
			$this->assertSame( $original, get_option( NoiseRulesFixture::OPTION ) );
		}
		$body = $fixture->signed( $new + [ 'rules' => [] ] );
		$rules->refresh( 'test' );
		$this->assertSame( $body, get_option( NoiseRulesFixture::OPTION ) );
		$this->assertFalse( $rules->forFile( 'test.php' )->matches( 'SHIELD_TEST_MALWARE_MARKER' ) );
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
			$this->assertFalse( $rules->forFile( 'test.php' )->matches( $input ) );
		}
	}
}
