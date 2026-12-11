<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Rest\ShieldCentral;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\CentralController;
use FernleafSystems\Wordpress\Plugin\Shield\Components\ComponentLoader;
use FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support\{
	CentralDisabledException,
	ConnectionStore,
	PairingSessionStore,
	PairingTokenStore,
	SeenNonceStore,
	SignedRequest
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\SignsCentralRequests;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginControllerInstaller;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\UnitTestControllerFactory;

class CentralControllerTest extends BaseUnitTest {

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
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	/**
	 * @throws \Exception
	 */
	public function test_issue_creates_hash_stored_one_time_token_contract() :void {
		$issued = ( new CentralController() )->issuePairingToken();

		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $issued[ 'pairing_token' ] );
		$this->assertSame( CentralController::PAIRING_TOKEN_TTL, $issued[ 'ttl_seconds' ] );
		$this->assertNotEmpty( $issued[ 'expires_at' ] );
		$this->assertTrue( ( new PairingTokenStore() )->has( $issued[ 'pairing_token' ] ) );

		$stored = \get_option( PairingTokenStore::OPTION_KEY, [] );
		$this->assertIsArray( $stored );
		$this->assertArrayHasKey( \hash( 'sha256', $issued[ 'pairing_token' ] ), $stored );
		$this->assertArrayNotHasKey( $issued[ 'pairing_token' ], $stored );
	}

	public function test_default_off_short_circuits_before_plugin_initialization() :void {
		$this->enabled = false;
		PluginControllerInstaller::reset();
		$this->assertFalse( ( new CentralController() )->isEnabled() );
	}

	public function test_component_is_lazy_and_shared() :void {
		$loader = new ComponentLoader();
		$this->assertInstanceOf( CentralController::class, $loader->central );
		$this->assertSame( $loader->central, $loader->central );
	}

	public function test_disabled_operations_preserve_credentials_and_reenable_checks_expiry() :void {
		\Brain\Monkey\Functions\when( 'rest_url' )->justReturn( 'https://shield.test/wp-json/' );
		$central = new CentralController();
		$valid = $central->issuePairingToken();
		$expired = $central->issuePairingToken( -1 );
		$session = ( new PairingSessionStore() )->create( 'session-token' );
		$secret = ( new ConnectionStore() )->create( 'site-uuid' )[ 'connection_material' ][ 'shared_secret' ];
		$signed = fn( string $route ) => new SignedRequest( $this->signedCentralRequest( $route, [ 'site_uuid' => 'site-uuid' ], $secret ) );
		$tokens = \get_option( PairingTokenStore::OPTION_KEY );
		$connections = \get_option( ConnectionStore::OPTION_KEY );
		$this->enabled = false;
		foreach ( [
			fn() => $central->issuePairingToken(),
			fn() => $central->pairBootstrap( $valid[ 'pairing_token' ], 'https://shield.test' ),
			fn() => $central->pairHealth( $session ),
			fn() => $central->pairFinalize( $session, 'site-uuid' ),
			fn() => $central->pairCleanup( $session, $signed( 'pair/cleanup' ) ),
			fn() => $central->siteUnpair( $signed( 'site/unpair' ) ),
			fn() => $central->syncCollect( $signed( 'sync/collect' ) ),
			fn() => $central->optionsGet( $signed( 'options/get' ) ),
			fn() => $central->optionsSet( $signed( 'options/set' ) ),
		] as $operation ) {
			try {
				$operation();
				$this->fail( 'Disabled operation ran.' );
			}
			catch ( CentralDisabledException $e ) {
				$this->assertSame( $tokens, \get_option( PairingTokenStore::OPTION_KEY ) );
				$this->assertSame( $connections, \get_option( ConnectionStore::OPTION_KEY ) );
				$this->assertTrue( ( new PairingSessionStore() )->exists( $session ) );
			}
		}
		$this->enabled = true;
		$this->assertSame( 'invalid_pairing_token', $central->pairBootstrap( $expired[ 'pairing_token' ], '' )[ 'diagnostic_code' ] );
		$this->assertTrue( $central->pairBootstrap( $valid[ 'pairing_token' ], '' )[ 'success' ] );
	}

	public function test_linked_at_follows_the_stored_connection() :void {
		\Brain\Monkey\Functions\when( 'rest_url' )->justReturn( 'https://shield.test/wp-json/' );
		$central = new CentralController();
		$this->assertSame( 0, $central->linkedAt() );

		( new ConnectionStore() )->create( 'site-uuid' );
		$this->assertEqualsWithDelta( \time(), $central->linkedAt(), 5 );

		( new ConnectionStore() )->delete();
		$this->assertSame( 0, $central->linkedAt() );
	}

	public function test_a_signed_request_is_answered_once_and_its_nonce_kept_past_the_window() :void {
		\Brain\Monkey\Functions\when( 'rest_url' )->justReturn( 'https://shield.test/wp-json/' );
		$central = new CentralController();
		$secret = ( new ConnectionStore() )->create( 'site-uuid' )[ 'connection_material' ][ 'shared_secret' ];
		$req = $this->signedCentralRequest( 'site/unpair', [ 'site_uuid' => 'site-uuid' ], $secret, null, \str_repeat( 'ab', 16 ) );
		$connection = \get_option( ConnectionStore::OPTION_KEY );

		$replayOf = function ( \WP_REST_Request $req ) use ( $connection ) :SignedRequest {
			\update_option( ConnectionStore::OPTION_KEY, $connection );
			return new SignedRequest( $req );
		};

		$this->assertTrue( $central->siteUnpair( new SignedRequest( $req ) )[ 'success' ] );
		$this->assertSame( [], ( new ConnectionStore() )->read() );

		$replay = $central->siteUnpair( $replayOf( $req ) );
		$this->assertFalse( $replay[ 'success' ] );
		$this->assertFalse( $replay[ 'reconnect_required' ] );
		$this->assertSame( 'request_replayed', $replay[ 'diagnostic_code' ] );
		$this->assertNotSame( [], ( new ConnectionStore() )->read() );

		$kept = \get_option( SeenNonceStore::OPTION_KEY )[ \hash( 'sha256', \str_repeat( 'ab', 16 ) ) ];
		// kept beyond the last moment a request dated a full window ahead could still be accepted
		$this->assertGreaterThan( \time() + 2*CentralController::SIGNED_REQUEST_WINDOW, $kept[ 'expires_at' ] );
	}

	public function test_a_request_from_outside_the_window_is_refused_without_asking_to_reconnect() :void {
		\Brain\Monkey\Functions\when( 'rest_url' )->justReturn( 'https://shield.test/wp-json/' );
		$central = new CentralController();
		$secret = ( new ConnectionStore() )->create( 'site-uuid' )[ 'connection_material' ][ 'shared_secret' ];
		$window = CentralController::SIGNED_REQUEST_WINDOW;

		foreach ( [ \time() - $window - 60, \time() + $window + 60 ] as $timestamp ) {
			$response = $central->siteUnpair( new SignedRequest( $this->signedCentralRequest( 'site/unpair', [ 'site_uuid' => 'site-uuid' ], $secret, $timestamp ) ) );
			$this->assertSame( 'request_out_of_time', $response[ 'diagnostic_code' ] );
			$this->assertFalse( $response[ 'reconnect_required' ] );
			$this->assertNotSame( [], ( new ConnectionStore() )->read() );
		}

		foreach ( [ \time() - $window + 60, \time() + $window - 60 ] as $timestamp ) {
			$secret = ( new ConnectionStore() )->create( 'site-uuid' )[ 'connection_material' ][ 'shared_secret' ];
			$this->assertTrue( $central->siteUnpair( new SignedRequest( $this->signedCentralRequest( 'site/unpair', [ 'site_uuid' => 'site-uuid' ], $secret, $timestamp ) ) )[ 'success' ] );
		}
	}

	public function test_a_wrong_or_missing_signature_asks_to_reconnect_and_spends_no_nonce() :void {
		\Brain\Monkey\Functions\when( 'rest_url' )->justReturn( 'https://shield.test/wp-json/' );
		$central = new CentralController();
		( new ConnectionStore() )->create( 'site-uuid' );
		$unsigned = new \WP_REST_Request( 'POST', '/shield/v1/shield-central/sync/collect', [ 'site_uuid' => 'site-uuid' ] );

		foreach ( [ $this->signedCentralRequest( 'sync/collect', [ 'site_uuid' => 'site-uuid' ], 'wrong' ), $unsigned ] as $req ) {
			$response = $central->syncCollect( new SignedRequest( $req ) );
			$this->assertSame( 'invalid_signature', $response[ 'diagnostic_code' ] );
			$this->assertTrue( $response[ 'reconnect_required' ] );
		}
		$this->assertSame( [], \get_option( SeenNonceStore::OPTION_KEY, [] ) );
	}

	public function test_plugin_disabled_and_force_off_cannot_be_overridden_by_opt_in() :void {
		$state = (object)[ 'enabled' => false ];
		$request = (object)[ 'is_force_off' => false ];
		UnitTestControllerFactory::install( null, null, (object)[
			'comps'    => (object)[ 'opts_lookup' => new class( $state ) {
				private object $state;
				public function __construct( object $state ) {
					$this->state = $state;
				}
				public function isPluginEnabled() :bool {
					return $this->state->enabled;
				}
			} ],
			'this_req' => $request,
		] );
		$central = new CentralController();
		$this->assertFalse( $central->isEnabled() );
		$state->enabled = true;
		$request->is_force_off = true;
		$this->assertFalse( $central->isEnabled() );
		$request->is_force_off = false;
		$this->assertTrue( $central->isEnabled() );
	}
}
