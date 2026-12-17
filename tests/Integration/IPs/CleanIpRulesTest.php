<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\IPs;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Database\CleanIpRules;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\LoadIpRules;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

class CleanIpRulesTest extends ShieldIntegrationTestCase {

	public function test_unique_crowdsec_ips_need_only_one_query() :void {
		$dbh = $this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$ip = '10.0.12.20';
		$ipv4ID = TestDataFactory::insertCrowdsecBlock( $ip );
		$ipv6ID = TestDataFactory::insertCrowdsecBlock( '2001:db8::20' );
		TestDataFactory::insertManualBlock( $ip, [ 'is_range' => true, 'cidr' => 24 ] );
		$wpdb = Services::WpDb()->loadWpdb();
		$queryCount = $wpdb->num_queries;

		( new CleanIpRules() )->duplicates_Crowdsec();

		$this->assertSame( 1, $wpdb->num_queries - $queryCount );
		$this->assertSame( 0, $wpdb->num_rows );
		$this->assertNotEmpty( $dbh->getQuerySelector()->byId( $ipv4ID ) );
		$this->assertNotEmpty( $dbh->getQuerySelector()->byId( $ipv6ID ) );
	}

	public function test_crowdsec_cleanup_keeps_one_single_ip_rule_regardless_of_cidr() :void {
		$dbh = $this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$ip = '2001:db8::21';
		$manualID = TestDataFactory::insertManualBlock( $ip );
		$autoID = TestDataFactory::insertAutoBlock( $ip );
		TestDataFactory::insertCrowdsecBlock( $ip, [ 'cidr' => 128 ] );
		TestDataFactory::insertCrowdsecBlock( $ip, [ 'cidr' => 32 ] );
		$loader = ( new LoadIpRules() )->setIP( $ip );
		$this->assertCount( 4, $loader->select() );

		( new CleanIpRules() )->duplicates_Crowdsec();

		$this->assertCount( 3, $loader->select() );
		$this->assertNotEmpty( $dbh->getQuerySelector()->byId( $manualID ) );
		$this->assertNotEmpty( $dbh->getQuerySelector()->byId( $autoID ) );
	}

	public function test_failed_crowdsec_duplicate_check_still_runs_cleanup() :void {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$ip = '10.0.12.24';
		TestDataFactory::insertCrowdsecBlock( $ip );
		TestDataFactory::insertCrowdsecBlock( $ip );
		$cancelFirstQuery = static function ( string $query ) :string {
			static $queries = 0;
			return ++$queries === 1 ? '' : $query;
		};
		\add_filter( 'query', $cancelFirstQuery );
		try {
			( new CleanIpRules() )->duplicates_Crowdsec();
		}
		finally {
			\remove_filter( 'query', $cancelFirstQuery );
		}

		$this->assertCount( 1, ( new LoadIpRules() )->setIP( $ip )->select() );
	}

	public function test_crowdsec_ranges_with_distinct_ip_references_are_deduplicated_by_subnet() :void {
		$dbh = $this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$range = [ 'is_range' => true, 'cidr' => 24 ];
		$firstID = TestDataFactory::insertCrowdsecBlock( '10.0.13.21', $range );
		$secondID = TestDataFactory::insertCrowdsecBlock( '10.0.13.22', $range );
		$otherID = TestDataFactory::insertCrowdsecBlock( '10.0.13.23', [ 'is_range' => true, 'cidr' => 25 ] );

		( new CleanIpRules() )->duplicates_Crowdsec();

		$this->assertCount( 1, \array_filter( [
			$dbh->getQuerySelector()->byId( $firstID ),
			$dbh->getQuerySelector()->byId( $secondID ),
		] ) );
		$this->assertNotEmpty( $dbh->getQuerySelector()->byId( $otherID ) );
	}

	public function test_manual_block_removes_matching_crowdsec_rule() {
		$dbh = $this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$ip = '10.0.12.10';
		$now = Services::Request()->ts();
		$manualID = TestDataFactory::insertManualBlock( $ip );
		$crowdsecID = TestDataFactory::insertCrowdsecBlock( $ip, [
			'blocked_at'   => $now - HOUR_IN_SECONDS,
			'unblocked_at' => $now,
		] );

		( new CleanIpRules() )->manualOverrides_Crowdsec();

		$this->assertNotEmpty( $dbh->getQuerySelector()->byId( $manualID ) );
		$this->assertEmpty( $dbh->getQuerySelector()->byId( $crowdsecID ) );
	}

	public function test_manual_bypass_removes_matching_crowdsec_rule() {
		$dbh = $this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$ip = '10.0.12.11';
		$now = Services::Request()->ts();
		$bypassID = TestDataFactory::insertBypass( $ip );
		$crowdsecID = TestDataFactory::insertCrowdsecBlock( $ip, [
			'blocked_at'   => $now - HOUR_IN_SECONDS,
			'unblocked_at' => $now,
		] );

		( new CleanIpRules() )->manualOverrides_Crowdsec();

		$this->assertNotEmpty( $dbh->getQuerySelector()->byId( $bypassID ) );
		$this->assertEmpty( $dbh->getQuerySelector()->byId( $crowdsecID ) );
	}
}
