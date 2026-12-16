<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\IPs;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\LoadIpRules;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\Ops\Handler as IpRulesHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Decisions\Scopes\V2\ProcessIPs;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

class CrowdSecProcessIPsTest extends ShieldIntegrationTestCase {

	private function loadCrowdsecRulesForIp( string $ip ) :array {
		$loader = ( new LoadIpRules() )->setIP( $ip );
		$loader->wheres = [
			sprintf( "`ir`.`type`='%s'", IpRulesHandler::T_CROWDSEC )
		];
		return \array_values( $loader->select() );
	}

	public function test_v2_import_keeps_eligible_ips_after_a_short_lived_decision_in_the_same_group() :void {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$processor = new ProcessIPs();
		$processor->minimum_expires_at = Services::Request()->ts() + 3*DAY_IN_SECONDS;
		$processor->run( [
			'new' => [
				[
					'scope'     => 'ip',
					'decisions' => [
						[ 'value' => '192.0.2.1', 'duration' => '166h' ],
						[ 'value' => '192.0.2.2', 'duration' => '22h' ],
						[ 'value' => '192.0.2.3', 'duration' => '165h' ],
					],
				],
			],
		] );

		$this->assertCount( 1, $this->loadCrowdsecRulesForIp( '192.0.2.1' ) );
		$this->assertCount( 0, $this->loadCrowdsecRulesForIp( '192.0.2.2' ) );
		$this->assertCount( 1, $this->loadCrowdsecRulesForIp( '192.0.2.3' ) );
	}

	public function test_v2_import_skips_malformed_entries_without_losing_valid_addresses() :void {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$this->captureShieldEvents();
		( new ProcessIPs() )->run( [
			'new' => [
				[ 'scope' => [ 'ip' ], 'decisions' => [ [ 'value' => '192.0.2.5', 'duration' => '166h' ] ] ],
				[ 'scope' => 'ip', 'decisions' => 'invalid' ],
				[ 'scope' => 'ip', 'decisions' => [
					null,
					[ 'value' => '192.0.2.9' ],
					[ 'value' => [ '192.0.2.6' ], 'duration' => '166h' ],
					[ 'value' => '192.0.2.7', 'duration' => [ '166h' ] ],
					[ 'value' => 'bad\'ip', 'duration' => '166h' ],
					[ 'value' => '192.0.2.0/24', 'duration' => '166h' ],
					[ 'value' => '192.0.2.10', 'duration' => \PHP_INT_MAX.'h' ],
					[ 'value' => '192.0.2.11', 'duration' => '1200000h' ],
					[ 'value' => ' 192.0.2.8 ', 'duration' => '166h' ],
				] ],
			],
		] );

		$events = $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' );
		$this->assertCount( 1, $events );
		$this->assertSame( 1, $events[ 0 ][ 'meta' ][ 'audit_params' ][ 'count_new' ] );
		$this->assertCount( 1, $this->loadCrowdsecRulesForIp( '192.0.2.8' ) );
	}

	public function test_v2_import_matches_equivalent_ips_across_batches_and_preserves_existing_rules() :void {
		$dbh = $this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$existing = '2001:db8::a';
		$existingID = TestDataFactory::insertCrowdsecBlock( $existing );
		$expiresAt = Services::Request()->ts() + WEEK_IN_SECONDS;
		$dbh->getQueryUpdater()->updateById( $existingID, [ 'expires_at' => $expiresAt ] );
		TestDataFactory::insertAutoBlock( '192.0.2.4' );
		TestDataFactory::insertManualBlock( '192.0.2.0', [ 'is_range' => true, 'cidr' => 24 ] );
		TestDataFactory::insertBypass( '2001:db8::b' );

		$ips = [ '2001:0DB8:0:0:0:0:0:C', $existing, '192.0.2.0', '192.0.2.4' ];
		for ( $i = 1; $i <= 500; $i++ ) {
			$ips[] = '2001:db8:1::'.\dechex( $i );
		}
		$ips[] = '2001:db8::c';
		$ips[] = '2001:db8:0:0:0:0:0:a';
		$ips[] = '2001:DB8:0:0:0:0:0:B';
		$ips[] = '192.0.2.5';

		$this->captureShieldEvents();
		( new ProcessIPs() )->run( [
			'new' => [ [
				'scope'     => 'ip',
				'decisions' => \array_map( fn( $ip ) => [ 'value' => $ip, 'duration' => '166h' ], $ips ),
			] ],
		] );

		$events = $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' );
		$this->assertCount( 1, $events );
		$this->assertSame( 503, $events[ 0 ][ 'meta' ][ 'audit_params' ][ 'count_new' ] );
		$this->assertCount( 1, $this->loadCrowdsecRulesForIp( '2001:db8::c' ) );
		$this->assertCount( 1, $this->loadCrowdsecRulesForIp( '192.0.2.4' ) );
		$this->assertCount( 1, $this->loadCrowdsecRulesForIp( '192.0.2.5' ) );
		$this->assertCount( 0, $this->loadCrowdsecRulesForIp( '192.0.2.0' ) );
		$this->assertCount( 0, $this->loadCrowdsecRulesForIp( '2001:db8::b' ) );
		$this->assertSame( $expiresAt, (int)$dbh->getQuerySelector()->byId( $existingID )->expires_at );
	}

