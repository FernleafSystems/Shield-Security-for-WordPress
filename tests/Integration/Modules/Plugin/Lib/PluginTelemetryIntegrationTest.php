<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\Plugin\Lib;

use Carbon\Carbon;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\PluginTelemetry;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class PluginTelemetryIntegrationTest extends ShieldIntegrationTestCase {

	private array $originalOptions = [];

	public function set_up() {
		parent::set_up();

		$this->requireDb( 'events' );
		$this->originalOptions = $this->snapshotSelectedOptions( [
			'importexport_masterurl',
			'api_namespace_exclusions',
			'blockdown_cfg',
			'admin_access_timeout',
			'fw_rule_allows',
		] );
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->originalOptions );
		parent::tear_down();
	}

	public function test_sensitive_options_are_excluded_from_telemetry_options_payload() :void {
		$con = $this->requireController();
		$masterUrl = 'https://audit-sensitive-master.example.com';
		$apiNamespace = 'audit-sensitive-api-namespace';
		$blockdownSlug = 'audit-sensitive-blockdown';
		$timeout = 37;

		$con->opts
			->optSet( 'importexport_masterurl', $masterUrl )
			->optSet( 'api_namespace_exclusions', [ $apiNamespace ] )
			->optSet( 'blockdown_cfg', [ 'slug' => $blockdownSlug ] )
			->optSet( 'admin_access_timeout', $timeout )
			->store();

		$options = ( new PluginTelemetry() )->collectTrackingData()[ 'options' ] ?? [];

		$this->assertArrayNotHasKey( 'importexport_masterurl', $options );
		$this->assertArrayNotHasKey( 'api_namespace_exclusions', $options );
		$this->assertArrayNotHasKey( 'blockdown_cfg', $options );
		$this->assertStringNotContainsString( $masterUrl, \json_encode( $options ) ?: '' );
		$this->assertStringNotContainsString( $apiNamespace, \json_encode( $options ) ?: '' );
		$this->assertStringNotContainsString( $blockdownSlug, \json_encode( $options ) ?: '' );

		$this->assertArrayHasKey( 'admin_access_timeout', $options );
		$this->assertSame( $timeout, (int)$options[ 'admin_access_timeout' ] );
	}

	/**
	 * The firewall rules report to the AptoWeb API under their own consent rules, so none of their state, settings or
	 * per-rule counters go to ShieldNET.
	 */
	public function test_firewall_rule_settings_and_counters_are_left_out_of_telemetry() :void {
		$con = $this->requireController();
		$con->opts->optSet( 'fw_rule_allows', [ [ 'rule' => 942100, 'path' => '/wp-login.php', 'param' => 'log' ] ] )->store();
		$this->insertEvent( 'fwr:942100:block:anon', 3, \time() );

		$data = ( new PluginTelemetry() )->collectTrackingData();

		foreach ( [ 'fw_rule_allows', 'fw_rule_overrides', 'fw_rules_state' ] as $opt ) {
			$this->assertArrayNotHasKey( $opt, $data[ 'options' ] ?? [] );
		}
		$this->assertArrayNotHasKey( 'fwr:942100:block:anon', $data[ 'events' ][ 'stats' ] ?? [] );
	}

	public function test_compaction_preserves_lifetime_event_totals() :void {
		$event = 'reporting_telemetry_total';
		$day = Carbon::create( 2026, 6, 22, 0, 0, 0, 'UTC' );
		$this->insertEvent( $event, 13, ( clone $day )->addHour()->timestamp );
		$this->insertEvent( $event, 17, ( clone $day )->addHours( 2 )->timestamp );
		$before = ( new PluginTelemetry() )->collectTrackingData()[ 'events' ][ 'stats' ][ $event ] ?? null;
		$this->assertSame( 2, self::con()->db_con->events->getQuerySelector()->filterByEvent( $event )->count() );

		$this->assertTrue( self::con()->db_con->events->compactBoundary(
			$day->timestamp,
			( clone $day )->endOfDay()->timestamp
		) );
		$after = ( new PluginTelemetry() )->collectTrackingData()[ 'events' ][ 'stats' ][ $event ] ?? null;

		$this->assertSame( 30, $before );
		$this->assertSame( $before, $after );
		$this->assertSame( 1, self::con()->db_con->events->getQuerySelector()->filterByEvent( $event )->count() );
	}

	private function insertEvent( string $event, int $count, int $createdAt ) :void {
		$dbh = self::con()->db_con->events;
		$record = $dbh->getRecord();
		$record->event = $event;
		$record->count = $count;
		$record->created_at = $createdAt;
		$dbh->getQueryInserter()->insert( $record );
	}
}
