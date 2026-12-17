<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ShieldNetApi\Reputation;

use FernleafSystems\Wordpress\Plugin\Shield\ShieldNetApi\Reputation\GetIPInfo;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class GetIPLookupsTest extends BaseUnitTest {

	public function test_info_lookup_returns_success_response() :void {
		$response = [
			'error_code' => 0,
			'rdns'       => [
				'hostname' => 'example.test',
			],
		];

		$this->assertSame( $response, $this->apiWithResponse( $response )->retrieve() );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalidResponseProvider' )]
	public function test_info_lookup_returns_empty_for_unsuccessful_response( ?array $response ) :void {
		$this->assertSame( [], $this->apiWithResponse( $response )->retrieve() );
	}

	public static function invalidResponseProvider() :array {
		return [
			'failed request'       => [ null ],
			'missing error_code'   => [ [ 'rdns' => [] ] ],
			'non-zero error_code'  => [ [ 'error_code' => 5, 'message' => 'bad' ] ],
			'string error_code'    => [ [ 'error_code' => '0', 'rdns' => [] ] ],
		];
	}

	private function apiWithResponse( ?array $response ) :GetIPInfo {
		return new class( $response ) extends GetIPInfo {
			private ?array $response;

			public function __construct( ?array $response ) {
				$this->response = $response;
			}

			protected function sendReq() :?array {
				return $this->response;
			}
		};
	}
}
