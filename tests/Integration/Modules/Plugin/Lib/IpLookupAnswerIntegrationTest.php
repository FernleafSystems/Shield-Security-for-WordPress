<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionProcessor;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\InvestigateLookup;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\IpAnalyseAction;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\IpLookupAnswer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SelectSearchData;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

/**
 * "Is this IP address blocked?" answered for a whole address, by the check that blocks requests: an address inside a
 * blocked range is blocked though Shield has no record of it, and an address it has never recorded is not blocked.
 */
class IpLookupAnswerIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'ips' );
		$this->requireDb( 'ip_rules' );
		$this->loginAsSecurityAdmin();
		$this->requireController()->this_req->wp_is_ajax = false;
	}

	public function test_an_address_with_no_record_is_not_blocked_and_says_it_has_none() :void {
		$unknown = $this->answer( '203.0.113.77' );
		$this->assertFalse( $unknown[ 'is_blocked' ] );
		$this->assertNotSame( '', $unknown[ 'detail' ] );

		// A recorded address with nothing against it is simply not blocked: there's no "no record" to say.
		TestDataFactory::createIpRecord( '203.0.113.76' );
		$recorded = $this->answer( '203.0.113.76' );
		$this->assertFalse( $recorded[ 'is_blocked' ] );
		$this->assertSame( '', $recorded[ 'detail' ] );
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
		return ( new IpLookupAnswer() )->forSearch( $ip );
	}
}
