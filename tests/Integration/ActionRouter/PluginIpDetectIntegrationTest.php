<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionProcessor;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginIpDetect;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ServicesState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Support\CurrentRequestFixture;
use FernleafSystems\Wordpress\Services\Core\Request;
use FernleafSystems\Wordpress\Services\Utilities\IpUtils;
use FernleafSystems\Wordpress\Services\Utilities\Net\RequestIpDetect;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;
use FernleafSystems\Wordpress\Services\Utilities\ServiceProviders;

class PluginIpDetectIntegrationTest extends ShieldIntegrationTestCase {

	use CurrentRequestFixture;

	private const AUTO = 'AUTO_DETECT_IP';
	private const CF = 'HTTP_CF_CONNECTING_IP';
	private const XFF = 'HTTP_X_FORWARDED_FOR';
	private const VISITOR = '81.2.69.143';

	public static function observations() :array {
		$local = [ 'REMOTE_ADDR' => '10.0.0.1' ];
		$direct = [ 'REMOTE_ADDR' => self::VISITOR ];
		$both = [ self::CF => self::VISITOR, self::XFF => self::VISITOR ];
		return [
			'direct automatic' => [ $direct, self::AUTO, self::VISITOR, 'REMOTE_ADDR' ],
			'visible Cloudflare edge' => [ [ 'REMOTE_ADDR' => '173.245.48.1' ] + $both, self::AUTO, self::VISITOR, self::CF ],
			'working saved source' => [ $local + $both, self::XFF, self::VISITOR, self::XFF ],
			'working fallback' => [ $local + [ self::XFF => self::VISITOR ], self::CF, self::VISITOR, self::XFF ],
			'equivalent IPv6' => [ [ 'REMOTE_ADDR' => '2001:4860:4801::42' ], self::AUTO, '2001:4860:4801:0:0:0:0:42', 'REMOTE_ADDR' ],
			'wrong saved source' => [ $local + [ self::CF => '8.8.4.4', self::XFF => self::VISITOR ], self::CF, self::VISITOR, null, self::XFF ],
			'local proxy' => [ $local + $both, self::AUTO, self::VISITOR, self::CF, self::CF ],
			'later entry only' => [ $local + [ self::XFF => '8.8.4.4, '.self::VISITOR ], self::AUTO, self::VISITOR, null ],
			'family mismatch' => [ $direct, 'REMOTE_ADDR', '2001:4860:4801::42', null ],
			'private address' => [ $local, self::AUTO, '10.0.0.1', null ],
			'range' => [ $direct, self::AUTO, self::VISITOR.'/32', null ],
			'missing' => [ $direct, self::AUTO, '', null ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'observations' )]
	public function test_check_only_saves_a_confirmed_change(
		array $server, string $current, string $ip, ?string $confirmed, ?string $recommendation = null
	) :void {
		$this->loginAsAdministrator();
		$con = $this->requireController();
		$options = $this->snapshotSelectedOptions( [ 'visitor_address_source', 'ipdetect_at' ] );
		$snapshot = $this->snapshotCurrentRequestState();
		try {
			$attempt = -\time();
			$con->opts->optSet( 'visitor_address_source', $current )->optSet( 'ipdetect_at', $attempt );
			Transient::Set( 'my_server_ips', [ 'check_at' => \time(), 'ips' => [] ], HOUR_IN_SECONDS );
			Transient::Set( 'apto_provider_ips', [
				'services' => [ 'cloudflare' => [ 'name' => 'Cloudflare', 'ips' => [ 4 => [ '173.245.48.0/20' ] ] ] ],
				'crawlers' => [ 'google' => [ 'name' => 'Google' ] ],
			], HOUR_IN_SECONDS );
			$request = new Request();
			$request->server = $server;
			$request->getIpDetector()->setPreferredSource( $current === self::AUTO ? '' : $current );
			ServicesState::mergeItems( [
				'service_request'          => $request,
				'service_ip'               => new IpUtils(),
				'service_serviceproviders' => new ServiceProviders(),
			] );
			$con->this_req = null;
			$payload = ( new ActionProcessor() )->processAction( PluginIpDetect::class, [ 'ip' => $ip ] )->payload();

			// An older loaded Services copy can confirm the current address but cannot recommend a change.
			if ( !\method_exists( RequestIpDetect::class, 'selectRequestIP' ) ) {
				$recommendation = null;
			}
			$source = $recommendation ?? $confirmed;
			$this->assertSame( $source !== null, $payload[ 'success' ] );
			$this->assertSame( $source, $payload[ 'ip_source' ] );
			$this->assertSame( $recommendation ?? $current, $con->opts->optGet( 'visitor_address_source' ) );
			if ( $source === null ) {
				$this->assertSame( $attempt, $con->opts->optGet( 'ipdetect_at' ) );
			}
			else {
				$this->assertGreaterThanOrEqual( -$attempt, $con->opts->optGet( 'ipdetect_at' ) );
			}
		}
		finally {
			$this->restoreCurrentRequestState( $snapshot );
			$this->restoreSelectedOptions( $options, false );
		}
	}
}
