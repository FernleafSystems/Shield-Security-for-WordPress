<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Rest\ShieldCentral;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\CentralController;
use FernleafSystems\Wordpress\Plugin\Shield\Components\ComponentLoader;
use FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support\{
	ConnectionStore,
	PairingTokenStore
};
use FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\v1\Route\{
	OptionsGet,
	PairBootstrap,
	PairCleanup,
	PairFinalize,
	RouteProcessorMap,
	SiteUnpair,
	SyncCollect
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\SignsCentralRequests;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginControllerInstaller;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\UnitTestControllerFactory;

class RouteProcessorMapTest extends BaseUnitTest {

	use SignsCentralRequests;

	private bool $enabled = true;

	protected function setUp() :void {
		parent::setUp();
		\Brain\Monkey\Filters\expectApplied( 'shield/central/enabled' )->andReturnUsing( fn() => $this->enabled );
		UnitTestControllerFactory::install( null, null, (object)[
			'comps'    => new ComponentLoader(),
			'opts'     => new class {
				public function optIs( string $key, string $value ) :bool {
					return true;
				}
			},
			'this_req' => (object)[ 'is_force_off' => false ],
		] );
		Functions\when( 'rest_url' )->alias(
			static fn( string $path = '' ) :string => 'https://shield.test/wp-json/'.\ltrim( $path, '/' )
		);
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_retained_processors_reject_after_disabling() :void {
		$map = ( new RouteProcessorMap() )->map();
		$this->enabled = false;
		foreach ( $map as $processor ) {
			$result = $processor( new \WP_REST_Request( [] ) );
			$this->assertFalse( $result[ 'success' ] );
			$this->assertSame( 'central_disabled', $result[ 'diagnostic_code' ] );
		}
	}

	public function test_pairing_flow_creates_connection_material_and_unpairs_when_signed_with_it() :void {
		$issued = ( new CentralController() )->issuePairingToken();
		$map = ( new RouteProcessorMap() )->map();

		$bootstrap = $map[ PairBootstrap::class ]( new \WP_REST_Request( [
			'pairing_token' => $issued[ 'pairing_token' ],
			'site_url'      => 'https://shield.test',
		] ) );

		$this->assertTrue( $bootstrap[ 'success' ] );
		$this->assertNotEmpty( $bootstrap[ 'pairing_session' ] );
		$this->assertFalse( ( new PairingTokenStore() )->has( $issued[ 'pairing_token' ] ) );

		$reuse = $map[ PairBootstrap::class ]( new \WP_REST_Request( [
			'pairing_token' => $issued[ 'pairing_token' ],
			'site_url'      => 'https://shield.test',
		] ) );

		$this->assertFalse( $reuse[ 'success' ] );
		$this->assertSame( 'invalid_pairing_token', $reuse[ 'diagnostic_code' ] );

		$finalize = $map[ PairFinalize::class ]( new \WP_REST_Request( [
			'pairing_session' => $bootstrap[ 'pairing_session' ],
			'site_uuid'       => 'site-uuid',
		] ) );

		$this->assertTrue( $finalize[ 'success' ] );
		$this->assertSame( 'hmac', $finalize[ 'preferred_auth_mode' ] );
		$this->assertNotEmpty( $finalize[ 'connection_material' ][ 'shared_secret' ] );

		$sendingTheSecret = $map[ SiteUnpair::class ]( new \WP_REST_Request( [
			'site_uuid'           => 'site-uuid',
			'connection_material' => $finalize[ 'connection_material' ],
		] ) );

		$this->assertSame( 'invalid_signature', $sendingTheSecret[ 'diagnostic_code' ] );
		$this->assertNotSame( [], ( new ConnectionStore() )->read() );

		$unpair = $map[ SiteUnpair::class ]( $this->signedCentralRequest(
			'site/unpair',
			[ 'site_uuid' => 'site-uuid' ],
			$finalize[ 'connection_material' ][ 'shared_secret' ]
		) );

		$this->assertTrue( $unpair[ 'success' ] );
		$this->assertSame( [], ( new ConnectionStore() )->read() );
	}

	public function test_signed_pair_cleanup_removes_the_finalized_connection() :void {
		$issued = ( new CentralController() )->issuePairingToken();
		$map = ( new RouteProcessorMap() )->map();

		$bootstrap = $map[ PairBootstrap::class ]( new \WP_REST_Request( [
			'pairing_token' => $issued[ 'pairing_token' ],
			'site_url'      => 'https://shield.test',
		] ) );

		$finalize = $map[ PairFinalize::class ]( new \WP_REST_Request( [
			'pairing_session' => $bootstrap[ 'pairing_session' ],
			'site_uuid'       => 'site-uuid',
		] ) );

		$cleanup = $map[ PairCleanup::class ]( $this->signedCentralRequest(
			'pair/cleanup',
			[ 'site_uuid' => 'site-uuid' ],
			$finalize[ 'connection_material' ][ 'shared_secret' ]
		) );

		$this->assertTrue( $cleanup[ 'success' ] );
		$this->assertSame( [], ( new ConnectionStore() )->read() );
	}

	public function test_pair_cleanup_keeps_the_connection_unless_signed_for_it() :void {
		$store = new ConnectionStore();
		$store->create( 'site-uuid' );
		$cleanup = ( new RouteProcessorMap() )->map()[ PairCleanup::class ];

		$wronglySigned = $cleanup( $this->signedCentralRequest( 'pair/cleanup', [ 'site_uuid' => 'site-uuid' ], 'wrong' ) );

		$this->assertFalse( $wronglySigned[ 'success' ] );
		$this->assertTrue( $wronglySigned[ 'reconnect_required' ] );
		$this->assertSame( 'invalid_signature', $wronglySigned[ 'diagnostic_code' ] );
		$this->assertNotSame( [], $store->read() );

		$this->assertTrue( $cleanup( new \WP_REST_Request( [ 'site_uuid' => 'site-uuid', 'pairing_session' => 'session' ] ) )[ 'success' ] );
		$this->assertNotSame( [], $store->read() );
	}

	public function test_invalid_pairing_token_returns_app_level_failure() :void {
		$response = ( ( new RouteProcessorMap() )->map()[ PairBootstrap::class ] )( new \WP_REST_Request( [
			'pairing_token' => 'bad-token',
		] ) );

		$this->assertFalse( $response[ 'success' ] );
		$this->assertSame( 'invalid_pairing_token', $response[ 'diagnostic_code' ] );
	}

	public function test_connected_routes_ask_to_reconnect_for_any_request_not_signed_for_the_site() :void {
		$secret = ( new ConnectionStore() )->create( 'site-uuid' )[ 'connection_material' ][ 'shared_secret' ];
		$map = ( new RouteProcessorMap() )->map();

		foreach ( [ SyncCollect::class => 'sync/collect', OptionsGet::class => 'options/get' ] as $class => $route ) {
			foreach ( [
				new \WP_REST_Request( [ 'site_uuid' => 'site-uuid', 'connection_material' => [ 'shared_secret' => $secret ] ] ),
				$this->signedCentralRequest( $route, [ 'site_uuid' => 'site-uuid' ], 'wrong' ),
				$this->signedCentralRequest( $route, [ 'site_uuid' => 'other-site' ], $secret ),
			] as $req ) {
				$response = $map[ $class ]( $req );
				$this->assertFalse( $response[ 'success' ] );
				$this->assertTrue( $response[ 'reconnect_required' ] );
				$this->assertSame( 'invalid_signature', $response[ 'diagnostic_code' ] );
			}
		}
	}
}
