<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldNetApi;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\OptionsCorrections;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\RuntimeTestState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class ShieldNetApiControllerTest extends ShieldIntegrationTestCase {

	public function testHourlyCronLeavesLocalSignalsAndHandshakeStateAloneWhenHandshakeIsCurrent() :void {
		$this->requireDb( 'bot_signals' );
		$this->requireDb( 'ips' );
		$this->enablePremiumCapabilities( [] );
		$con = $this->requireController();
		$snapshot = $this->snapshotSelectedOptions( [ 'snapi_data' ] );
		$requests = [];
		$capture = static function ( $response, $args, $url ) use ( &$requests ) {
			$requests[] = $url;
			return new \WP_Error( 'unexpected_request' );
		};
		try {
			RuntimeTestState::primeShieldNetHandshake();
			$id = TestDataFactory::insertBotSignal( '198.51.100.42', [ 'btloginfail_at' => \time() ] );
			$before = $con->opts->optGet( 'snapi_data' );
			$signals = $con->db_con->bot_signals->getQuerySelector();
			$record = $signals->byId( $id )->getRawData();
			\add_filter( 'pre_http_request', $capture, 10, 3 );
			$con->comps->shieldnet->runHourlyCron();

			$this->assertSame( [], $requests );
			$this->assertSame( $before, $con->opts->optGet( 'snapi_data' ) );
			$this->assertSame( $record, $signals->byId( $id )->getRawData() );
		}
		finally {
			\remove_filter( 'pre_http_request', $capture );
			$this->restoreSelectedOptions( $snapshot );
			unset( $con->comps->shieldnet->vo );
		}
	}

	public function testUpgradeRemovesOnlyTheUploadTimestampEvenWithCachedHandshakeState() :void {
		$con = $this->requireController();
		$snapshot = $this->snapshotSelectedOptions( [ 'snapi_data' ] );
		$expected = [
			'last_handshake_at' => \time(),
			'nonces'            => [ 'pending' => \time() + 60 ],
		];
		try {
			$con->opts->optSet( 'snapi_data', $expected + [ 'last_send_iprep_at' => 123 ] );
			unset( $con->comps->shieldnet->vo );
			$this->assertSame( 123, $con->comps->shieldnet->vo->last_send_iprep_at );

			( new OptionsCorrections() )->runUpgradeMigrations();
			$this->assertSame( $expected, $con->opts->optGet( 'snapi_data' ) );
			$this->assertSame( $expected, $con->comps->shieldnet->vo->getRawData() );
		}
		finally {
			$this->restoreSelectedOptions( $snapshot );
			unset( $con->comps->shieldnet->vo );
		}
	}
}
