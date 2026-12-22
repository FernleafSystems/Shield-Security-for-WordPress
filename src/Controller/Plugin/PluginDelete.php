<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin;

use FernleafSystems\Wordpress\Plugin\Core\Databases\Base\Handler;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	CompiledStore,
	NetworkOption,
	RuleSetStore
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\ObservationStore;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Database\CleanDatabases;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Email\NotificationEmail;
use FernleafSystems\Wordpress\Plugin\Shield\Events\ConsolidateAllEvents;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\FileLockerController;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\ScansBlockedCheck;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcuts;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Malware\NoiseRules;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;
use FernleafSystems\Wordpress\Services\Services;

class PluginDelete {

	use PluginControllerConsumer;

	public function run() {
		$this->deleteDatabases();
		$this->deleteTmpDir();
		$this->deleteOptions();
	}

	private function deleteOptions() {

		self::con()->comps->asset_coordinator->deleteState();
		NetworkOption::delete( self::con()->prefix( NoiseRules::OPTION ) );
		// The firewall rule sets kept beside the settings. The compiled set's files went with the temporary directory.
		NetworkOption::delete( self::con()->prefix( RuleSetStore::OPTION ) );
		NetworkOption::delete( self::con()->prefix( CompiledStore::OPTION ) );
		self::con()->opts->delete();
		// After the settings: on a reset, deleting them marks the site's status as changed.
		self::con()->comps->site_query->deleteState();
		( new ObservationStore() )->deleteAll();
		( new SidebarShortcuts() )->deleteAll();
		// Each person's settings and two-factor details kept in WordPress's own user meta, for every user.
		\delete_metadata( 'user', 0, self::con()->prefix( 'meta' ), '', true );
		// The legacy version marker that older releases kept beside it.
		\delete_metadata( 'user', 0, self::con()->prefix( 'meta-version' ), '', true );

		foreach (
			[
				'icwp-wpsf-cs_auths',
				'icwp-wpsf-rules',
				self::con()->prefix( 'ip_rules_cache', '_' ),
			] as $opt
		) {
			Services::WpGeneral()->deleteOption( $opt );
		}
		\delete_option( self::con()->prefix( ConsolidateAllEvents::CURSOR_OPTION ) );
		\delete_option( self::con()->prefix( CleanDatabases::LOGS_CLEANED_AT_OPTION ) );
		\delete_option( self::con()->prefix( FileLockerController::ANALYSIS_STARTED_AT_OPTION ) );
		\delete_transient( self::con()->prefix( ConsolidateAllEvents::GUARD_TRANSIENT ) );
		\delete_transient( NotificationEmail::FAILURES_TRANSIENT );
		\delete_transient( self::con()->prefix( ScansBlockedCheck::LOOPBACK_TRANSIENT, '_' ) );

		foreach ( [
			self::con()->prefix( 'ip_rules_cache_'.\FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules\IpRulesCache::GROUP_NO_RULES, '_' ),
			self::con()->prefix( 'ip_rules_cache_'.\FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules\IpRulesCache::GROUP_COLLECTIONS, '_' ),
		] as $transient ) {
			Transient::Delete( $transient );
		}
	}

	private function deleteTmpDir() {
		$path = self::con()->cache_dir_handler->dir();
		if ( !empty( $path ) ) {
			Services::WpFs()->deleteDir( $path );
		}
	}

	private function deleteDatabases() {
		$dbCon = self::con()->db_con;

		$builtInTablesToDelete = \array_unique( \array_map(
			function ( $dbh ) {
				/** @var $dbh Handler */
				$dbh::GetTableReadyCache()->setReady( $dbh->getTableSchema(), false );
				return $dbh->getTableSchema()->table;
			},
			[
				// Order is critical
				$dbCon->activity_logs_meta,
				$dbCon->activity_logs,
				$dbCon->activity_snapshots,
				$dbCon->scan_results,
				$dbCon->scan_result_item_meta,
				$dbCon->scan_result_items,
				$dbCon->scan_items,
				$dbCon->scans,
				$dbCon->file_locker,
				$dbCon->malware_chunks,
				$dbCon->malware,
				$dbCon->crowdsec_signals,
				$dbCon->bot_signals,
				$dbCon->ip_rules,
				$dbCon->mfa,
				$dbCon->req_logs,
				$dbCon->user_meta,
				$dbCon->ip_meta,
				$dbCon->ips,
				$dbCon->events,
				$dbCon->reports,
				$dbCon->rules,
				$dbCon->import_export_sites,
				$dbCon->import_export_profiles,
			]
		) );

		/**
		 * Always signal to the DB Service that any data we may have retained about DB table readiness is purged.
		 */
		Services::WpDb()->doDropTable( \implode( '`,`', $builtInTablesToDelete ) );
		$dbCon->reset();
	}
}
