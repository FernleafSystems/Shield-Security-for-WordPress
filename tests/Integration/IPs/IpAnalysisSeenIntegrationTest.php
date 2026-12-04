<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\IPs;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\IPs\IPRecords;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpAnalysis\IpAnalysisDataBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

/**
 * IP analysis rates an address only once Shield has seen it on the site, and it has seen any address whose requests it
 * has a record of: a signal, a request reaching the address's own IP rule, or the request log.
 */
class IpAnalysisSeenIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'ips' );
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'bot_signals' );
		$this->requireDb( 'req_logs' );
	}

	public function test_an_address_shield_has_no_record_of_has_no_rating() :void {
		$this->assertFalse( $this->bot( '203.0.113.120' )[ 'is_rated' ] );
	}

	/**
	 * CrowdSec blocks the request before any signal is recorded, so its rule's last access is the record of it.
	 */
	public function test_a_crowdsec_blocked_address_that_has_made_a_request_is_rated() :void {
		TestDataFactory::insertCrowdsecBlock( '198.51.100.121', [ 'last_access_at' => 0 ] );
		$this->assertFalse( $this->bot( '198.51.100.121' )[ 'is_rated' ] );

		TestDataFactory::insertCrowdsecBlock( '198.51.100.122', [ 'last_access_at' => Services::Request()->ts() - 60 ] );
		$this->assertTrue( $this->bot( '198.51.100.122' )[ 'is_rated' ] );
	}

	public function test_an_address_whose_signals_have_expired_is_rated_from_the_request_log() :void {
		$longAgo = Services::Request()->ts() - 40*\DAY_IN_SECONDS;
		TestDataFactory::insertBotSignal( '198.51.100.123', [ 'frontpage_at' => $longAgo ] );
		TestDataFactory::insertRequestLog( '198.51.100.123', [ 'created_at' => $longAgo ] );

		$this->assertTrue( $this->bot( '198.51.100.123' )[ 'is_rated' ] );
	}

	/**
	 * A range rule's last access is a request from any address in the range, not this one.
	 */
	public function test_an_address_inside_a_range_that_has_been_visited_has_no_rating() :void {
		TestDataFactory::insertManualBlock( '10.0.21.0', [
			'cidr'           => 24,
			'is_range'       => true,
			'last_access_at' => Services::Request()->ts() - 60,
		] );

		$this->assertFalse( $this->bot( '10.0.21.9' )[ 'is_rated' ] );
	}

	/**
	 * Viewing an address only looks, the bot check included: it adds no record of the address, nor of its signals.
	 */
	public function test_viewing_an_address_adds_no_record_of_it() :void {
		$snapshot = $this->snapshotSelectedOptions( [ 'antibot_minimum' ] );
		$this->requireController()->opts->optSet( 'antibot_minimum', 45 );
		try {
			$this->bot( '203.0.113.125' );

			TestDataFactory::insertRequestLog( '198.51.100.126' );
			$this->bot( '198.51.100.126' );
		}
		finally {
			$this->restoreSelectedOptions( $snapshot );
		}

		/** @var \FernleafSystems\Wordpress\Plugin\Shield\DBs\BotSignal\Ops\Select $select */
		$select = $this->requireController()->db_con->bot_signals->getQuerySelector();
		$this->assertSame( 0, $select->filterByIP( TestDataFactory::createIpRecord( '198.51.100.126' )->id )->count() );

		$this->resetIpCaches();
		$this->expectException( \Exception::class );
		( new IPRecords() )->loadIP( '203.0.113.125', false, false );
	}

	private function bot( string $ip ) :array {
		$this->resetIpCaches();
		return ( new class extends IpAnalysisDataBuilder {

			protected function lookupCountryCode( string $ip ) :string {
				return '';
			}

			protected function buildRdns( string $ip ) :array {
				return [ 'is_available' => false, 'hostname' => '' ];
			}

			protected function buildShieldNetReputation( string $ip ) :array {
				return [ 'is_available' => false, 'score' => null ];
			}
		} )->build( $ip )[ 'bot' ];
	}
}
