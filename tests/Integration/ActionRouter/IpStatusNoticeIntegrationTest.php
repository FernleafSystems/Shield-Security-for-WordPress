<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\DismissAdminNotice;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\PluginNotices\IpStatus;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter\Support\PluginAdminRouteRenderAssertions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;

/**
 * No restrictions apply to a request from a private or local address. The person making it is told so, until they
 * dismiss it for themselves.
 */
class IpStatusNoticeIntegrationTest extends ShieldIntegrationTestCase {

	use PluginAdminRouteRenderAssertions;

	private string $ipBefore = '';

	private bool $isPublicBefore = false;

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'ips' );
		$this->requireDb( 'ip_rules' );
		$req = $this->requireController()->this_req;
		$this->ipBefore = (string)$req->ip;
		$this->isPublicBefore = (bool)$req->ip_is_public;
		// A user of this test's own: what one test's user dismissed must not carry to the next.
		$this->loginAsSecurityAdmin( [ 'role' => 'administrator' ] );
	}

	public function tear_down() {
		$this->requestComesFrom( $this->ipBefore, $this->isPublicBefore );
		parent::tear_down();
	}

	public function test_a_private_address_is_reported_until_the_user_dismisses_it() :void {
		$this->requestComesFrom( '192.168.1.20', false );

		$notice = ( new IpStatus() )->check();
		$this->assertSame( IpStatus::ID_NOT_PUBLIC, $notice[ 'id' ] ?? null );
		$this->assertTrue( $notice[ 'can_dismiss' ] );

		$dismissed = $this->processActionPayloadWithAdminBypass( DismissAdminNotice::SLUG, [ 'notice_id' => IpStatus::ID_NOT_PUBLIC ] );
		$this->assertTrue( $dismissed[ 'success' ] ?? false );
		$this->assertNull( ( new IpStatus() )->check() );

		// Dismissing is each person's own choice: the next admin is still told.
		$this->loginAsSecurityAdmin( [ 'role' => 'administrator' ] );
		$this->assertSame( IpStatus::ID_NOT_PUBLIC, ( new IpStatus() )->check()[ 'id' ] ?? null );
	}

	public function test_a_public_address_is_not_reported() :void {
		$this->requestComesFrom( '203.0.113.60', true );

		$this->assertNull( ( new IpStatus() )->check() );
	}

	/**
	 * An auto-blocked address with a high reputation is let in, as request handling decides it, so it isn't reported
	 * as blocked: it's reported as let in. Without the high reputation, it's blocked.
	 */
	public function test_an_auto_blocked_address_let_in_by_its_high_reputation_is_reported_as_let_in() :void {
		$this->requireDb( 'bot_signals' );
		$snapshot = $this->snapshotSelectedOptions( [ 'antibot_high_reputation_minimum' ] );
		$this->requireController()->opts->optSet( 'antibot_high_reputation_minimum', 200 );
		Transient::Delete( 'shield-bot-scoring-logic' );
		try {
			$now = Services::Request()->ts();
			TestDataFactory::insertAutoBlock( '198.51.100.81' );
			TestDataFactory::insertBotSignal( '198.51.100.81', [
				'auth_at'   => $now - 60,
				'altcha_at' => $now - 45,
				'notbot_at' => $now - 30,
			] );
			$this->requestComesFrom( '198.51.100.81', true );
			$this->assertSame( IpStatus::ID_HIGH_REPUTATION, ( new IpStatus() )->check()[ 'id' ] ?? null );

			TestDataFactory::insertAutoBlock( '198.51.100.82' );
			$this->requestComesFrom( '198.51.100.82', true );
			$this->assertSame( 'self_ip_blocked', ( new IpStatus() )->check()[ 'id' ] ?? null );
		}
		finally {
			Transient::Delete( 'shield-bot-scoring-logic' );
			$this->restoreSelectedOptions( $snapshot );
		}
	}

	private function requestComesFrom( string $ip, bool $isPublic ) :void {
		$this->resetIpCaches();
		$req = $this->requireController()->this_req;
		$req->ip = $ip;
		$req->ip_is_public = $isPublic;
		// The request's own signals are kept for its address: a new address hasn't any yet.
		unset( $req->botsignal_record );
	}
}
