<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Request;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionProcessor;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\LicenseScheduleCheck;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\ModCon;
use FernleafSystems\Wordpress\Plugin\Shield\Rest\v1\Route\LicenseCheck;
use FernleafSystems\Wordpress\Plugin\Shield\Rest\v1\Route\LicenseStatus;
use FernleafSystems\Wordpress\Plugin\Shield\Rules\Build\Core\BotTrackFakeWebCrawler;
use FernleafSystems\Wordpress\Plugin\Shield\Rules\Conditions\IsBotOfType;
use FernleafSystems\Wordpress\Plugin\Shield\Rules\Conditions\RequestBypassesAllRestrictions;
use FernleafSystems\Wordpress\Plugin\Shield\Rules\Processors\ProcessConditions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ServicesState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Support\CurrentRequestFixture;
use FernleafSystems\Wordpress\Services\Core\Request;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\IpUtils;
use FernleafSystems\Wordpress\Services\Utilities\ServiceProviders;

class VisitorIdentityIntegrationTest extends ShieldIntegrationTestCase {

	use CurrentRequestFixture;

	private array $snapshot;

	private string $hook;

	public function set_up() {
		parent::set_up();
		$this->snapshot = $this->snapshotCurrentRequestState();
		$this->hook = $this->requireController()->prefix( 'adhoc_cron_license_check' );
		\wp_clear_scheduled_hook( $this->hook );
		\wp_set_current_user( 0 );
		$ip = $this->createPartialMock( IpUtils::class, [ 'getServerPublicIPs' ] );
		$ip->method( 'getServerPublicIPs' )->willReturn( [] );
		ServicesState::mergeItems( [
			'service_ip'               => $ip,
			'service_serviceproviders' => new class extends ServiceProviders {
				public function getProviders() :array {
					return [
						'services' => [
							'shield' => [ 'name' => 'Shield', 'ips' => [ 4 => [ '8.8.8.8' ] ] ],
						],
						'crawlers' => [
							'google' => [ 'name' => 'Google', 'type' => [ 'search' ], 'agents' => [ 'Googlebot' ], 'ips' => [ 6 => [ '2001:4860:4801::/48' ] ] ],
							'bing'   => [ 'name' => 'Bing', 'agents' => [ 'bingbot' ] ],
						],
					];
				}
			},
		] );
	}

