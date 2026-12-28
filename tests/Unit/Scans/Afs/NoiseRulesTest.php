<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Scans\Afs;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Malware\NoiseRules;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\NoiseRulesFixture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class NoiseRulesTest extends BaseUnitTest {

	public function test_only_a_valid_download_can_suppress_a_hit() :void {
		$fixture = new NoiseRulesFixture();
		$client = $fixture->client();
		$path = '/fonts/Lato.UFM.PHP';
		$bytes = \gzdecode( \file_get_contents( \dirname( __DIR__, 3 ).'/fixtures/scans/noise/Lato-Regular.ufm.php.gz' ) );
		$rules = NoiseRulesFixture::publishedRules();
		delete_option( NoiseRulesFixture::OPTION );
		$this->assertFalse( $client->forFile( $path )->matches( $bytes ) );
		update_option( NoiseRulesFixture::OPTION, $fixture->signed( [ 'rules' => $rules ] ) );
		$this->assertTrue( $client->forFile( $path )->matches( $bytes ) );
		foreach ( [ 'invalid', $fixture->signed( [ 'rules' => $rules, 'expiresAt' => 1 ] ), $fixture->signed( [ 'rules' => [] ] ) ] as $stored ) {
			update_option( NoiseRulesFixture::OPTION, $stored );
			$this->assertFalse( $client->forFile( $path )->matches( $bytes ) );
		}
	}

	public function test_signed_plugin_file_accepts_a_normalised_root_with_a_trailing_slash() :void {
		Functions\when( 'wp_normalize_path' )->alias( static fn( string $path ) :string =>
			$path === WP_PLUGIN_DIR ? '/plugins/' : $path
		);
		$fixture = new NoiseRulesFixture();
		$file = [ 'plugin/test.php' => \hash( 'sha256', 'fixture' ) ];
		$rules = [ [ 'id' => 'plugin_file_sha256', 'maxBytes' => 64, 'files' => $file ] ];
		update_option( NoiseRulesFixture::OPTION, $fixture->signed( [ 'rules' => $rules ] ) );
		$this->assertTrue( $fixture->client()->forFile( '/plugins/plugin/test.php' )->matches( 'fixture' ) );
	}

	public function test_signed_font_catalogue_checks_the_complete_file_and_minimum_size() :void {
		Functions\when( 'wp_normalize_path' )->returnArg();
		$fixture = new NoiseRulesFixture();
		$client = $fixture->client();
		$rules = NoiseRulesFixture::publishedRules();
		update_option( NoiseRulesFixture::OPTION, $fixture->signed( [ 'rules' => $rules ] ) );
		$family = [
			'variants' => [ [ 'id' => 'regular', 'name' => 'Regular' ] ],
			'subsets'  => [ [ 'id' => 'latin', 'name' => 'Latin' ] ],
		];
		$fonts = [ 'Roboto' => $family, 'Open Sans' => $family ];
		for ( $i = 0; $i < 498; $i++ ) {
			$fonts[ 'Family '.$i ] = $family;
		}
		$catalogue = "<?php return json_decode( '".\json_encode( $fonts, \JSON_THROW_ON_ERROR )."', true );";
		$file = $client->forFile( '/fonts.php' );
		$this->assertTrue( $file->matches( $catalogue ) );
		$this->assertFalse( $file->matches( $catalogue.' echo 1;' ) );
		$this->assertFalse( $file->matches( \str_replace( 'Open Sans', 'Other', $catalogue ) ) );
		\array_pop( $fonts );
		$this->assertFalse( $file->matches( "<?php return json_decode( '".\json_encode( $fonts, \JSON_THROW_ON_ERROR )."', true );" ) );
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
		$status = 200;
		Functions\when( 'wp_remote_get' )->alias( function ( $url, $args ) use ( &$body ) {
			$this->assertSame( 'https://api.orlesecurity.com/api/apto/v1/client-rules/noise/1', $url );
			$this->assertSame( 0, $args[ 'redirection' ] );
			$this->assertSame( 131073, $args[ 'limit_response_size' ] );
			return [ 'body' => $body ];
		} );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static function () use ( &$status ) {
			return $status;
		} );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r[ 'body' ] );
		$rules->refresh( 'test' );
		$this->assertTrue( $rules->forFile( 'test.php' )->matches( 'SHIELD_TEST_MALWARE_MARKER' ) );
		$this->assertFalse( $rules->forFile( 'test.php' )->matches( 'SHIELD_TEST_MALWARE_MARKER extra' ) );
		$new = [ 'sequence' => 11 ];
		$status = 503;
		$body = $fixture->signed( $new + [ 'rules' => [] ] );
		$rules->refresh( 'test' );
		$this->assertSame( $original, get_option( NoiseRulesFixture::OPTION ) );
		$status = 200;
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
			[ 'id' => 'wordfence_rule_comparison' ],
			[ 'id' => 'wordfence_rule_comparison', 'signatures' => [ 'ZXhlY' ], 'regex' => '~\Aany\z~' ],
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
		$cache = \array_column( NoiseRulesFixture::publishedRules(), null, 'id' )[ 'wp_content_cache' ];
		foreach ( [
			[ 'unidentified' => [] ],
			[ 'unidentified' => [ '.*' => '~\Adata\z~' ] ],
			[ 'unidentified' => [ '~\Afile\z~' => '.*' ] ],
			[ 'unidentified' => [ '~\Afile\z~' => [] ] ],
			[ 'unidentified' => [ '~\Afile\z~' => [ 'bad' ] ] ],
			[ 'unidentified' => [ '~\Afile\z~' => \array_fill( 0, 9, \str_repeat( 'a', 64 ) ) ] ],
			[ 'maxBytes' => 65537 ],
			[ 'files' => [] ],
			[ 'regex' => '~\Aany\z~' ],
			[ 'signatures' => [ 'Nob3' ] ],
		] as $change ) {
			$body = $fixture->signed( $new + [ 'rules' => [ $change + $cache ] ] );
			$rules->refresh( 'test' );
			$this->assertSame( $original, get_option( NoiseRulesFixture::OPTION ) );
		}
		$logs = \array_column( NoiseRulesFixture::publishedRules(), null, 'id' )[ 'wp_content_unidentified' ];
		foreach ( [
			[ 'id' => 'unknown' ],
			[ 'unidentified' => [] ],
			[ 'unidentified' => [ 'wflogs/*.php' => '~\Aany\z~' ] ],
			[ 'unidentified' => [ 'wflogs/../file.php' => '~\Aany\z~' ] ],
			[ 'unidentified' => [ 'wflogs/test.php' => '~.*~' ] ],
			[ 'files' => [] ],
			[ 'regex' => '~\Aany\z~' ],
			[ 'signatures' => [ 'Nob3' ] ],
		] as $change ) {
			$body = $fixture->signed( $new + [ 'rules' => [ $change + $logs ] ] );
			$rules->refresh( 'test' );
			$this->assertSame( $original, get_option( NoiseRulesFixture::OPTION ) );
		}
		$plugin = \array_column( NoiseRulesFixture::publishedRules(), null, 'id' )[ 'plugin_file_sha256' ];
		foreach ( [
			[ 'id' => 'unknown' ],
			[ 'files' => [] ],
			[ 'files' => [ 'plugin/test.php' => 'invalid' ] ],
			[ 'files' => [ '../test.php' => \str_repeat( 'a', 64 ) ] ],
			[ 'regex' => '~\Aany\z~' ],
			[ 'signatures' => [ 'Nob3' ] ],
		] as $change ) {
			$body = $fixture->signed( $new + [ 'rules' => [ $change + $plugin ] ] );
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
