<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Rest\ShieldCentral;

use FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support\SignedRequest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class SignedRequestTest extends BaseUnitTest {

	private const SITE_UUID = '8b2f3a1e-4c5d-4e6f-9a0b-1c2d3e4f5a6b';

	private const BODY = '{"site_uuid":"8b2f3a1e-4c5d-4e6f-9a0b-1c2d3e4f5a6b","request_id":"r-1"}';

	/**
	 * Central's own tests sign the same request and expect the same signature, so the two agree on the signed text.
	 */
	public function test_a_request_central_signed_matches_the_shared_test_vector() :void {
		$this->assertTrue( ( new SignedRequest( $this->request() ) )->isSignedWith( \hash( 'sha256', 'test-shared-secret' ) ) );
	}

	public function test_any_change_to_route_body_time_nonce_or_key_breaks_the_signature() :void {
		$key = \hash( 'sha256', 'test-shared-secret' );
		$changes = [
			'route' => fn( \WP_REST_Request $req ) => $this->request( '/shield/v1/shield-central/options/set' ),
			'body'  => function ( \WP_REST_Request $req ) {
				$req->set_body( \str_replace( 'r-1', 'r-2', self::BODY ) );
				return $req;
			},
			'time'  => function ( \WP_REST_Request $req ) {
				$req->set_header( SignedRequest::HEADER_TIMESTAMP, '1765450001' );
				return $req;
			},
			'nonce' => function ( \WP_REST_Request $req ) {
				$req->set_header( SignedRequest::HEADER_NONCE, 'f123456789abcdef0123456789abcdef' );
				return $req;
			},
		];
		foreach ( $changes as $what => $change ) {
			$this->assertFalse( ( new SignedRequest( $change( $this->request() ) ) )->isSignedWith( $key ), $what );
		}
		$this->assertFalse( ( new SignedRequest( $this->request() ) )->isSignedWith( \hash( 'sha256', 'other-secret' ) ) );
		$this->assertFalse( ( new SignedRequest( $this->request() ) )->isSignedWith( '' ) );
	}

	public function test_parameters_come_from_the_signed_body_only() :void {
		$req = new \WP_REST_Request( 'POST', '/shield/v1/shield-central/sync/collect', [ 'daily_totals_since' => '2026-01-01' ] );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( self::BODY );

		$signed = new SignedRequest( $req );

		$this->assertSame( self::SITE_UUID, $signed->siteUuid() );
		$this->assertNull( $signed->param( 'daily_totals_since' ) );
	}

	public function test_an_unsigned_request_says_so() :void {
		$this->assertTrue( ( new SignedRequest( $this->request() ) )->isSigned() );
		$this->assertFalse( ( new SignedRequest( new \WP_REST_Request( [ 'site_uuid' => self::SITE_UUID ] ) ) )->isSigned() );
	}

	private function request( string $route = '/shield/v1/shield-central/sync/collect' ) :\WP_REST_Request {
		$req = new \WP_REST_Request( 'POST', $route );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_header( 'X-Shield-Central-Timestamp', '1765450000' );
		$req->set_header( 'X-Shield-Central-Nonce', '0123456789abcdef0123456789abcdef' );
		$req->set_header( 'X-Shield-Central-Signature', '65b3a598d5ce3023b7d1ce439fc0ff1232c56b4e5bb6ae26d733c06a0cba9bc0' );
		$req->set_body( self::BODY );
		return $req;
	}
}
