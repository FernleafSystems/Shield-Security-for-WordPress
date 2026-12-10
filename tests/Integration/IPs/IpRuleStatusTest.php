<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\IPs;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\LoadIpRules;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\Ops\Handler as IpRulesHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules\{
	DeleteRule,
	IpRuleStatus
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Net\DNS;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;

/**
 * IpRuleStatus is the single point where "is this IP blocked?" gets answered.
 * Every boolean security decision path needs coverage.
 */
class IpRuleStatusTest extends ShieldIntegrationTestCase {

	public function tear_down() {
		Transient::Delete( 'apto_provider_ips' );
		Transient::Delete( 'apto_crawlerips' );
		$this->resetServiceProvidersMemo();
		parent::tear_down();
	}

	private function makeStatus( string $ip ) :IpRuleStatus {
		$this->resetIpCaches();
		return new IpRuleStatus( $ip );
	}

	private function loadRulesForIpByType( string $ip, string $type ) :array {
		$loader = ( new LoadIpRules() )->setIP( $ip );
		$loader->wheres = [
			sprintf( "`ir`.`type`='%s'", $type )
		];
		return \array_values( $loader->select() );
	}

	// ── No rules ───────────────────────────────────────────────────

	public function test_fresh_ip_has_no_rules() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$status = $this->makeStatus( '10.0.0.100' );
		$this->assertFalse( $status->hasRules() );
		$this->assertFalse( $status->isBlocked() );
		$this->assertSame( 0, $status->getOffenses() );
		$this->assertSame( '', $status->getBlockType() );
	}

	// ── Manual block ───────────────────────────────────────────────

	public function test_manual_block_flags() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		TestDataFactory::insertManualBlock( '10.0.0.101' );

		$status = $this->makeStatus( '10.0.0.101' );
		$this->assertTrue( $status->isBlocked() );
		$this->assertTrue( $status->hasManualBlock() );
		$this->assertTrue( $status->isBlockedByShield() );
		$this->assertSame( IpRulesHandler::T_MANUAL_BLOCK, $status->getBlockType() );
	}

	// ── Auto block (active) ───────────────────────────────────────

	public function test_auto_block_active() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$now = Services::Request()->ts();
		TestDataFactory::insertAutoBlock( '10.0.0.102', [
			'blocked_at'     => $now,
			'unblocked_at'   => 0,
			'last_access_at' => $now,
		] );

		$status = $this->makeStatus( '10.0.0.102' );
		$this->assertTrue( $status->hasAutoBlock() );
		$this->assertTrue( $status->isBlockedByShield() );
		$this->assertTrue( $status->isBlocked() );
	}

	// ── Auto block (unblocked) ────────────────────────────────────

	public function test_auto_block_unblocked() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$now = Services::Request()->ts();
		TestDataFactory::insertAutoBlock( '10.0.0.103', [
			'blocked_at'     => $now - 3600,
			'unblocked_at'   => $now,
			'last_access_at' => $now,
		] );

		$status = $this->makeStatus( '10.0.0.103' );
		$this->assertFalse( $status->hasAutoBlock(), 'Auto-block should not be active when unblocked_at > blocked_at' );
		$this->assertTrue( $status->isUnBlocked() );
		$this->assertFalse( $status->isBlocked() );
	}

	// ── Bypass overrides block ────────────────────────────────────

	public function test_bypass_overrides_manual_block() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		TestDataFactory::insertManualBlock( '10.0.0.104' );
		TestDataFactory::insertBypass( '10.0.0.104' );

		$status = $this->makeStatus( '10.0.0.104' );
		$this->assertTrue( $status->isBypass() );
		$this->assertFalse( $status->isBlocked(), 'Bypass should override block' );
		$this->assertFalse( $status->isBlockedByShield() );
	}

	public function test_bypass_overrides_active_auto_block() :void {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$ip = '10.0.0.111';
		$now = Services::Request()->ts();
		TestDataFactory::insertAutoBlock( $ip, [
			'blocked_at'   => $now,
			'unblocked_at' => 0,
			'offenses'     => 6,
		] );
		TestDataFactory::insertBypass( $ip );

		$status = $this->makeStatus( $ip );
		$this->assertTrue( $status->isBypass() );
		$this->assertTrue( $status->hasAutoBlock() );
		$this->assertSame( 6, $status->getOffenses() );
		$this->assertFalse( $status->isBlockedByShield() );
		$this->assertFalse( $status->isBlocked() );
	}

	public function test_bypass_overrides_accumulated_auto_offenses() :void {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$ip = '10.0.0.112';
		TestDataFactory::insertAutoBlock( $ip, [
			'blocked_at'   => 0,
			'unblocked_at' => 0,
			'offenses'     => 5,
		] );
		TestDataFactory::insertBypass( $ip );

		$status = $this->makeStatus( $ip );
		$this->assertTrue( $status->isBypass() );
		$this->assertTrue( $status->isAutoBlacklisted() );
		$this->assertSame( 5, $status->getOffenses() );
		$this->assertFalse( $status->isBlockedByShield() );
		$this->assertFalse( $status->isBlocked() );
	}

	// ── CrowdSec block ────────────────────────────────────────────

	public function test_crowdsec_block() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$now = Services::Request()->ts();
		TestDataFactory::insertCrowdsecBlock( '10.0.0.105', [
			'blocked_at'   => $now,
			'unblocked_at' => 0,
		] );

		$status = $this->makeStatus( '10.0.0.105' );
		$this->assertTrue( $status->hasCrowdsecBlock() );
		$this->assertTrue( $status->isBlockedByCrowdsec() );
		$this->assertTrue( $status->isBlocked() );
	}

	public function test_the_rule_for_a_block_is_the_one_that_decides_it_not_a_lifted_one() :void {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$now = Services::Request()->ts();
		TestDataFactory::insertCrowdsecBlock( '10.0.0.115', [
			'blocked_at'   => $now - 100,
			'unblocked_at' => $now - 50,
		] );
		TestDataFactory::insertAutoBlock( '10.0.0.115', [
			'blocked_at'     => $now,
			'unblocked_at'   => 0,
			'last_access_at' => $now,
		] );

		$status = $this->makeStatus( '10.0.0.115' );
		$this->assertTrue( $status->isBlocked() );
		$this->assertSame( IpRulesHandler::T_AUTO_BLOCK, $status->getRuleForBlock()->type );
		$this->assertSame( IpRulesHandler::T_AUTO_BLOCK, $status->getBlockType() );

		$this->assertNull( $this->makeStatus( '10.0.0.116' )->getRuleForBlock() );
	}

	// ── CrowdSec respects bypass ──────────────────────────────────

	public function test_crowdsec_respects_bypass() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$now = Services::Request()->ts();
		TestDataFactory::insertCrowdsecBlock( '10.0.0.106', [
			'blocked_at'   => $now,
			'unblocked_at' => 0,
		] );
		TestDataFactory::insertBypass( '10.0.0.106' );

		$status = $this->makeStatus( '10.0.0.106' );
		$this->assertTrue( $status->isBypass() );
		$this->assertFalse( $status->isBlockedByCrowdsec() );
		$this->assertFalse( $status->isBlocked() );
	}

	// ── Offense count ─────────────────────────────────────────────

	public function test_manual_block_range_matches_member_ip() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		TestDataFactory::insertManualBlock( '10.0.1.0', [
			'cidr'     => 24,
			'is_range' => true,
		] );

		$status = $this->makeStatus( '10.0.1.44' );
		$this->assertTrue( $status->hasManualBlock() );
		$this->assertTrue( $status->isBlockedByShield() );
	}

	public function test_bypass_range_matches_member_ip() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		TestDataFactory::insertBypass( '10.0.2.0', [
			'cidr'     => 24,
			'is_range' => true,
		] );

		$status = $this->makeStatus( '10.0.2.77' );
		$this->assertTrue( $status->isBypass() );
		$this->assertFalse( $status->isBlocked() );
	}

	public function test_bypass_range_overrides_exact_block() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		TestDataFactory::insertBypass( '10.0.3.0', [
			'cidr'     => 24,
			'is_range' => true,
		] );
		TestDataFactory::insertManualBlock( '10.0.3.55' );

		$status = $this->makeStatus( '10.0.3.55' );
		$this->assertTrue( $status->isBypass() );
		$this->assertFalse( $status->isBlockedByShield() );
		$this->assertFalse( $status->isBlocked() );
	}

	public function test_range_input_matches_covering_manual_block_range() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		TestDataFactory::insertManualBlock( '10.0.4.0', [
			'cidr'     => 24,
			'is_range' => true,
		] );

		$status = $this->makeStatus( '10.0.4.128/25' );
		$this->assertTrue( $status->hasManualBlock() );
		$this->assertTrue( $status->isBlockedByShield() );
	}

	public function test_invalid_input_returns_safe_empty_status() {
		$status = $this->makeStatus( 'not-an-ip' );

		$this->assertFalse( $status->hasRules() );
		$this->assertFalse( $status->isBlocked() );
		$this->assertFalse( $status->isBypass() );
		$this->assertSame( 0, $status->getOffenses() );
		$this->assertSame( '', $status->getBlockType() );
	}

	public function test_manual_block_duplicate_exact_is_deleted_when_covering_range_exists() {
		$dbh = $this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$exactId = TestDataFactory::insertManualBlock( '10.0.9.55' );
		$rangeId = TestDataFactory::insertManualBlock( '10.0.9.0', [
			'cidr'     => 24,
			'is_range' => true,
		] );

		$rules = \array_values( $this->makeStatus( '10.0.9.55' )->getRulesForManualBlock() );

		$this->assertCount( 1, $rules );
		$this->assertSame( $rangeId, (int)$rules[ 0 ]->id );
		$this->assertEmpty( $dbh->getQuerySelector()->byId( $exactId ) );
		$this->assertNotEmpty( $dbh->getQuerySelector()->byId( $rangeId ) );
	}

	public function test_bypass_duplicate_exact_is_deleted_when_covering_range_exists() {
		$dbh = $this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$exactId = TestDataFactory::insertBypass( '10.0.10.55' );
		$rangeId = TestDataFactory::insertBypass( '10.0.10.0', [
			'cidr'     => 24,
			'is_range' => true,
		] );

		$rules = \array_values( $this->makeStatus( '10.0.10.55' )->getRulesForBypass() );

		$this->assertCount( 1, $rules );
		$this->assertSame( $rangeId, (int)$rules[ 0 ]->id );
		$this->assertEmpty( $dbh->getQuerySelector()->byId( $exactId ) );
		$this->assertNotEmpty( $dbh->getQuerySelector()->byId( $rangeId ) );
	}

	public function test_multiple_auto_block_rows_merge_on_read() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$ip = '10.0.11.8';
		TestDataFactory::insertAutoBlock( $ip, [ 'offenses' => 2 ] );
		TestDataFactory::insertAutoBlock( $ip, [ 'offenses' => 5 ] );

		$status = $this->makeStatus( $ip );
		$rule = $status->getRuleForAutoBlock();
		$remainingRules = $this->loadRulesForIpByType( $ip, IpRulesHandler::T_AUTO_BLOCK );

		$this->assertNotNull( $rule );
		$this->assertSame( 7, (int)$rule->offenses );
		$this->assertTrue( $status->hasAutoBlock() );
		$this->assertCount( 1, $remainingRules );
		$this->assertSame( 7, (int)$remainingRules[ 0 ]->offenses );
	}

	public function test_offense_count_from_auto_block() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		TestDataFactory::insertAutoBlock( '10.0.0.107', [
			'offenses'       => 5,
			'last_access_at' => Services::Request()->ts(),
		] );

		$status = $this->makeStatus( '10.0.0.107' );
		$this->assertSame( 5, $status->getOffenses() );
	}

	public function test_offense_count_zero_without_auto_block() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		TestDataFactory::insertManualBlock( '10.0.0.108' );

		$status = $this->makeStatus( '10.0.0.108' );
		$this->assertSame( 0, $status->getOffenses() );
	}

	// ── Cache clearing ────────────────────────────────────────────

	public function test_clear_status_forces_fresh_lookup() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$ip = '10.0.0.109';

		$status = $this->makeStatus( $ip );
		$this->assertFalse( $status->isBlocked() );

		TestDataFactory::insertManualBlock( $ip );

		// Without clearing, the cached result would still say "not blocked"
		$this->resetIpCaches();

		$status2 = new IpRuleStatus( $ip );
		$this->assertTrue( $status2->isBlocked(), 'After ClearStatusForIP, a fresh DB lookup should detect the new block.' );
	}

	// ── isAutoBlacklisted (on list but not fully blocked) ─────────

	public function test_auto_blacklisted_but_not_blocked() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		$now = Services::Request()->ts();
		TestDataFactory::insertAutoBlock( '10.0.0.110', [
			'blocked_at'     => 0,
			'unblocked_at'   => 0,
			'offenses'       => 2,
			'last_access_at' => $now,
		] );

		$status = $this->makeStatus( '10.0.0.110' );
		$this->assertTrue( $status->isAutoBlacklisted() );
		$this->assertFalse( $status->hasAutoBlock(), 'blocked_at=0 means not actively blocked' );
		$this->assertFalse( $status->isBlocked() );
	}

	// ── Unblock ───────────────────────────────────────────────────

	/**
	 * Unblocking deletes every rule that blocks the address, the range it sits in included, and nothing else; with
	 * nothing blocking it, there's nothing to unblock.
	 */
	public function test_unblock_deletes_every_rule_that_blocks_the_address() {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );

		TestDataFactory::insertManualBlock( '10.0.13.0', [ 'cidr' => 24, 'is_range' => true ] );
		TestDataFactory::insertCrowdsecBlock( '10.0.13.5' );
		TestDataFactory::insertAutoBlock( '10.0.13.5' );
		TestDataFactory::insertBypass( '10.0.13.6' );

		$this->assertTrue( ( new DeleteRule() )->unblock( $this->makeStatus( '10.0.13.5' ) ) );

		$this->assertFalse( $this->makeStatus( '10.0.13.5' )->hasRules() );
		$this->assertFalse( $this->makeStatus( '10.0.13.7' )->hasRules() );
		$this->assertTrue( $this->makeStatus( '10.0.13.6' )->isBypass() );
		$this->assertFalse( ( new DeleteRule() )->unblock( $this->makeStatus( '10.0.13.5' ) ) );
	}

	// ── Auto-blocked search crawlers ──────────────────────────────

	public function test_auto_block_check_does_no_reverse_dns() :void {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );
		$ip = '45.95.147.236';
		$this->seedGoogleCrawlerProvider();
		$this->resetDnsMemo();
		TestDataFactory::insertAutoBlock( $ip, [ 'offenses' => 1 ] );

		$this->assertTrue( $this->makeStatus( $ip )->isAutoBlacklisted() );
		$this->assertArrayNotHasKey( $ip, $this->dnsMemo( 'Reverse' ) );
	}

	public function test_auto_block_is_removed_for_a_verified_search_crawler() :void {
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );
		$ip = '66.249.66.1';
		$this->seedGoogleCrawlerProvider();
		Transient::Set( 'apto_crawlerips', [ 'google' => [ $ip => Services::Request()->ts() ] ], \DAY_IN_SECONDS );
		TestDataFactory::insertAutoBlock( $ip );

		$this->assertFalse( $this->makeStatus( $ip )->isAutoBlacklisted() );
		$this->assertSame( [], $this->loadRulesForIpByType( $ip, IpRulesHandler::T_AUTO_BLOCK ) );
	}

	private function seedGoogleCrawlerProvider() :void {
		Transient::Set( 'apto_provider_ips', [
			'services' => [
				'duckduckgo' => [
					'name' => 'DuckDuckGo',
					'ips'  => [ 4 => [ '20.191.45.212' ] ],
					'type' => [ 'search' ],
				],
			],
			'crawlers' => [
				'google' => [
					'name'         => 'Google',
					'host_pattern' => '#.+\\.google(bot)?\\.com\\.?$#i',
					'agents'       => [ 'Googlebot' ],
					'type'         => [ 'search' ],
				],
			],
		], \DAY_IN_SECONDS );
		$this->resetServiceProvidersMemo();
	}

	private function resetServiceProvidersMemo() :void {
		$prop = ( new \ReflectionObject( Services::ServiceProviders() ) )->getProperty( 'providers' );
		$prop->setAccessible( true );
		$prop->setValue( Services::ServiceProviders(), null );
	}

	private function dnsMemo( string $direction ) :array {
		$prop = ( new \ReflectionClass( DNS::class ) )->getProperty( $direction );
		$prop->setAccessible( true );
		return $prop->getValue();
	}

	private function resetDnsMemo() :void {
		foreach ( [ 'Reverse', 'Forward', 'ForwardAll' ] as $direction ) {
			$prop = ( new \ReflectionClass( DNS::class ) )->getProperty( $direction );
			$prop->setAccessible( true );
			$prop->setValue( null, [] );
		}
	}
}
