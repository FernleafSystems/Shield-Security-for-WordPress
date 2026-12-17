<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\IPs;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\BotSignal\BotSignalRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IPs\IPRecords;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IsIpSeenOnSite;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Shield has seen an address when it holds a record of a request the address made: a signal of something it did, the
 * last access on one of its own IP rules, or the request log. Times copied from IP rules, a range's last access and a
 * record of the address alone aren't requests it made.
 */
class IsIpSeenOnSiteIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'ips' );
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'bot_signals' );
		$this->requireDb( 'req_logs' );
	}

	public function test_an_address_shield_has_no_record_of_is_unseen_and_asking_adds_no_record() :void {
		$this->assertFalse( $this->seen( '203.0.113.140' ) );

		$this->expectException( \Exception::class );
		( new IPRecords() )->loadIP( '203.0.113.140', false, false );
	}

	public function test_a_record_of_the_address_alone_is_not_a_request() :void {
		TestDataFactory::createIpRecord( '203.0.113.141' );
		$this->assertFalse( $this->seen( '203.0.113.141' ) );
	}

	public function test_legacy_upload_timestamp_is_not_a_request() :void {
		$signals = new BotSignalRecord();
		$signals->snsent_at = 1700000000;
		$this->assertFalse( $signals->hasActivity() );
	}

	public function test_a_signal_of_something_the_address_did_is_a_request() :void {
		TestDataFactory::insertBotSignal( '203.0.113.142', [ 'frontpage_at' => Services::Request()->ts() - 60 ] );
		$this->assertTrue( $this->seen( '203.0.113.142' ) );
	}

	/**
	 * Blocked, unblocked and whitelisted times come from IP rules, such as a blocked range the address sits in.
	 */
	public function test_times_copied_from_ip_rules_are_not_requests() :void {
		$ruled = new BotSignalRecord();
		$ruled->blocked_at = 1700000000;
		$ruled->unblocked_at = 1700000100;
		$ruled->bypass_at = 1700000200;

		$this->resetIpCaches();
		$this->assertFalse( ( new IsIpSeenOnSite() )->setIP( '203.0.113.143' )->setSignals( $ruled )->query() );
	}

	/**
	 * A rule's last access is recorded by a request the rule blocks or whitelists. CrowdSec's list and a manual block
	 * add rules with none.
	 */
	public function test_a_request_reaching_the_address_own_rule_is_seen() :void {
		$now = Services::Request()->ts();

		TestDataFactory::insertCrowdsecBlock( '198.51.100.144', [ 'last_access_at' => 0 ] );
		TestDataFactory::insertManualBlock( '198.51.100.145', [ 'last_access_at' => 0 ] );
		$this->assertFalse( $this->seen( '198.51.100.144' ) );
		$this->assertFalse( $this->seen( '198.51.100.145' ) );

		TestDataFactory::insertCrowdsecBlock( '198.51.100.146', [ 'last_access_at' => $now - 60 ] );
		TestDataFactory::insertBypass( '198.51.100.147', [ 'last_access_at' => $now - 60 ] );
		$this->assertTrue( $this->seen( '198.51.100.146' ) );
		$this->assertTrue( $this->seen( '198.51.100.147' ) );
	}

	public function test_a_range_rule_last_access_is_not_a_request_from_each_address_in_it() :void {
		TestDataFactory::insertManualBlock( '10.0.22.0', [
			'cidr'           => 24,
			'is_range'       => true,
			'last_access_at' => Services::Request()->ts() - 60,
		] );
		$this->assertFalse( $this->seen( '10.0.22.9' ) );
	}

	/**
	 * The request log holds requests that recorded no signal, and keeps them after signals older than a month are
	 * cleared.
	 */
	public function test_a_logged_request_is_seen_after_its_signals_have_expired() :void {
		$longAgo = Services::Request()->ts() - 40*\DAY_IN_SECONDS;
		TestDataFactory::insertBotSignal( '198.51.100.148', [ 'frontpage_at' => $longAgo ] );
		TestDataFactory::insertRequestLog( '198.51.100.148', [
			'path'       => '/wp-json/wp/v2/posts',
			'created_at' => $longAgo,
		] );

		$this->assertTrue( $this->seen( '198.51.100.148' ) );
	}

	private function seen( string $ip ) :bool {
		$this->resetIpCaches();
		return ( new IsIpSeenOnSite() )->setIP( $ip )->query();
	}
}
