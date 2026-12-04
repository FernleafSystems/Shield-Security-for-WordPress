<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionProcessor;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\InvestigateLookup;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\IpAnalyseAction;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IPs\IPRecords;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\IpLookupAnswer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SelectSearchData;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;

/**
 * "Is this IP address blocked?" answered for a whole address, from its IP rules: an address inside a blocked range is
 * blocked though it has no rule of its own, an address with no rule and no activity is not blocked, and a high
 * reputation that lets an auto-blocked address in is said.
 */
class IpLookupAnswerIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'ips' );
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'bot_signals' );
		$this->requireDb( 'req_logs' );
		$this->loginAsSecurityAdmin();
		$this->requireController()->this_req->wp_is_ajax = false;
	}

	/**
	 * Whether the address has been active is read from its signals, as the IP analysis panel reads it: a record of the
	 * address alone isn't activity.
	 */
	public function test_an_address_never_active_on_the_site_says_so_and_one_that_has_been_does_not() :void {
		$unknown = $this->answer( '203.0.113.77' );
		$this->assertFalse( $unknown[ 'is_blocked' ] );
		$this->assertNotSame( '', $unknown[ 'detail' ] );

		TestDataFactory::createIpRecord( '203.0.113.76' );
		$this->assertSame( $unknown[ 'detail' ], $this->answer( '203.0.113.76' )[ 'detail' ] );

		TestDataFactory::insertBotSignal( '203.0.113.75', [ 'frontpage_at' => Services::Request()->ts() - 60 ] );
		$active = $this->answer( '203.0.113.75' );
		$this->assertFalse( $active[ 'is_blocked' ] );
		$this->assertSame( '', $active[ 'detail' ] );
	}

	/**
	 * A request CrowdSec blocks is killed before any signal is recorded: its rule's last access records it, as the IP
	 * Rules table's "Last Seen" shows. An address on the CrowdSec list that has never made a request hasn't been seen.
	 */
	public function test_a_crowdsec_blocked_address_that_has_made_a_request_has_been_seen() :void {
		$now = Services::Request()->ts();

		TestDataFactory::insertCrowdsecBlock( '198.51.100.81', [ 'last_access_at' => 0 ] );
		$neverSeen = $this->answer( '198.51.100.81' );

		TestDataFactory::insertCrowdsecBlock( '198.51.100.82', [ 'last_access_at' => 0 ] );
		TestDataFactory::insertBotSignal( '198.51.100.82', [ 'frontpage_at' => $now - 60 ] );
		$seen = $this->answer( '198.51.100.82' );
		$this->assertNotSame( $neverSeen[ 'detail' ], $seen[ 'detail' ] );

		TestDataFactory::insertCrowdsecBlock( '198.51.100.83', [ 'last_access_at' => $now - 60 ] );
		$this->assertSame( $seen[ 'detail' ], $this->answer( '198.51.100.83' )[ 'detail' ] );
	}

	/**
	 * Requests the request log holds are the address's own, whether or not they recorded a signal, and outlast its
	 * signals, which are cleared after a month.
	 */
	public function test_an_address_in_the_request_log_has_been_seen_without_a_current_signal() :void {
		$now = Services::Request()->ts();

		TestDataFactory::insertRequestLog( '203.0.113.86', [ 'path' => '/wp-json/wp/v2/posts' ] );
		$this->assertSame( '', $this->answer( '203.0.113.86' )[ 'detail' ] );

		TestDataFactory::insertBotSignal( '203.0.113.87', [ 'frontpage_at' => $now - 40*\DAY_IN_SECONDS ] );
		TestDataFactory::insertRequestLog( '203.0.113.87', [ 'created_at' => $now - 40*\DAY_IN_SECONDS ] );
		$this->assertSame( '', $this->answer( '203.0.113.87' )[ 'detail' ] );
	}

	public function test_searching_an_address_adds_no_record_of_it() :void {
		$this->answer( '203.0.113.74' );

		$this->expectException( \Exception::class );
		( new IPRecords() )->loadIP( '203.0.113.74', false, false );
	}

	/**
	 * An auto-blocked address with a high reputation is let in, as request handling decides it. It's still on the block
	 * list, so it can still be unblocked. A manual block isn't exempt.
	 */
	public function test_a_high_reputation_auto_blocked_address_is_said_to_be_let_in_and_can_still_be_unblocked() :void {
		$snapshot = $this->snapshotSelectedOptions( [ 'antibot_high_reputation_minimum' ] );
		$this->requireController()->opts->optSet( 'antibot_high_reputation_minimum', 200 );
		Transient::Delete( 'shield-bot-scoring-logic' );
		try {
			$now = Services::Request()->ts();
			$goodSignals = [
				'auth_at'   => $now - 60,
				'altcha_at' => $now - 45,
				'notbot_at' => $now - 30,
			];

			TestDataFactory::insertAutoBlock( '198.51.100.71' );
			TestDataFactory::insertBotSignal( '198.51.100.71', $goodSignals );
			$exempt = $this->answer( '198.51.100.71' );
			$this->assertTrue( $exempt[ 'is_blocked' ] );
			$this->assertTrue( $exempt[ 'is_exempt' ] );
			$this->assertNotNull( $exempt[ 'unblock' ] );
			$this->resetIpCaches();
			$this->assertContains( 'is-blocked-exempt', ( new SelectSearchData() )->ipResults( '198.51.100.71' )[ 0 ][ 'classes' ] );

			TestDataFactory::insertAutoBlock( '198.51.100.72' );
			$lowReputation = $this->answer( '198.51.100.72' );
			$this->assertTrue( $lowReputation[ 'is_blocked' ] );
			$this->assertFalse( $lowReputation[ 'is_exempt' ] );

			TestDataFactory::insertManualBlock( '198.51.100.73' );
			TestDataFactory::insertBotSignal( '198.51.100.73', $goodSignals );
			$manual = $this->answer( '198.51.100.73' );
			$this->assertTrue( $manual[ 'is_blocked' ] );
			$this->assertFalse( $manual[ 'is_exempt' ] );
		}
		finally {
			Transient::Delete( 'shield-bot-scoring-logic' );
			$this->restoreSelectedOptions( $snapshot );
		}
	}

	public function test_an_address_inside_a_blocked_range_is_blocked_and_names_the_range() :void {
		TestDataFactory::insertManualBlock( '10.0.7.0', [ 'cidr' => 24, 'is_range' => true ] );

		$answer = $this->answer( '10.0.7.44' );

		$this->assertTrue( $answer[ 'is_blocked' ] );
		$this->assertStringContainsString( '10.0.7.0/24', $answer[ 'detail' ] );
		// Unblocking deletes the rules that block the address, so here it unblocks the whole range: it asks so first,
		// naming the range.
		$this->assertStringContainsString( '10.0.7.0/24', $answer[ 'unblock' ][ 'attributes' ][ 'data-confirm-message' ] );
	}

	/**
	 * The answer's unblock is the IP analysis drawer's own action: sent as it is, it lets the address back in.
	 */
	public function test_an_address_blocked_by_its_own_rule_can_be_unblocked_from_the_answer() :void {
		TestDataFactory::insertManualBlock( '10.0.9.5' );
		$unblock = $this->answer( '10.0.9.5' )[ 'unblock' ];
		$this->assertNotNull( $unblock );
		$this->assertContains( 'ip_analyse_action', $unblock[ 'classes' ] );
		// Only this address is unblocked, so it asks the usual question.
		$this->assertSame( '', $unblock[ 'attributes' ][ 'data-confirm-message' ] );

		( new ActionProcessor() )->processAction( IpAnalyseAction::SLUG, [
			'ip'        => $unblock[ 'attributes' ][ 'data-ip' ],
			'ip_action' => $unblock[ 'attributes' ][ 'data-ip_action' ],
		] );

		$after = $this->answer( '10.0.9.5' );
		$this->assertFalse( $after[ 'is_blocked' ] );
		$this->assertNull( $after[ 'unblock' ] );
	}

	public function test_offences_are_counted_for_an_address_not_yet_blocked() :void {
		TestDataFactory::insertAutoBlock( '10.0.8.9', [
			'offenses'       => 3,
			'blocked_at'     => 0,
			'last_access_at' => Services::Request()->ts(),
		] );

		$answer = $this->answer( '10.0.8.9' );

		$this->assertFalse( $answer[ 'is_blocked' ] );
		$this->assertStringContainsString( '3', $answer[ 'detail' ] );
	}

	public function test_the_address_is_written_as_shield_writes_it_and_part_of_one_gets_no_answer() :void {
		$this->assertSame( '2001:db8::5', $this->answer( ' 2001:0DB8:0:0:0:0:0:5 ' )[ 'ip' ] );
		$this->assertNull( $this->answer( '203.0.113' ) );
	}

	public function test_both_searches_answer_a_whole_address_shield_has_no_record_of() :void {
		$this->resetIpCaches();
		$dialog = ( new SelectSearchData() )->ipResults( '203.0.113.78' );
		$this->assertSame( [ '203.0.113.78' ], \array_column( $dialog, 'label' ) );
		$this->assertContains( 'is-not-blocked', $dialog[ 0 ][ 'classes' ] );

		$groups = ( new ActionProcessor() )->processAction( InvestigateLookup::SLUG, [
			'kind'   => 'ip',
			'search' => '203.0.113.78',
		] )->payload()[ 'groups' ];
		$this->assertSame( [ '203.0.113.78' ], \array_column( $groups[ 0 ][ 'results' ], 'value' ) );
		$this->assertNotSame( '', $groups[ 0 ][ 'results' ][ 0 ][ 'meta' ] );
	}

	public function test_both_searches_offer_the_unblock_beside_a_blocked_answer() :void {
		TestDataFactory::insertManualBlock( '10.0.9.6' );
		$unblock = $this->answer( '10.0.9.6' )[ 'unblock' ];
		$this->assertNotNull( $unblock );

		$this->resetIpCaches();
		$this->assertSame( $unblock, ( new SelectSearchData() )->ipResults( '10.0.9.6' )[ 0 ][ 'action' ] );

		$this->resetIpCaches();
		$groups = ( new ActionProcessor() )->processAction( InvestigateLookup::SLUG, [
			'kind'   => 'ip',
			'search' => '10.0.9.6',
		] )->payload()[ 'groups' ];
		$this->assertSame( $unblock, $groups[ 0 ][ 'results' ][ 0 ][ 'action' ] );
	}

	private function answer( string $ip ) :?array {
		$this->resetIpCaches();
		return ( new IpLookupAnswer() )->lookup( $ip, SelectSearchData::IP_LIMIT )[ 'answer' ];
	}
}
