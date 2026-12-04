<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Bots;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\Signals\BotSignalsRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\BotSignal\BotSignalRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IPs\IPRecords;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

/**
 * An address's signals carry the times of the block rule that decides it while a block is in force, and of the block
 * lifted most recently once none is. Loading them only looks.
 */
class BotSignalsRecordBlockTimesIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'ips' );
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'bot_signals' );
	}

	public function test_a_block_in_force_gives_its_times_not_a_lifted_one() :void {
		$now = Services::Request()->ts();
		TestDataFactory::insertCrowdsecBlock( '10.0.12.1', [
			'blocked_at'   => $now - 100,
			'unblocked_at' => $now - 50,
		] );
		TestDataFactory::insertAutoBlock( '10.0.12.1', [
			'blocked_at'     => $now - 10,
			'unblocked_at'   => 0,
			'last_access_at' => $now,
		] );

		$signals = $this->load( '10.0.12.1' );
		$this->assertSame( $now - 10, (int)$signals->blocked_at );
		$this->assertSame( 0, (int)$signals->unblocked_at );
	}

	public function test_once_lifted_the_most_recently_lifted_block_gives_its_times() :void {
		$now = Services::Request()->ts();
		TestDataFactory::insertAutoBlock( '10.0.12.2', [
			'blocked_at'     => $now - 300,
			'unblocked_at'   => $now - 200,
			'last_access_at' => $now,
		] );
		TestDataFactory::insertCrowdsecBlock( '10.0.12.2', [
			'blocked_at'   => $now - 100,
			'unblocked_at' => $now - 50,
		] );

		$signals = $this->load( '10.0.12.2' );
		$this->assertSame( $now - 100, (int)$signals->blocked_at );
		$this->assertSame( $now - 50, (int)$signals->unblocked_at );

		TestDataFactory::insertCrowdsecBlock( '10.0.12.3', [
			'blocked_at'   => $now - 300,
			'unblocked_at' => $now - 200,
		] );
		TestDataFactory::insertAutoBlock( '10.0.12.3', [
			'blocked_at'     => $now - 100,
			'unblocked_at'   => $now - 50,
			'last_access_at' => $now,
		] );

		$signals = $this->load( '10.0.12.3' );
		$this->assertSame( $now - 100, (int)$signals->blocked_at );
		$this->assertSame( $now - 50, (int)$signals->unblocked_at );
	}

	public function test_loading_the_signals_of_an_address_shield_has_not_recorded_adds_no_record() :void {
		$this->load( '203.0.113.90' );

		$this->expectException( \Exception::class );
		( new IPRecords() )->loadIP( '203.0.113.90', false, false );
	}

	private function load( string $ip ) :BotSignalRecord {
		$this->resetIpCaches();
		return ( new BotSignalsRecord() )->setIP( $ip )->load();
	}
}
