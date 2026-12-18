<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Request;

use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ServicesState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Core\Request;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;

class ServerPublicIPsIntegrationTest extends ShieldIntegrationTestCase {

	private const PRIMARY = 'https://api.orlesecurity.com/api/apto-wphashes/v1/util/ip/identify';
	private const IPV4 = 'https://api-ip4.orlesecurity.com/ip';
	private const V6 = '2606:4700:4700::1111';

	public static function lookups() :array {
		$v4 = self::response( '1.1.1.1' );
		$v6 = self::response( self::V6 );
		return [
			'IPv4 skips the second lookup' => [ $v4, null, '1.1.1.1', [ '1.1.1.1' ] ],
			'dual stack keeps both addresses' => [ $v6, $v4, '10.0.0.1', [ self::V6, '1.1.1.1' ] ],
			'transport failure retains IPv6' => [ $v6, false, '', [ self::V6 ] ],
			'malformed primary keeps public server address' => [ [ 'response' => [ 'code' => 200 ], 'body' => '{' ], null, '8.8.8.8', [ '8.8.8.8' ] ],
		];
	}

	private static function response( string $ip ) :array {
		return [
			'response' => [ 'code' => 200 ],
			'body'     => \json_encode( [
				'ip'         => [ 'ip' => $ip, 'version' => \strpos( $ip, ':' ) === false ? '4' : '6' ],
				'error_code' => 0,
			] ),
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'lookups' )]
	public function test_server_ip_discovery_uses_wordpress_and_caches_the_result( $first, $second, string $local, array $expected ) :void {
		$service = clone Services::IP();
		$snapshot = ServicesState::snapshot();
		$previous = Transient::Get( 'my_server_ips' );
		$request = $this->createPartialMock( Request::class, [ 'getServerAddress', 'ts' ] );
		$request->method( 'getServerAddress' )->willReturn( $local );
		$request->method( 'ts' )->willReturn( \time() );
		$urls = [];
		$intercept = static function ( $pre, $args, $url ) use ( &$urls, $first, $second ) {
			$urls[] = $url;
			$result = $url === self::PRIMARY ? $first : $second;
			return \is_array( $result ) ? $result : new \WP_Error( 'unreachable' );
		};

		\add_filter( 'pre_http_request', $intercept, PHP_INT_MAX, 3 );
		try {
			ServicesState::mergeItems( [ 'service_request' => $request ] );
			$this->assertSame( $expected, $service->getServerPublicIPs( true ) );
			$this->assertSame( $expected, $service->getServerPublicIPs() );
			$this->assertSame( $expected, Transient::Get( 'my_server_ips' )[ 'ips' ] );
			$this->assertSame( $second === null ? [ self::PRIMARY ] : [ self::PRIMARY, self::IPV4 ], $urls );
		}
		finally {
			\remove_filter( 'pre_http_request', $intercept, PHP_INT_MAX );
			ServicesState::restore( $snapshot );
			if ( $previous === false || $previous === null ) {
				Transient::Delete( 'my_server_ips' );
			}
			else {
				Transient::Set( 'my_server_ips', $previous, MONTH_IN_SECONDS );
			}
		}
	}
}