	public function tear_down() {
		\wp_clear_scheduled_hook( $this->hook );
		$this->restoreCurrentRequestState( $this->snapshot );
		parent::tear_down();
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'visitorSources' )]
	public function test_plugin_boot_uses_the_selected_address_for_identity_and_permissions(
		string $source,
		array $server,
		string $expectedIp,
		string $expectedIdentity,
		bool $isPublic,
		bool $isLoopback
	) :void {
		$con = $this->requireController();
		$options = $this->snapshotSelectedOptions( [ 'visitor_address_source' ] );
		try {
			$con->opts->optSet( 'visitor_address_source', $source );
			$request = new Request();
			$request->server = $server;
			ServicesState::mergeItems( [ 'service_request' => $request ] );
			$con->this_req = null;
			( new ModCon() )->boot();

			$this->assertSame( $expectedIp, $con->this_req->ip );
			$this->assertSame( $expectedIp, $request->ip() );
			$this->assertSame( $expectedIdentity, $con->this_req->ip_id );
			$this->assertSame( $isPublic, $con->this_req->ip_is_public );
			$this->assertSame( $isLoopback, $con->this_req->is_server_loopback );
			$this->assertSame( $expectedIdentity, $request->getIpDetector()->getPublicRequestID() );
			$this->assertSame( $expectedIdentity === ServiceProviders::PROVIDER_SHIELD, $this->licencePermission() === true );
		}
		finally {
			$this->restoreSelectedOptions( $options, false );
		}
	}

	public static function visitorSources() :array {
		$proxy = [ 'REMOTE_ADDR' => '8.8.8.8', 'HTTP_X_FORWARDED_FOR' => '2001:4860:4801::10' ];
		return [
			'auto'      => [ 'AUTO_DETECT_IP', $proxy, '8.8.8.8', 'shield', true, false ],
			'remote'    => [ 'REMOTE_ADDR', $proxy, '8.8.8.8', 'shield', true, false ],
			'forwarded' => [ 'HTTP_X_FORWARDED_FOR', $proxy, '2001:4860:4801::10', 'google', true, false ],
			'loopback'  => [ 'REMOTE_ADDR', [ 'REMOTE_ADDR' => '127.0.0.1' ], '127.0.0.1', 'loopback', false, true ],
			'absent'    => [ 'AUTO_DETECT_IP', [], '', 'unknown', false, false ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'providerExemptionSources' )]
	public function test_provider_exemption_uses_the_detected_source( string $preferred, array $server, bool $manual, bool $bypass ) :void {
		$this->resetIpCaches();
		if ( $manual ) {
			TestDataFactory::insertBypass( '8.8.8.8' );
		}
		$request = new Request();
		$request->server = $server;
		$request->getIpDetector()->setPreferredSource( $preferred );
		ServicesState::mergeItems( [ 'service_request' => $request ] );
		$con = $this->requireController();
		$con->this_req = null;
		$current = $con->this_req;
		$current->request_subject_to_shield_restrictions = true;
		$current->is_site_lockdown_active = false;

		$this->assertSame( ServiceProviders::PROVIDER_SHIELD, $current->ip_id );
		$this->assertSame( $bypass, ( new RequestBypassesAllRestrictions() )->setThisRequest( $current )->run() );
	}

	public static function providerExemptionSources() :array {
		$forwarded = [ 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '8.8.8.8, 198.51.100.25' ];
		return [
			'direct provider' => [ '', [ 'REMOTE_ADDR' => '8.8.8.8' ], false, true ],
			'auto forwarded'  => [ '', $forwarded, false, false ],
			'fallback'        => [ 'REMOTE_ADDR', $forwarded, false, false ],
			'explicit header' => [ 'HTTP_X_FORWARDED_FOR', [ 'REMOTE_ADDR' => '198.51.100.25', 'HTTP_X_FORWARDED_FOR' => '8.8.8.8' ], false, false ],
			'manual bypass'   => [ '', $forwarded, true, true ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'forwardedCrawlerClaims' )]
	public function test_forwarded_crawler_claim_is_checked_without_a_global_bypass( string $ip, string $agent, bool $fake ) :void {
		$this->resetIpCaches();
		$request = $this->applyCurrentRequestState( [
			'REMOTE_ADDR'          => '127.0.0.1',
			'HTTP_X_FORWARDED_FOR' => $ip,
			'HTTP_USER_AGENT'      => $agent,
		] );
		$rule = ( new BotTrackFakeWebCrawler() )->build();
		$this->assertSame( $fake, ( new ProcessConditions( $rule->conditions ) )->setThisRequest( $request )->process() );
		$this->assertFalse( $request->request_bypasses_all_restrictions );
	}

	public static function forwardedCrawlerClaims() :array {
		return [
			'matching crawler'  => [ '2001:4860:4801::10', 'Googlebot/2.1', false ],
			'different crawler' => [ '2001:4860:4801::10', 'bingbot/2.0', true ],
			'unrelated service' => [ '8.8.8.8', 'Googlebot/2.1', true ],
		];
	}

	public function test_bot_type_uses_the_verified_request_identity() :void {
		$request = $this->applyCurrentRequestState( [ 'REMOTE_ADDR' => '2001:4860:4801::10' ] );
		$this->assertSame( 'google', $request->ip_id );
		$this->preventFurtherIpLookups();

		$condition = ( new IsBotOfType() )->setThisRequest( $request );
		$this->assertTrue( $condition->setParams( [ 'match_type' => 'search' ] )->run() );
		$this->assertFalse( $condition->setParams( [ 'match_type' => 'uptime' ] )->run() );
	}

	public function test_shield_identity_allows_the_licence_route_and_shortens_the_delay() :void {
		$request = $this->applyCurrentRequestState( [ 'REMOTE_ADDR' => '8.8.8.8' ] );
		$this->assertSame( ServiceProviders::PROVIDER_SHIELD, $request->ip_id );
		$this->preventFurtherIpLookups();
		$this->assertTrue( $this->licencePermission() );
		$statusPermission = ( new LicenseStatus() )->buildRouteDefs()[ 'permission_callback' ];
		$this->assertWPError( $statusPermission( new \WP_REST_Request( 'GET', '/shield/v1/license' ) ) );
		$this->assertScheduledDelay( 60 );
	}

	public function test_a_different_provider_cannot_use_the_shield_service_exception() :void {
		$request = $this->applyCurrentRequestState( [ 'REMOTE_ADDR' => '2001:4860:4801::10' ] );
		$this->assertSame( 'google', $request->ip_id );
		$this->assertWPError( $this->licencePermission() );
		$this->assertScheduledDelay( 300 );
	}

	public function test_a_stale_shield_identity_does_not_authorise_another_address() :void {
		$request = $this->applyCurrentRequestState( [ 'REMOTE_ADDR' => '8.8.8.8' ] );
		$request->ip = '127.0.0.1';
		$this->assertWPError( $this->licencePermission() );
		$this->assertScheduledDelay( 300 );
	}

	private function preventFurtherIpLookups() :void {
		$ip = $this->createPartialMock( IpUtils::class, [ 'getServerPublicIPs' ] );
		$ip->expects( $this->never() )->method( 'getServerPublicIPs' );
		ServicesState::mergeItems( [ 'service_ip' => $ip ] );
	}

	private function licencePermission() {
		$permission = ( new LicenseCheck() )->buildRouteDefs()[ 'permission_callback' ];
		return $permission( new \WP_REST_Request( 'POST', '/shield/v1/license' ) );
	}

	private function assertScheduledDelay( int $seconds ) :void {
		$start = Services::Request()->ts();
		( new ActionProcessor() )->processAction( LicenseScheduleCheck::class, [ 'delay' => '300' ] );
		$scheduled = \wp_next_scheduled( $this->hook );
		$this->assertGreaterThanOrEqual( $start + $seconds, $scheduled );
		$this->assertLessThanOrEqual( Services::Request()->ts() + $seconds, $scheduled );
	}
}
