<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Rest\ShieldCentral;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support\{
	ConnectionStore,
	SignedRequest
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\SignsCentralRequests;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class ConnectionStoreTest extends BaseUnitTest {

	use SignsCentralRequests;

	protected function setUp() :void {
		parent::setUp();
		Functions\when( 'rest_url' )->alias(
			static fn( string $path = '' ) :string => 'https://shield.test/wp-json/'.\ltrim( $path, '/' )
		);
	}

	public function test_create_returns_raw_secret_once_and_stores_only_its_hash() :void {
		$store = new ConnectionStore();
		$connection = $store->create( 'site-uuid' );

		$this->assertSame( 'hmac', $connection[ 'preferred_auth_mode' ] );
		$this->assertSame( [ 'hmac' ], $connection[ 'established_auth_modes' ] );
		$this->assertSame( 'https://shield.test/wp-json/shield/v1/shield-central', $connection[ 'trusted_endpoint_url' ] );
		$secret = $connection[ 'connection_material' ][ 'shared_secret' ];
		$this->assertNotEmpty( $secret );

		$stored = $store->read();
		$this->assertSame( 'site-uuid', $stored[ 'site_uuid' ] );
		$this->assertSame( \hash( 'sha256', $secret ), $stored[ 'shared_secret_hash' ] );
		$this->assertArrayNotHasKey( 'shared_secret', $stored );
	}

	public function test_verify_takes_a_request_signed_with_the_secret_for_this_site_only() :void {
		$store = new ConnectionStore();
		$secret = $store->create( 'site-uuid' )[ 'connection_material' ][ 'shared_secret' ];

		$this->assertTrue( $store->verify( new SignedRequest( $this->signedCentralRequest( 'sync/collect', [ 'site_uuid' => 'site-uuid' ], $secret ) ) ) );
		$this->assertFalse( $store->verify( new SignedRequest( $this->signedCentralRequest( 'sync/collect', [ 'site_uuid' => 'site-uuid' ], 'wrong' ) ) ) );
		$this->assertFalse( $store->verify( new SignedRequest( $this->signedCentralRequest( 'sync/collect', [ 'site_uuid' => 'other-site' ], $secret ) ) ) );
		$this->assertFalse( $store->verify( new SignedRequest( new \WP_REST_Request( [ 'site_uuid' => 'site-uuid', 'connection_material' => [ 'shared_secret' => $secret ] ] ) ) ) );
	}

	public function test_verify_refuses_every_request_once_the_connection_is_deleted() :void {
		$store = new ConnectionStore();
		$secret = $store->create( 'site-uuid' )[ 'connection_material' ][ 'shared_secret' ];

		$store->delete();

		$this->assertSame( [], $store->read() );
		$this->assertFalse( $store->verify( new SignedRequest( $this->signedCentralRequest( 'sync/collect', [ 'site_uuid' => 'site-uuid' ], $secret ) ) ) );
	}
}
