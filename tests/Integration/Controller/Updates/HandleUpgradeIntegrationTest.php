<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Controller\Updates;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\OptsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\OptionsCorrections;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Updates\HandleUpgrade;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\ScanStatus;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\ScanActionVO;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

class HandleUpgradeIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'scans' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'oldAlertSettings' )]
	public function test_alerts_migrate_before_cron_and_survive_the_scheduled_upgrade( string $frequency, string $instant ) :void {
		$this->enablePremiumCapabilities( [ 'instant_alerts' ] );
		$con = self::con();
		$original = $con->opts;
		try {
			$legacy = new OptsHandler();
			$legacy->mod_opts_all = [
				'version' => '22.5.2',
				'values' => [
					'free' => [
						'license_data' => $original->optGet( 'license_data' ),
						'license_activated_at' => $original->optGet( 'license_activated_at' ),
						'frequency_alert' => $frequency,
						'frequency_info' => 'weekly',
						'instant_alert_vulnerabilities' => 'disabled',
						'instant_alert_admin_login' => 'email',
						'instant_alert_hidden_plugins' => 'disabled',
						'instant_alert_admins' => 'disabled',
						'instant_alert_filelocker' => 'disabled',
						'xfer_excluded' => [ 'frequency_alert', 'frequency_info' ],
					],
					'pro' => [ 'instant_alert_vulnerabilities' => $instant ],
				],
			];
			$con->opts = $legacy;
			$this->assertTrue( $con->opts->optHasAccess( 'instant_alert_admins' ) );
			$expected = $frequency === 'disabled' ? 'disabled' : 'email';
			$this->assertSame( $expected, $con->opts->optGet( 'scan_alert_core' ) );
			$this->assertSame( $expected, $con->opts->optGet( 'scan_alert_malware' ) );
			$this->assertSame( $frequency === 'disabled' ? $instant : 'email', $con->opts->optGet( 'scan_alert_vulnerabilities' ) );
			$this->assertSame( 'disabled', $con->opts->optGet( 'scan_alert_abandoned' ) );
			$this->assertSame( 'email', $con->opts->optGet( 'instant_alert_admin_login' ) );
			$this->assertSame( 'disabled', $con->opts->optGet( 'instant_alert_hidden_plugins' ) );
			$this->assertSame( 'disabled', $con->opts->optGet( 'instant_alert_admins' ) );
			$this->assertContains( 'scan_alert_themes', $con->opts->optGet( 'xfer_excluded' ) );
			$con->opts->optSet( 'scan_alert_abandoned', 'email' )->store();
			$con->opts = new OptsHandler();
			( new OptionsCorrections() )->runUpgradeMigrations( '22.5.2' );
			$this->assertSame( 'email', $con->opts->optGet( 'scan_alert_abandoned' ) );
			$this->assertSame( $expected, $con->opts->optGet( 'scan_alert_plugins' ) );
			$this->assertSame( 'weekly', $con->opts->optGet( 'frequency_info' ) );
		}
		finally {
			$con->opts = $original;
		}
	}

	public static function oldAlertSettings() :array {
		return [
			'daily' => [ 'daily', 'disabled' ],
			'weekly' => [ 'weekly', 'email' ],
			'vulnerabilities only' => [ 'disabled', 'email' ],
			'no alerts' => [ 'disabled', 'disabled' ],
		];
	}

	#[\PHPUnit\Framework\Attributes\Group( 'database-transaction-exception' )]
	public function testScheduledWorkerWidensScanMetaAndPreservesLargeEligibilityPayloads() :void {
		$this->runWithSeededCronPreservationCheck(
			$this->requireController()->prefix( 'integration-test-handle-upgrade-cron-owner' ),
			function () :void {
				$con = $this->requireController();
				$schema = $con->db_con->scans->getTableSchema();
				$table = $schema->table;
				$targetDefinition = $schema->enumerateColumns()[ 'meta' ];
				$previousVersion = $con->cfg->previous_version;
				$previousPersistRequired = $con->cfg->persist_required;
				$configStoreKey = 'aptoweb_controller_'.\substr( \hash( 'md5', \get_class( $con ) ), 0, 6 );
				$configStoreSnapshot = Services::WpGeneral()->getOption( $configStoreKey );
				$committedScanIDs = [];
				$cronSnapshot = null;
				$hook = $con->prefix( 'plugin-upgrade' );
				global $wpdb;

				$this->runWithPersistentDatabaseMutation(
					function () use ( $con, $table, $hook, $wpdb, &$committedScanIDs, &$cronSnapshot ) :void {
						$cronSnapshot = $this->snapshotCronArray();
						$this->requireDb( 'scans' );
						$this->assertSame( 'mediumtext', $this->scanMetaColumnType( $table ) );
						$this->assertNotFalse( $wpdb->query(
							"ALTER TABLE `{$table}` MODIFY COLUMN `meta` text NOT NULL COMMENT 'Scan Meta Info';"
						) );
						$smallScanID = $this->insertScanWithMeta( [
							'coverage_families' => [ ScanActionVO::COVERAGE_FAMILY_PLUGIN_INTEGRITY ],
							'fixture'           => 'preserve-me',
						] );
						$committedScanIDs[] = $smallScanID;

						$this->runUpgradeWorker( $hook );
						$this->assertSame( 'mediumtext', $this->scanMetaColumnType( $table ) );
						$smallRecord = $con->db_con->scans->getQuerySelector()->byId( $smallScanID );
						$this->assertSame( 'preserve-me', $smallRecord->meta[ 'fixture' ] ?? null );

						$eligibility = [];
						for ( $i = 0; $i < 1400; $i++ ) {
							$eligibility[ \sprintf( 'large/plugin-%04d.php', $i ) ] = [
								'version'             => \str_repeat( (string)( $i % 10 ), 64 ),
								'comparison_eligible' => $i % 2 === 0,
							];
						}
						$action = ( new ScanActionVO() )->applyFromArray( [
							'scan'       => 'afs',
							'scope_type' => 'full',
							'scope_key'  => '',
							'coverage_families' => [ ScanActionVO::COVERAGE_FAMILY_PLUGIN_INTEGRITY ],
							'asset_snapshot_eligibility' => [
								'plugin' => $eligibility,
								'theme'  => [],
							],
						] );
						$largeRecord = $this->newScanRecordWithMeta( $action->getRawData() );
						$largeRaw = $largeRecord->getRawData();
						$this->assertArrayHasKey( 'meta', $largeRaw );
						$this->assertGreaterThan( 65535, \strlen( (string)$largeRaw[ 'meta' ] ) );
						$this->assertTrue( $con->db_con->scans->getQueryInserter()->insert( $largeRecord ) );
						$largeScanID = (int)$GLOBALS[ 'wpdb' ]->insert_id;
						$committedScanIDs[] = $largeScanID;
						$largeRecord = $con->db_con->scans->getQuerySelector()->byId( $largeScanID );
						$rehydrated = ( new ScanActionVO() )->applyFromArray( $largeRecord->meta );
						$this->assertTrue( $rehydrated->hasValidAssetSnapshotEligibility() );
						$this->assertSame( $action->asset_snapshot_eligibility, $rehydrated->asset_snapshot_eligibility );

						$alters = [];
						$queryFilter = $this->captureScanMetaAlters( $table, $alters );
						try {
							$this->runUpgradeWorker( $hook );
						}
						finally {
							\remove_filter( 'query', $queryFilter );
						}
						$this->assertSame( [], $alters );

						$this->assertNotFalse( $wpdb->query(
							"ALTER TABLE `{$table}` MODIFY COLUMN `meta` longtext NOT NULL COMMENT 'Scan Meta Info';"
						) );
						$alters = [];
						$queryFilter = $this->captureScanMetaAlters( $table, $alters );
						try {
							$this->runUpgradeWorker( $hook );
						}
						finally {
							\remove_filter( 'query', $queryFilter );
						}
						$this->assertSame( [], $alters );
						$this->assertSame( 'longtext', $this->scanMetaColumnType( $table ) );
					},
					function () use ( $con, $table, $targetDefinition, $previousVersion, $previousPersistRequired, $hook, $wpdb, &$committedScanIDs, $configStoreKey, $configStoreSnapshot, &$cronSnapshot ) :void {
						\remove_all_actions( $hook );
						if ( $committedScanIDs !== [] ) {
							$ids = \implode( ',', \array_map( 'intval', $committedScanIDs ) );
							$this->assertNotFalse( $wpdb->query( "DELETE FROM `{$table}` WHERE `id` IN ({$ids})" ) );
						}
						$this->assertNotFalse( $wpdb->query( "ALTER TABLE `{$table}` MODIFY COLUMN `meta` {$targetDefinition};" ) );
						if ( $configStoreSnapshot === false ) {
							Services::WpGeneral()->deleteOption( $configStoreKey );
						}
						else {
							Services::WpGeneral()->updateOption( $configStoreKey, $configStoreSnapshot );
						}
						$con->cfg->previous_version = $previousVersion;
						$con->cfg->persist_required = $previousPersistRequired;
						if ( \is_array( $cronSnapshot ) ) {
							$this->restoreCronArray( $cronSnapshot );
						}
					}
				);
			}
		);
	}

	private function runUpgradeWorker( string $hook ) :void {
		$con = self::con();
		\remove_all_actions( $hook );
		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		\do_action( $hook, '0.0.1' );
	}

	/**
	 * @param array<string,mixed> $meta
	 */
	private function insertScanWithMeta( array $meta ) :int {
		$record = $this->newScanRecordWithMeta( $meta );
		$this->assertTrue( self::con()->db_con->scans->getQueryInserter()->insert( $record ) );
		return (int)$GLOBALS[ 'wpdb' ]->insert_id;
	}

	/**
	 * @param array<string,mixed> $meta
	 */
	private function newScanRecordWithMeta( array $meta ) :object {
		$record = self::con()->db_con->scans->getRecord();
		$record->scan = 'afs';
		$record->status = ScanStatus::COMPLETED;
		$record->scope_type = 'full';
		$record->scope_key = '';
		$record->run_trigger = 'manual';
		$record->started_at = Services::Request()->ts() - 10;
		$record->last_process_at = Services::Request()->ts();
		$record->ready_at = Services::Request()->ts() - 10;
		$record->finished_at = Services::Request()->ts();
		$record->meta = $meta;
		return $record;
	}

	private function scanMetaColumnType( string $table ) :string {
		global $wpdb;
		$column = $wpdb->get_row(
			"SHOW COLUMNS FROM `{$table}` WHERE `Field`='meta';",
			\ARRAY_A
		);
		return \strtolower( (string)( $column[ 'Type' ] ?? '' ) );
	}

	private function captureScanMetaAlters( string $table, array &$alters ) :callable {
		$queryFilter = static function ( string $query ) use ( $table, &$alters ) :string {
			if ( \stripos( $query, "ALTER TABLE `{$table}` MODIFY COLUMN `meta`" ) !== false ) {
				$alters[] = $query;
			}
			return $query;
		};
		\add_filter( 'query', $queryFilter );
		return $queryFilter;
	}
}
