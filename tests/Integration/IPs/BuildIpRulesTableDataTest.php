<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\IPs;

use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\IpRules\BuildIpRulesTableData;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

class BuildIpRulesTableDataTest extends ShieldIntegrationTestCase {

	public function test_active_crowdsec_block_shows_its_stored_expiry_after_a_visit() :void {
		$this->requireDb( 'ips' );
		$this->requireDb( 'ip_meta' );
		$dbh = $this->requireDb( 'ip_rules' );

		$now = \time();
		$expiresAt = $now + 84*HOUR_IN_SECONDS;
		$id = TestDataFactory::insertCrowdsecBlock( '10.0.21.42', [
			'blocked_at' => $now - DAY_IN_SECONDS,
		] );
		$dbh->getQueryUpdater()->updateById( $id, [
			'last_access_at' => $now,
			'updated_at'     => $now,
			'expires_at'     => $expiresAt,
		] );

		$table = new BuildIpRulesTableData();
		$table->table_data = [
			'start'       => 0,
			'length'      => 1,
			'searchPanes' => [ 'ip' => [ $id ] ],
		];
		$rows = $table->loadForRecords();

		$this->assertCount( 1, $rows );
		$this->assertStringContainsString( Timestamp::Relative( $expiresAt ), \wp_strip_all_tags( $rows[ 0 ][ 'status' ] ) );
	}
}
