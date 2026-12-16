<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules {
	if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
		function shield_security_get_plugin() {
			return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
		}
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\IPs\Lib\CrowdSec {

	use Brain\Monkey\Functions;
	use CrowdSec\CapiClient\ClientException;
	use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Modules\ConfigurationVO;
	use FernleafSystems\Wordpress\Plugin\Shield\DBs\CrowdSecSignals\Ops\Record as SignalRecord;
	use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\CrowdSecConstants;
	use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\CrowdSecController;
	use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Signals\EventsToSignals;
	use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Signals\PushSignalsToCS;
	use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\PluginPathsTrait;
	use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
	use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
		InvokesNonPublicMethods,
		MaintenanceFsService,
		PluginControllerInstaller,
		PluginStore,
		ServicesState,
		UnitTestControllerFactory,
		UnitTestGeneral,
		UnitTestRequest
	};

	/**
	 * Runs the CrowdSec CAPI client through Shield's own wiring, so a library upgrade is checked against what
	 * Shield really sends and keeps: the Watcher that CrowdSecController builds, Capi\Storage, the WordPress HTTP
	 * adapter (Capi\RequestHandler) and the signals that PushSignalsToCS builds. Only wp_remote_request() is
	 * replaced, by a fake CAPI server. CapiClientContractTest covers the client on its own.
	 */
	class CapiShieldContractTest extends BaseUnitTest {

		use InvokesNonPublicMethods;
		use PluginPathsTrait;

		public const PLUGIN_VERSION = '1.2.3';

		private const IP = '198.51.100.10';

		private const INSTALLATION_ID = '0f8e7d6c-5b4a-4c3d-9e2f-1a0b9c8d7e6f';

		/**
		 * Existing sites registered with this prefix; if it changed, the client would register every site again.
		 */
		private const MACHINE_ID_PREFIX = '0f8e7d6c5b4a4c3d';

		private const DECISION_STREAM = '{"new":[{"scenario":"crowdsecurity/http-bf-wordpress_bf","scope":"ip","decisions":[{"duration":"95h59m","value":"192.0.2.1"}]}],"deleted":[{"scope":"ip","decisions":["192.0.2.2"]}]}';

		private array $servicesSnapshot;

		private CapiShieldFakeServer $capi;

		private CrowdSecController $crowdSec;

		/**
		 * @var string[]
		 */
		private array $configuredScenarios;

		protected function setUp() :void {
			parent::setUp();
			Functions\when( '__' )->returnArg();
			Functions\when( 'trailingslashit' )->alias( static fn( string $path ) :string => \rtrim( $path, '/\\' ).'/' );
			Functions\when( 'path_join' )->alias(
				static fn( string $base, string $path ) :string => \rtrim( $base, '/\\' ).'/'.\ltrim( $path, '/\\' )
			);
			Functions\when( 'wp_parse_url' )->alias( static fn( string $url, int $component = -1 ) => \parse_url( $url, $component ) );
			Functions\when( 'rawurlencode_deep' )->alias( static fn( $value ) => \is_array( $value ) ? \array_map( 'rawurlencode', $value ) : \rawurlencode( (string)$value ) );
			Functions\when( 'add_query_arg' )->alias(
				static fn( array $params, string $url ) :string => empty( $params ) ? $url : $url.'?'.\http_build_query( $params )
			);
			Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => \json_encode( $data ) );
			Functions\when( 'is_wp_error' )->alias( static fn( $thing ) :bool => $thing instanceof \WP_Error );
			$this->capi = new CapiShieldFakeServer();
			Functions\when( 'wp_remote_request' )->alias( fn( string $url, array $args = [] ) => $this->capi->handle( $url, $args ) );

			$this->servicesSnapshot = ServicesState::snapshot();
			$wpGeneral = new CapiShieldWpGeneral();
			ServicesState::installItems( [
				'service_request'   => new UnitTestRequest( [], self::IP ),
				'service_wpgeneral' => $wpGeneral,
				'service_wpfs'      => new MaintenanceFsService(),
			] );

			$configSpec = $this->decodePluginJsonFile( 'plugin.json', 'Plugin configuration' )[ 'config_spec' ];
			$this->configuredScenarios = $configSpec[ 'defs' ][ 'crowdsec' ][ 'scenarios' ][ 'free' ];

			$controller = UnitTestControllerFactory::install( null, null, (object)[
				'cfg'          => new class( ( new ConfigurationVO() )->applyFromArray( $configSpec ) ) {

					public array $properties = [
						'slug_parent' => 'icwp',
						'slug_plugin' => 'wpsf',
					];

					public ConfigurationVO $configuration;

					public function __construct( ConfigurationVO $configuration ) {
						$this->configuration = $configuration;
					}

					public function version() :string {
						return CapiShieldContractTest::PLUGIN_VERSION;
					}
				},
				'labels'       => (object)[
					'Name' => 'Shield Security',
				],
				'is_mode_live' => false,
				'root_file'    => __FILE__,
				'opts'         => new CapiShieldOptions(),
				'comps'        => (object)[
					'license' => new CapiShieldFreeLicense(),
				],
			] );
			$this->crowdSec = new CrowdSecController();
			$controller->comps->crowdsec = $this->crowdSec;

			// The site ID that InstallationID stores on first use; CrowdSecController builds the machine ID prefix from it.
			$wpGeneral->updateOption( $controller->prefix( 'shield_site_id', '_' ), [
				'example.com' => [
					'id'         => self::INSTALLATION_ID,
					'ts'         => 1700000000,
					'install_at' => 1700000000,
				],
			] );
		}

		protected function tearDown() :void {
			PluginControllerInstaller::reset();
			ServicesState::restore( $this->servicesSnapshot );
			parent::tearDown();
		}

		public function test_new_site_registers_signs_in_and_keeps_its_session_in_shield_storage() :void {
			$this->capi
				->respond( '/v3/watchers', 200, '{"message":"OK"}' )
				->respond( '/v3/watchers/login', 200, '{"code":200,"token":"token-1"}' )
				->respond( '/v3/metrics', 200, '{}' )
				->respond( '/v3/decisions/stream', 200, self::DECISION_STREAM )
				->respond( '/v3/decisions/stream', 200, '{"new":[],"deleted":[]}' );

			$this->assertSame(
				\json_decode( self::DECISION_STREAM, true ),
				$this->crowdSec->getCApiWatcher()->getStreamDecisions()
			);

			$register = $this->capi->requestsTo( '/v3/watchers' )[ 0 ];
			$machineID = $register[ 'body' ][ 'machine_id' ];
			$password = $register[ 'body' ][ 'password' ];
			$this->assertStringStartsWith( self::MACHINE_ID_PREFIX, $machineID );
			$this->assertNotSame( '', $password );

			$login = $this->capi->requestsTo( '/v3/watchers/login' )[ 0 ][ 'body' ];
			$this->assertSame( $machineID, $login[ 'machine_id' ] );
			$this->assertSame( $password, $login[ 'password' ] );
			$this->assertSame( $this->configuredScenarios, $login[ 'scenarios' ] );

			$auth = $this->crowdSec->getCApiStore()->getAuth();
			$this->assertSame( $machineID, $auth[ 'machine_id' ] );
			$this->assertSame( $password, $auth[ 'password' ] );
			$this->assertSame( 'token-1', $auth[ 'auth_token' ] );

			// Each cron run builds a new Watcher from storage, which must reuse the session rather than sign in again.
			$this->crowdSec->getCApiWatcher()->getStreamDecisions();

			$this->assertSame( [
				'POST /v3/watchers',
				'POST /v3/watchers/login',
				'GET /v3/decisions/stream',
				'GET /v3/decisions/stream',
			], $this->capi->callsExcept( '/v3/metrics' ) );
			foreach ( $this->capi->requestsTo( '/v3/decisions/stream' ) as $request ) {
				$this->assertSame( 'Bearer token-1', $request[ 'headers' ][ 'Authorization' ] );
			}
			foreach ( $this->capi->requests as $request ) {
				$this->assertStringStartsWith( 'https://api.dev.crowdsec.net/v3/', $request[ 'url' ] );
				if ( $request[ 'method' ] === 'POST' ) {
					$this->assertSame( 'application/json', $request[ 'headers' ][ 'Content-Type' ] );
				}
				$this->assertSame( 'ShieldSecurity/v'.self::PLUGIN_VERSION, $request[ 'headers' ][ 'User-Agent' ] );
				$this->assertSame( 'ShieldSecurity/v'.self::PLUGIN_VERSION, $request[ 'user-agent' ] );
			}
		}

		public function test_live_site_talks_to_the_production_capi() :void {
			PluginStore::$plugin->getController()->is_mode_live = true;

			$this->signIn( 'token-1' );
			$this->capi->respond( '/v3/decisions/stream', 200, '{"new":[],"deleted":[]}' );
			$this->crowdSec->getCApiWatcher()->getStreamDecisions();

			$this->assertCount( 1, $this->capi->requests );
			$this->assertSame( 'https://api.crowdsec.net/v3/decisions/stream', $this->capi->requests[ 0 ][ 'url' ] );
		}

		public function test_rejected_token_signs_in_again_and_retries_the_request() :void {
			$this->signIn( 'token-1' );
			$this->capi
				->respond( '/v3/decisions/stream', 401, '{"message":"token expired"}' )
				->respond( '/v3/watchers/login', 200, '{"code":200,"token":"token-2"}' )
				->respond( '/v3/metrics', 200, '{}' )
				->respond( '/v3/decisions/stream', 200, '{"new":[],"deleted":[]}' );

			$this->assertSame( [ 'new' => [], 'deleted' => [] ], $this->crowdSec->getCApiWatcher()->getStreamDecisions() );

			$this->assertSame( [ 'Bearer token-1', 'Bearer token-2' ], \array_map(
				static fn( array $request ) :string => $request[ 'headers' ][ 'Authorization' ],
				$this->capi->requestsTo( '/v3/decisions/stream' )
			) );
			$this->assertSame( 'token-2', $this->crowdSec->getCApiStore()->getAuth()[ 'auth_token' ] );
		}

		/**
		 * PushSignalsToCS and Enroll catch only CrowdSec\CapiClient\ClientException.
		 */
		public function test_wordpress_http_failure_reaches_shield_as_the_exception_it_catches() :void {
			$this->signIn( 'token-1' );
			$this->capi->fail( '/v3/decisions/stream', new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) );

			try {
				$this->crowdSec->getCApiWatcher()->getStreamDecisions();
				$this->fail( 'Expected CrowdSec CAPI client exception.' );
			}
			catch ( ClientException $e ) {
				$this->assertStringContainsString( 'cURL error 28: timed out', $e->getMessage() );
				$this->assertCount( 1, $this->capi->requestsTo( '/v3/decisions/stream' ) );
			}
		}

		public function test_every_shield_signal_scenario_builds_and_pushes_a_valid_capi_signal() :void {
			$this->signIn( 'token-1' );
			$machineID = $this->crowdSec->getCApiStore()->getAuth()[ 'machine_id' ];
			$watcher = $this->crowdSec->getCApiWatcher();
			$crowdSec = $this->createPartialMock( CrowdSecController::class, [ 'getCApiWatcher' ] );
			$crowdSec->expects( $this->never() )->method( 'getCApiWatcher' );
			PluginStore::$plugin->getController()->comps->crowdsec = $crowdSec;

			$pusher = new PushSignalsToCS();
			$signals = [];
			foreach ( $this->shieldSignalScenarios() as $i => $scenario ) {
				$record = ( new SignalRecord() )->applyFromArray( [
					'id'         => $i + 1,
					'scenario'   => $scenario,
					'scope'      => CrowdSecConstants::SCOPE_IP,
					'value'      => self::IP,
					'milli_at'   => '123',
					'created_at' => 1767323045,
				] );
				$record->meta = [
					'context' => [
						'method' => 'POST',
						'status' => 403,
					],
				];

				$signal = $this->invokeNonPublicMethod( $pusher, 'convertRecordsToSignal', [ $record, $watcher ] );

				$this->assertSame( 'shield/'.$scenario, $signal[ 'scenario' ] );
				$this->assertSame( $machineID, $signal[ 'machine_id' ] );
				$this->assertSame( '2026-01-02T03:04:05.123000Z', $signal[ 'created_at' ] );
				$this->assertSame( $signal[ 'created_at' ], $signal[ 'start_at' ] );
				$this->assertSame( $signal[ 'created_at' ], $signal[ 'stop_at' ] );
				$this->assertSame( [
					'scope' => CrowdSecConstants::SCOPE_IP,
					'value' => self::IP,
				], $signal[ 'source' ] );
				$this->assertSame( [
					[ 'key' => 'method', 'value' => 'POST' ],
					[ 'key' => 'status', 'value' => '403' ],
				], $signal[ 'context' ] );
				$this->assertSame( 'shield/'.$scenario, $signal[ 'decisions' ][ 0 ][ 'scenario' ] );
				$this->assertSame( self::IP, $signal[ 'decisions' ][ 0 ][ 'value' ] );
				$signals[] = $signal;
			}

			$this->capi->respond( '/v3/signals', 200, '{"message":"OK"}' );
			$watcher->pushSignals( $signals );

			$pushes = $this->capi->requestsTo( '/v3/signals' );
			$this->assertCount( 1, $pushes );
			$this->assertSame( 'POST', $pushes[ 0 ][ 'method' ] );
			$this->assertSame( 'Bearer token-1', $pushes[ 0 ][ 'headers' ][ 'Authorization' ] );
			$this->assertStringStartsWith( '[', $pushes[ 0 ][ 'raw_body' ], 'CAPI expects a JSON list of signals.' );
			$this->assertSame( $signals, $pushes[ 0 ][ 'body' ] );
		}

		public function test_signal_stored_with_six_fractional_digits_keeps_its_second() :void {
			$this->signIn( 'token-1' );
			$record = ( new SignalRecord() )->applyFromArray( [
				'id'         => 1,
				'scenario'   => $this->shieldSignalScenarios()[ 0 ],
				'scope'      => CrowdSecConstants::SCOPE_IP,
				'value'      => self::IP,
				'milli_at'   => 123456,
				'created_at' => 1767323045,
			] );
			$record->meta = [ 'context' => [] ];

			$watcher = $this->crowdSec->getCApiWatcher();
			$signal = $this->invokeNonPublicMethod( new PushSignalsToCS(), 'convertRecordsToSignal', [ $record, $watcher ] );

			$this->assertMatchesRegularExpression( '/^2026-01-02T03:04:05\.\d{6}Z$/', $signal[ 'created_at' ] );
		}

		/**
		 * @return string[]
		 */
		private function shieldSignalScenarios() :array {
			$listener = ( new \ReflectionClass( EventsToSignals::class ) )->newInstanceWithoutConstructor();
			$scenarios = \array_column( $this->invokeNonPublicMethod( $listener, 'getEventToSignalMap' ), 'scenario' );
			// EventsToSignals::onShutdown() adds this one for requests that fail the silentCAPTCHA check.
			$scenarios[] = 'notbotfail';
			return \array_values( \array_unique( $scenarios ) );
		}

		private function signIn( string $token ) :void {
			$this->capi
				->respond( '/v3/watchers', 200, '{"message":"OK"}' )
				->respond( '/v3/watchers/login', 200, \json_encode( [ 'code' => 200, 'token' => $token ] ) )
				->respond( '/v3/metrics', 200, '{}' )
				->respond( '/v3/decisions/stream', 200, '{"new":[],"deleted":[]}' );
			$this->crowdSec->getCApiWatcher()->getStreamDecisions();
			$this->capi->requests = [];
		}
	}

	/**
	 * Stands in for CAPI behind wp_remote_request(): answers each path from its own queue and records the requests.
	 */
	class CapiShieldFakeServer {

		/**
		 * @var array<int, array{method:string, url:string, path:string, headers:array, user-agent:string, raw_body:string, body:mixed}>
		 */
		public array $requests = [];

		/**
		 * @var array<string, array<int, array|\WP_Error>>
		 */
		private array $responses = [];

		public function respond( string $path, int $status, string $body ) :self {
			$this->responses[ $path ][] = [
				'headers'       => [],
				'body'          => $body,
				'response'      => [
					'code'    => $status,
					'message' => '',
				],
				'http_response' => new \WP_HTTP_Requests_Response( $body, $status, [ 'content-type' => 'application/json' ] ),
			];
			return $this;
		}

		public function fail( string $path, \WP_Error $error ) :self {
			$this->responses[ $path ][] = $error;
			return $this;
		}

		/**
		 * @return array|\WP_Error
		 */
		public function handle( string $url, array $args ) {
			$path = (string)\parse_url( $url, \PHP_URL_PATH );
			$rawBody = (string)( $args[ 'body' ] ?? '' );
			$this->requests[] = [
				'method'     => $args[ 'method' ] ?? 'GET',
				'url'        => $url,
				'path'       => $path,
				'headers'    => $args[ 'headers' ] ?? [],
				'user-agent' => $args[ 'user-agent' ] ?? '',
				'raw_body'   => $rawBody,
				'body'       => \json_decode( $rawBody, true ),
			];
			if ( empty( $this->responses[ $path ] ) ) {
				throw new \LogicException( 'No fake CAPI response configured for '.$path );
			}
			return \array_shift( $this->responses[ $path ] );
		}

		public function requestsTo( string $path ) :array {
			return \array_values( \array_filter( $this->requests, static fn( array $request ) :bool => $request[ 'path' ] === $path ) );
		}

		/**
		 * @return string[]
		 */
		public function callsExcept( string $path ) :array {
			return \array_values( \array_map(
				static fn( array $request ) :string => $request[ 'method' ].' '.$request[ 'path' ],
				\array_filter( $this->requests, static fn( array $request ) :bool => $request[ 'path' ] !== $path )
			) );
		}
	}

	class CapiShieldWpGeneral extends UnitTestGeneral {

		private array $options = [];

		public function getOption( $sKey, $mDefault = false, $bIgnoreWPMS = false ) {
			return $this->options[ $sKey ] ?? $mDefault;
		}

		public function updateOption( $sKey, $sValue, $ignoreWPMS = false ) {
			$this->options[ $sKey ] = $sValue;
			return true;
		}
	}

	class CapiShieldOptions {

		private array $values = [];

		public function optGet( string $key ) {
			return $this->values[ $key ] ?? [];
		}

		public function optSet( string $key, $value ) :self {
			$this->values[ $key ] = $value;
			return $this;
		}

		public function store() :void {
		}
	}

	class CapiShieldFreeLicense {

		public function hasValidWorkingLicense() :bool {
			return false;
		}

		public function getLicense() :object {
			return (object)[
				'crowdsec' => [],
			];
		}
	}
}