	public function test_later_decision_extends_an_active_block_in_place_without_counting_it_as_new() :void {
		$dbh = $this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );
		$ip = '2001:db8::10';
		$processor = new ProcessIPs();
		$processor->minimum_expires_at = Services::Request()->ts() + 3*DAY_IN_SECONDS;
		$processor->run( [ 'new' => [ [
			'scope'     => 'ip',
			'decisions' => [
				[ 'value' => $ip, 'duration' => '96h' ],
				[ 'value' => '192.0.2.20', 'duration' => '96h' ],
			],
		] ] ] );

		$original = $this->loadCrowdsecRulesForIp( $ip )[ 0 ];
		$autoID = TestDataFactory::insertAutoBlock( '192.0.2.20' );
		$blockedAt = Services::Request()->ts() - HOUR_IN_SECONDS;
		$dbh->getQueryUpdater()->updateById( $original->id, [
			'blocked_at'     => $blockedAt,
			'last_access_at' => $blockedAt + 60,
		] );

		$this->captureShieldEvents();
		$hourBefore = Timestamp::StartOf( 'hour', Services::Request()->ts(), 'UTC' );
		$counts = $processor->run( [ 'new' => [ [
			'scope'     => 'ip',
			'decisions' => [
				[ 'value' => '2001:0DB8:0:0:0:0:0:10', 'duration' => '166h' ],
			],
		], [
			'scope'     => 'ip',
			'decisions' => [
				[ 'value' => $ip, 'duration' => '120h' ],
				[ 'value' => '192.0.2.20', 'duration' => '140h' ],
			],
		] ] ] );

		$this->assertSame( 3, $counts[ 'received' ] );
		$this->assertSame( 1, $counts[ 'duplicates' ] );
		$this->assertSame( 2, $counts[ 'existing' ] );
		$this->assertSame( 2, $counts[ 'renewed' ] );
		$this->assertSame( 0, $counts[ 'inserted' ] );

		$importHours = [ $hourBefore, Timestamp::StartOf( 'hour', Services::Request()->ts(), 'UTC' ) ];
		$rules = $this->loadCrowdsecRulesForIp( $ip );
		$this->assertCount( 1, $rules );
		$this->assertSame( $original->id, $rules[ 0 ]->id );
		$importHour = (int)$rules[ 0 ]->expires_at - 166*HOUR_IN_SECONDS;
		$this->assertContains( $importHour, $importHours );
		$this->assertSame( $blockedAt, (int)$rules[ 0 ]->blocked_at );
		$this->assertSame( $blockedAt + 60, (int)$rules[ 0 ]->last_access_at );
		$ipv4 = $this->loadCrowdsecRulesForIp( '192.0.2.20' )[ 0 ];
		$this->assertSame( $importHour + 140*HOUR_IN_SECONDS, (int)$ipv4->expires_at );
		$this->assertSame( 0, (int)$dbh->getQuerySelector()->byId( $autoID )->expires_at );
		$this->assertEmpty( $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' ) );
	}

	public function test_renewal_skips_local_unblocks_manual_overrides_and_ranges() :void {
		$dbh = $this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );
		$now = Services::Request()->ts();
		$ids = [
			'192.0.2.10' => TestDataFactory::insertCrowdsecBlock( '192.0.2.10', [ 'blocked_at' => $now, 'unblocked_at' => $now ] ),
			'192.0.2.11' => TestDataFactory::insertCrowdsecBlock( '192.0.2.11' ),
			'192.0.2.12' => TestDataFactory::insertCrowdsecBlock( '192.0.2.12' ),
			'192.0.2.0'  => TestDataFactory::insertCrowdsecBlock( '192.0.2.0', [ 'is_range' => true, 'cidr' => 24 ] ),
		];
		TestDataFactory::insertManualBlock( '192.0.2.11' );
		TestDataFactory::insertBypass( '192.0.2.12' );
		$expiresAt = $now + 4*DAY_IN_SECONDS;
		foreach ( $ids as $id ) {
			$dbh->getQueryUpdater()->updateById( $id, [ 'expires_at' => $expiresAt ] );
		}

		$this->captureShieldEvents();
		( new ProcessIPs() )->run( [ 'new' => [ [
			'scope'     => 'ip',
			'decisions' => \array_map( fn( $ip ) => [ 'value' => $ip, 'duration' => '166h' ], \array_keys( $ids ) ),
		] ] ] );

