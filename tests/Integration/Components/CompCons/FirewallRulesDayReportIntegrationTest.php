<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Components\CompCons;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Reports\{
	DayReport,
	Reduce
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

class FirewallRulesDayReportIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'events' );
		$this->requireDb( 'ips' );
		$this->requireDb( 'req_logs' );
		$this->requireDb( 'activity_logs' );
		$this->requireDb( 'activity_logs_meta' );
	}

	/**
	 * A day with a block on a trusted visitor, a Log-only hit and a change made from the log reads back as the report
	 * the API is sent, with nothing from outside the day.
	 */
	public function test_a_day_of_hits_and_changes_is_read_into_the_report() :void {
		$this->requireController();
		$today = new \DateTimeImmutable( 'today', \wp_timezone() );
		$now = \time();
		$this->insertCounter( 'fwr:942100:block:editor', 1, $now );
		$this->insertCounter( 'fwr:941100:log:anon', 4, $now );
		$this->insertCounter( 'fwr:941100:log:anon', 2, $now );
		$this->insertCounter( 'fwr:941100:log:anon', 9, $today->modify( '-1 day' )->getTimestamp() );
		$this->insertCounter( 'firewall_block', 1, $now );

		$this->insertLog( 'firewall_block', [
			'rule_id'  => '942100',
			'action'   => 'block',
			'path'     => '/my-account/jane',
			'param'    => 'password',
			'arg'      => 'password',
			'visitor'  => 'editor',
			'captcha'  => 'none',
			'standing' => 'normal',
		] );
		$changeId = $this->insertLog( 'firewall_rule_changed', [
			'rule_id'        => '942100',
			'change'         => 'allow_param',
			'path'           => '/my-account/jane',
			'param'          => 'password',
			'action'         => '',
			'false_positive' => 'Y',
		] );
		$this->insertLog( 'firewall_rule_changed', [ 'rule_id' => '942100', 'change' => 'none', 'path' => '/', 'param' => '' ] );

		$report = ( new DayReport() )->build( $today );

		$this->assertSame( 1, $report[ 'format' ] );
		$this->assertSame( $today->format( 'Y-m-d' ), $report[ 'date' ] );
		$this->assertMatchesRegularExpression( '#^[0-9a-f-]{36}$#', $report[ 'install' ] );
		$this->assertEqualsCanonicalizing( [
			[ 'rule' => 942100, 'action' => 'block', 'level' => 'editor', 'hits' => 1 ],
			[ 'rule' => 941100, 'action' => 'log', 'level' => 'anon', 'hits' => 6 ],
		], $report[ 'rules' ] );
		$this->assertSame( [
			[ 'rule' => 942100, 'action' => 'block', 'path' => Reduce::PAGE, 'param' => 'password', 'requests' => 1, 'trusted' => 1, 'attack' => 0 ],
		], $report[ 'places' ] );
		$this->assertFalse( $report[ 'placesTruncated' ] );
		$this->assertSame( [
			[ 'id' => $changeId, 'rule' => 942100, 'change' => 'allow_param', 'path' => Reduce::PAGE, 'param' => 'password', 'action' => null ],
		], $report[ 'changes' ] );
		$this->assertSame( [ 'plugin', 'php', 'wp', 'enabled', 'schema', 'sequence', 'source', 'selfTest', 'killSwitch' ], \array_keys( $report[ 'site' ] ) );
	}

	/**
	 * Switched on part way through a day, the reports start from the next whole day, whenever the cron last ran.
	 */
	public function test_switching_on_reports_passes_over_the_rest_of_today() :void {
		$opts = $this->requireController()->opts;
		$original = $this->snapshotSelectedOptions( [ 'fw_rules_reports', 'fw_rules_state' ] );
		$opts->optSet( 'fw_rules_reports', 'N' )->optSet( 'fw_rules_state', [ 'reports_sent_to' => '2020-01-01' ] )->store();

		$opts->optSet( 'fw_rules_reports', 'Y' )->store();

		$today = ( new \DateTimeImmutable( '@'.Services::Request()->ts() ) )
			->setTimezone( \wp_timezone() )
			->format( 'Y-m-d' );
		$this->assertSame( $today, $opts->optGet( 'fw_rules_state' )[ 'reports_sent_to' ] );
		$this->restoreSelectedOptions( $original );
	}

	private function insertCounter( string $event, int $count, int $createdAt ) :void {
		$dbh = self::con()->db_con->events;
		$record = $dbh->getRecord();
		$record->event = $event;
		$record->count = $count;
		$record->created_at = $createdAt;
		$dbh->getQueryInserter()->insert( $record );
	}

	private function insertLog( string $event, array $meta ) :int {
		$logId = TestDataFactory::insertActivityLog( $event );
		foreach ( $meta as $key => $value ) {
			TestDataFactory::insertActivityLogMeta( $logId, $key, $value );
		}
		return $logId;
	}
}