		foreach ( $ids as $ip => $id ) {
			$this->assertSame( $expiresAt, (int)$dbh->getQuerySelector()->byId( $id )->expires_at, $ip );
		}
		$this->assertEmpty( $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' ) );
	}

	public function test_grouped_deletions_only_remove_matching_public_crowdsec_single_ips() :void {
		$dbh = $this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$insertActiveBlock = static function ( string $ip, array $overrides = [] ) use ( $dbh ) :int {
			$id = TestDataFactory::insertCrowdsecBlock( $ip, $overrides );
			$dbh->getQueryUpdater()->updateById( $id, [ 'expires_at' => Services::Request()->ts() + WEEK_IN_SECONDS ] );
			return $id;
		};

		$ip = '11.0.0.1';
		$ipv4ID = $insertActiveBlock( $ip );
		$ipv6ID = $insertActiveBlock( '2606:4700:4700::1111' );
		$preserved = [
			TestDataFactory::insertManualBlock( $ip ),
			TestDataFactory::insertBypass( $ip ),
			TestDataFactory::insertAutoBlock( $ip ),
			$insertActiveBlock( '11.0.1.0', [ 'is_range' => true, 'cidr' => 24 ] ),
			$insertActiveBlock( '11.0.2.1' ),
			$insertActiveBlock( '11.0.3.1' ),
			$insertActiveBlock( '10.0.0.1' ),
		];

		$this->captureShieldEvents();
		( new ProcessIPs() )->run( [
			'deleted' => [
				[ 'scope' => 'range', 'decisions' => [ '11.0.2.1' ] ],
				[ 'scope' => 'ip', 'decisions' => [
					' '.$ip.' ', $ip, '11.0.1.0', '11.0.3.0/24', '10.0.0.1', 'invalid', null, [ 'value' => '11.0.2.1' ],
				] ],
				[ 'scope' => 'ip', 'decisions' => \array_map( fn( $i ) => '11.0.4.'.$i, \range( 1, 254 ) ) ],
				[ 'scope' => 'ip', 'decisions' => [ '2606:4700:4700:0:0:0:0:1111' ] ],
			],
		] );

		$this->assertEmpty( $dbh->getQuerySelector()->byId( $ipv4ID ) );
		$this->assertEmpty( $dbh->getQuerySelector()->byId( $ipv6ID ) );
		foreach ( $preserved as $id ) {
			$this->assertNotEmpty( $dbh->getQuerySelector()->byId( $id ), 'Expected to preserve rule '.$id );
		}
		$events = $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' );
		$this->assertCount( 1, $events );
		$this->assertSame( 2, $events[ 0 ][ 'meta' ][ 'audit_params' ][ 'count_deleted' ] );
	}

	public function test_grouped_deletions_run_before_additions_for_the_same_ip() :void {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$ip = '11.0.0.5';
		$processor = new ProcessIPs();
		$stream = [
			'new' => [
				[ 'scope' => 'ip', 'decisions' => [ [ 'value' => $ip, 'duration' => '166h' ] ] ],
			],
		];
		$processor->run( $stream );

		$this->captureShieldEvents();
		$stream[ 'deleted' ] = [ [ 'scope' => 'ip', 'decisions' => [ $ip ] ] ];
		$processor->run( $stream );

		$this->assertCount( 1, $this->loadCrowdsecRulesForIp( $ip ) );
		$events = $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' );
		$this->assertCount( 1, $events );
		$params = $events[ 0 ][ 'meta' ][ 'audit_params' ];
		$this->assertSame( 1, $params[ 'count_deleted' ] );
		$this->assertSame( 1, $params[ 'count_new' ] );
	}

	public function test_v2_import_skips_manual_override_ips() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$manualBlockIP = '10.0.13.10';
		$manualBypassIP = '10.0.13.11';
		$newCrowdsecIP = '10.0.13.12';
		TestDataFactory::insertManualBlock( $manualBlockIP );
		TestDataFactory::insertBypass( $manualBypassIP );

		$count = ( new class extends ProcessIPs {
			public function exposeProcessNew( array $newDecisions ) :int {
				$this->newDecisions = $newDecisions;
				return $this->processNew();
			}
		} )->exposeProcessNew( [
			$manualBlockIP => [ 'expires_at' => Services::Request()->ts() + WEEK_IN_SECONDS ],
			$manualBypassIP => [ 'expires_at' => Services::Request()->ts() + WEEK_IN_SECONDS ],
			$newCrowdsecIP => [ 'expires_at' => Services::Request()->ts() + WEEK_IN_SECONDS ],
		] );

		$this->assertSame( 1, $count );
		$this->assertCount( 0, $this->loadCrowdsecRulesForIp( $manualBlockIP ) );
		$this->assertCount( 0, $this->loadCrowdsecRulesForIp( $manualBypassIP ) );
		$this->assertCount( 1, $this->loadCrowdsecRulesForIp( $newCrowdsecIP ) );
	}
}
