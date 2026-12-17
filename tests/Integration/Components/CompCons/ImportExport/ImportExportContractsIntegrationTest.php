<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Components\CompCons\ImportExport;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\LoadIpRules;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportProfiles\Ops\Handler as ProfilesDB;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportSites\Ops\{
	Handler as SitesDB,
	Record as SiteRecord
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionRoutingController;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginImportExport_Export as PluginImportExportExportAction;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules\AddRule;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcuts;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcutMenu;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Export;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\{
	ObservationStore,
	SyncObservation
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Import;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\ImportExportController;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\NetworkInviteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\ProfileRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\{
	SiteRepository,
	SyncSiteUrlValidator
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Support\CurrentRequestFixture;
use FernleafSystems\Wordpress\Services\Services;
use PHPUnit\Framework\Attributes\DataProvider;

class ImportExportContractsIntegrationTest extends ShieldIntegrationTestCase {

	use CurrentRequestFixture;

	private const SLAVE_URL = 'https://slave.example.com';
	private const SLAVE_IMPORT_ID = 'shi280-slave-import-id';
	private const MANUAL_PUBLIC_URL = 'https://93.184.216.71/manual-public-slave';
	private const UNKNOWN_PUBLIC_URL = 'https://93.184.216.72/unknown-sync-site';
	private const MANUAL_PRIVATE_URL = 'https://10.0.0.25/manual-private-slave';
	private const LEGACY_PRIVATE_URL = 'https://10.0.0.26/legacy-private-slave';
	private const EXPORT_PRIVATE_URL = 'https://10.0.0.27/export-private-slave';
	private const PROFILE_PUBLIC_URL = 'https://93.184.216.75/profile-slave';
	private const PROFILE_NETWORK_URL = 'https://93.184.216.76/profile-network-slave';
	private const PROFILE_ORPHAN_URL = 'https://93.184.216.77/profile-orphan-slave';

	private array $optionsSnapshot = [];
	private array $requestSnapshot = [];
	private array $tempFiles = [];

	public function set_up() {
		parent::set_up();
		$this->enablePremiumCapabilities( [ 'import_export_level_1', 'import_export_level_2', 'scan_file_locker' ] );
		$this->requireDb( 'ip_rules' );
		$this->requireDb( 'ips' );
		$this->requireDb( ProfilesDB::DB_KEY );
		$this->requireDb( SitesDB::DB_KEY );
		$this->requestSnapshot = $this->snapshotCurrentRequestState();
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [
			'importexport_enable',
			'importexport_masterurl',
			'importexport_whitelist',
			'importexport_secretkey',
			'importexport_secretkey_expires_at',
			'importexport_handshake_expires_at',
			'importexport_pending_network_invites',
			'importexport_network_invite_block_until',
			'importexport_sites_migrated_at',
			'import_id',
			'import_url_ids',
			'enable_email_authentication',
			'email_can_send_verified_at',
			'email_can_send_verification_sent_at',
			'xfer_excluded',
			'display_plugin_badge',
			'visitor_address_source',
			'enable_tracking',
			'enable_logger',
			'frequency_alert',
			'scan_alert_core',
			'scan_alert_malware',
			'scan_alert_vulnerabilities',
			'scan_alert_abandoned',
			'scan_alert_plugins',
			'scan_alert_themes',
			'frequency_info',
			'file_locker',
			'fw_rule_overrides',
			'fw_rule_allows',
			'fw_rules_state',
		] );
		$this->requireController()->opts->optSet( 'importexport_enable', 'Y' )->store();
	}

	public function tear_down() {
		foreach ( $this->tempFiles as $path ) {
			if ( \is_string( $path ) && \file_exists( $path ) ) {
				@\unlink( $path );
			}
		}
		if ( !empty( $this->requestSnapshot ) ) {
			$this->restoreCurrentRequestState( $this->requestSnapshot );
		}
		$this->restoreSelectedOptions( $this->optionsSnapshot );
		parent::tear_down();
	}

	public function test_import_export_enable_option_gates_controller() :void {
		$con = $this->requireController();
		$probe = new ImportExportControllerContractProbe();

		$con->opts->optSet( 'importexport_enable', 'N' )->store();
		$this->assertTrue( $probe->canRunForTest() );

		$con->opts->optSet( 'importexport_enable', 'Y' )->store();
		$this->assertTrue( $probe->canRunForTest() );

		$this->disablePremiumCapabilities();
		$con->opts->optSet( 'importexport_enable', 'N' )->store();
		$this->assertFalse( $probe->canRunForTest() );

		$con->cfg->rebuilt = true;
		$this->assertFalse( $probe->canRunForTest() );
	}

	public function test_export_payload_contains_machine_contract_and_ignores_import_exclusions() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_enable', 'Y' )
			->optSet( 'importexport_masterurl', 'https://portable-master.example.com/path' )
			->optSet( 'import_id', 'local-import-id' )
			->optSet( 'import_url_ids', [ 'local-hash' => 'local-url-id' ] )
			->optSet( 'importexport_sites_migrated_at', 1712620810 )
			->optSet( 'importexport_handshake_expires_at', 1712620820 )
			->optSet( 'importexport_secretkey_expires_at', 1712620830 )
			->optSet( 'display_plugin_badge', 'light' )
			->optSet( 'visitor_address_source', 'REMOTE_ADDR' )
			->optSet( 'enable_tracking', 'Y' )
			->optSet( 'enable_logger', 'N' )
			->optSet( NetworkInviteRepository::OPTION_KEY, [
				\hash( 'sha256', 'https://93.184.216.91/pending-master' ) => [
					'id'         => \hash( 'sha256', 'https://93.184.216.91/pending-master' ),
					'master_url' => 'https://93.184.216.91/pending-master',
					'created_at' => 1712620800,
					'updated_at' => 1712620800,
				],
			] )
			->optSet( NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY, 1713225600 )
			->optSet( 'xfer_excluded', [ 'enable_tracking' ] )
			->store();

		$export = ( new Export() )->getExportData();

		foreach ( [ 'site_url', 'exported_at', 'exported_date', 'slug', 'version', 'options', 'ip_rules' ] as $key ) {
			$this->assertArrayHasKey( $key, $export );
		}
		$this->assertIsString( $export[ 'site_url' ] );
		$this->assertIsInt( $export[ 'exported_at' ] );
		$this->assertIsString( $export[ 'exported_date' ] );
		$this->assertSame( 'wp-simple-firewall', $export[ 'slug' ] );
		$this->assertIsString( $export[ 'version' ] );
		$this->assertIsArray( $export[ 'options' ] );
		$this->assertIsArray( $export[ 'ip_rules' ] );
		$this->assertArrayHasKey( 'display_plugin_badge', $export[ 'options' ] );
		$this->assertArrayHasKey( 'visitor_address_source', $export[ 'options' ] );
		$this->assertSame( 'light', $export[ 'options' ][ 'display_plugin_badge' ] );
		$this->assertSame( 'REMOTE_ADDR', $export[ 'options' ][ 'visitor_address_source' ] );
		// Options import exclusions only protect this site's settings from imports, so the export still includes them.
		$this->assertSame( 'Y', $export[ 'options' ][ 'enable_tracking' ] );
		$this->assertArrayNotHasKey( 'enable_logger', $export[ 'options' ] );
		$this->assertArrayNotHasKey( 'xfer_excluded', $export[ 'options' ] );
		$this->assertArrayNotHasKey( NetworkInviteRepository::OPTION_KEY, $export[ 'options' ] );
		$this->assertArrayNotHasKey( NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY, $export[ 'options' ] );
		foreach ( [
			'import_id',
			'import_url_ids',
			'importexport_sites_migrated_at',
			'importexport_pending_network_invites',
			'importexport_handshake_expires_at',
			'importexport_secretkey_expires_at',
		] as $key ) {
			$this->assertArrayNotHasKey( $key, $export[ 'options' ] );
		}
		$this->assertSame( 'Y', $export[ 'options' ][ 'importexport_enable' ] );
		$this->assertSame( 'https://portable-master.example.com/path', $export[ 'options' ][ 'importexport_masterurl' ] );
	}

	public function test_disabled_secret_export_returns_silently_without_option_or_registry_mutation() :void {
		$con = $this->requireController();
		$url = 'https://93.184.216.81/disabled-secret';
		$con->opts
			->optSet( 'importexport_enable', 'N' )
			->optSet( 'importexport_secretkey', '' )
			->optSet( 'importexport_secretkey_expires_at', 0 )
			->optSet( 'importexport_sites_migrated_at', 0 )
			->optSet( 'importexport_whitelist', [ $url ] )
			->store();
		$before = $this->currentOptionValues( [
			'importexport_secretkey',
			'importexport_secretkey_expires_at',
			'importexport_sites_migrated_at',
			'importexport_whitelist',
		] );

		$this->assertExportSilentRejection( [
			'url'    => $url,
			'secret' => 'disabled-secret',
		] );

		$this->assertSame( $before, $this->currentOptionValues( \array_keys( $before ) ) );
		$this->assertNull( ( new SiteRepository() )->findByUrl( $url, true ) );
	}

	public function test_disabled_import_id_export_returns_silently_without_row_mutation() :void {
		$url = 'https://93.184.216.82/disabled-import-id';
		$repo = new SiteRepository();
		$row = $this->seedActiveSyncSite( $url, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$before = $repo->findById( $row->id, true )->getRawData();
		$this->requireController()->opts->optSet( 'importexport_enable', 'N' )->store();

		$this->assertExportSilentRejection( [
			'url' => $url,
			'id'  => self::SLAVE_IMPORT_ID,
		] );

		$this->assertSame( $before, $repo->findById( $row->id, true )->getRawData() );
	}

	public function test_disabled_no_id_export_returns_silently_without_handshake_or_row_mutation() :void {
		$url = 'https://93.184.216.83/disabled-handshake';
		$repo = new SiteRepository();
		$row = $this->seedActiveSyncSite( $url, SitesDB::SOURCE_MANUAL );
		$before = $repo->findById( $row->id, true )->getRawData();
		$handshakeRequests = 0;
		$filter = static function ( $preempt ) use ( &$handshakeRequests ) {
			$handshakeRequests++;
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter );
		$this->requireController()->opts->optSet( 'importexport_enable', 'N' )->store();

		try {
			$this->assertExportSilentRejection( [
				'url' => $url,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter );
		}

		$this->assertSame( 0, $handshakeRequests );
		$this->assertSame( $before, $repo->findById( $row->id, true )->getRawData() );
	}

	public function test_unavailable_remote_export_returns_silently() :void {
		$this->disablePremiumCapabilities();

		$this->assertExportSilentRejection( [
			'url'    => 'https://93.184.216.84/unavailable',
			'secret' => 'unavailable-secret',
		] );
	}

	public function test_disabled_sync_does_not_disable_local_export_data() :void {
		$this->requireController()->opts->optSet( 'importexport_enable', 'N' )->store();

		$export = ( new Export() )->getExportData();

		$this->assertArrayHasKey( 'options', $export );
		$this->assertIsArray( $export[ 'options' ] );
	}

	public function test_firewall_exceptions_transfer_by_file_but_stay_out_of_sync_exports() :void {
		$overrides = [ 942100 => 'log' ];
		$allows = [ [ 'rule' => 942100, 'path' => '/products', 'param' => 'q' ] ];
		$opts = $this->requireController()->opts;
		$opts->optSet( 'display_plugin_badge', 'dark' )
			->optSet( 'fw_rule_overrides', $overrides )
			->optSet( 'fw_rule_allows', $allows )
			->store();

		$export = new Export();
		$profile = ( new ProfileRepository() )->ensureDefaultProfile();
		$this->assertNotNull( $profile );
		$options = $export->getExportDataForProfile( $profile )[ 'options' ];
		$this->assertSame( 'dark', $options[ 'display_plugin_badge' ] );
		$this->assertArrayNotHasKey( 'fw_rule_overrides', $options );
		$this->assertArrayNotHasKey( 'fw_rule_allows', $options );
		$this->assertArrayNotHasKey( 'fw_rules_state', $options );

		$file = $this->writeTempFile( \implode( "\n", $export->toStandardArray() ) );
		$opts->optSet( 'fw_rule_overrides', [] )->optSet( 'fw_rule_allows', [] )->store();
		( new Import() )->fromFile( $file );
		$this->assertSame( $overrides, $opts->optGet( 'fw_rule_overrides' ) );
		$this->assertSame( $allows, $opts->optGet( 'fw_rule_allows' ) );
	}

	public function test_missing_sync_profile_does_not_fall_back_to_local_settings() :void {
		$this->expectException( \RuntimeException::class );
		( new Export() )->getExportDataForProfile( null );
	}

	public function test_network_export_uses_default_profile_values_and_profile_exclusions() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'display_plugin_badge', 'light' )
			->optSet( 'visitor_address_source', 'REMOTE_ADDR' )
			->optSet( 'enable_tracking', 'Y' )
			->optSet( 'importexport_sites_migrated_at', 1 )
			->store();

		$repo = new ProfileRepository();
		$profile = $repo->ensureDefaultProfile();
		$this->assertNotEmpty( $profile );
		$this->assertTrue( $repo->saveOptionValues( $profile, [
			'display_plugin_badge'   => 'disabled',
			'visitor_address_source' => 'AUTO_DETECT_IP',
			'enable_tracking'        => 'N',
		] ) );
		$this->assertTrue( $repo->setOptionIncluded( $profile, 'enable_tracking', false ) );
		$row = $this->seedActiveSyncSite( self::PROFILE_PUBLIC_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$this->assertSame( $profile->id, $row->profile_ref );

		$payload = $this->captureExportJson( [
			'url' => self::PROFILE_PUBLIC_URL,
			'id'  => self::SLAVE_IMPORT_ID,
		] );

		$this->assertExportJsonPayload( $payload );
		$this->assertSame( 'disabled', $payload[ 'data' ][ 'options' ][ 'display_plugin_badge' ] );
		$this->assertSame( 'AUTO_DETECT_IP', $payload[ 'data' ][ 'options' ][ 'visitor_address_source' ] );
		$this->assertArrayNotHasKey( 'enable_tracking', $payload[ 'data' ][ 'options' ] );
		$this->assertSame( 'light', $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertSame( 'REMOTE_ADDR', $con->opts->optGet( 'visitor_address_source' ) );
		$this->assertSame( 'Y', $con->opts->optGet( 'enable_tracking' ) );
	}

	public function test_sidebar_shortcuts_are_visible_but_read_only_outside_security_admin() :void {
		$this->loginAsAdministrator();
		$menu = new SidebarShortcutMenu();
		$store = new SidebarShortcuts();
		$store->replaceSynced( [ 'reports:list' ] );
		$this->assertTrue( $store->change( 'add', 'configure:login', $menu->destinations() ) );
		$view = $menu->build( 'tools', 'importexport' );
		$this->assertSame( [], $view[ 'choices' ] );
		$this->assertSame( '', $view[ 'action' ] );
		$this->assertFalse( $view[ 'sharing' ] );
		$items = \json_decode( $view[ 'items' ], true, 512, \JSON_THROW_ON_ERROR );
		$this->assertSame( [ false, true ], \array_column( $items, 'synced' ) );

		$this->setSecurityAdminContext();
		$this->assertSame( [ 'tools:debug' ], \array_keys( $menu->build( 'tools', 'debug' )[ 'choices' ] ) );
		$this->assertSame( [ 'tools:importexport', 'import:network_sync', 'import:file' ],
			\array_keys( $menu->build( 'tools', 'importexport' )[ 'choices' ] ) );
	}

	public function test_shortcut_icons_distinguish_pages_from_tabs_before_and_after_saving() :void {
		$this->setSecurityAdminContext();
		$menu = new SidebarShortcutMenu();
		$choices = $menu->build( 'tools', 'importexport' )[ 'choices' ];
		$icons = [ $choices[ 'tools:importexport' ][ 'icon' ], $choices[ 'import:file' ][ 'icon' ] ];
		$this->assertNotSame( $icons[ 0 ], $icons[ 1 ] );

		$store = new SidebarShortcuts();
		$destinations = $menu->destinations();
		$store->change( 'add', 'tools:importexport', $destinations );
		$store->replaceSynced( [ 'import:file' ] );
		$this->assertSame( $icons, \array_column( $menu->items( $destinations ), 'icon' ) );
	}

	public function test_sidebar_shortcuts_are_opt_in_for_network_only_and_do_not_relay_another_master() :void {
		$repo = new ProfileRepository();
		$profile = $repo->ensureDefaultProfile();
		$store = new SidebarShortcuts();
		$destinations = ( new SidebarShortcutMenu() )->destinations();
		$this->assertTrue( $store->change( 'add', 'import:file', $destinations ) );
		$store->replaceSynced( [ 'reports:list' ] );
		$export = new Export();
		$this->assertSame( [], $export->getExportDataForProfile( $profile )[ 'sidebar_shortcuts' ] );
		$this->assertTrue( $repo->saveOptionValues( $profile, [], null, true ) );
		$this->assertTrue( $repo->defaultProfileSharesShortcuts() );
		$this->assertSame( [ 'import:file' ], $export->getExportDataForProfile( $profile )[ 'sidebar_shortcuts' ] );
		$this->assertArrayNotHasKey( 'sidebar_shortcuts', $export->getExportData() );
		$this->assertTrue( $repo->saveOptionValues( $profile, [], null, false ) );
		$this->assertSame( [], $export->getExportDataForProfile( $profile )[ 'sidebar_shortcuts' ] );
	}

	public function test_network_bypass_sharing_requires_a_saved_profile_opt_in() :void {
		$con = $this->requireController();
		$con->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$ip = '10.22.33.45';
		( new AddRule() )->setIP( $ip )->toManualWhitelist( 'network test' );
		$repo = new ProfileRepository();
		$profile = $repo->ensureDefaultProfile();
		$this->seedActiveSyncSite( self::PROFILE_PUBLIC_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$pull = fn() => $this->captureExportJson( [
			'url' => self::PROFILE_PUBLIC_URL,
			'id'  => self::SLAVE_IMPORT_ID,
		] )[ 'data' ];

		$this->assertArrayNotHasKey( 'ip_rules', $pull() );
		$this->assertTrue( $repo->saveOptionValues( $profile, [], true ) );
		$shared = $pull();
		$this->assertContains( $ip, \array_column( $shared[ 'ip_rules' ], 'ip' ) );
		$this->assertArrayNotHasKey( 'include_ip_rules', $shared[ 'options' ] );
		$this->assertTrue( $repo->saveOptionValues( $profile, [], false ) );
		$this->assertArrayNotHasKey( 'ip_rules', $pull() );
	}

	public function test_first_network_enrollment_uses_default_profile_values_and_assigns_profile_ref() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'display_plugin_badge', 'light' )
			->optSet( 'visitor_address_source', 'REMOTE_ADDR' )
			->optSet( 'enable_tracking', 'Y' )
			->optSet( 'importexport_sites_migrated_at', 1 )
			->store();

		$repo = new ProfileRepository();
		$profile = $repo->ensureDefaultProfile();
		$this->assertNotEmpty( $profile );
		$this->assertTrue( $repo->saveOptionValues( $profile, [
			'display_plugin_badge'   => 'disabled',
			'visitor_address_source' => 'AUTO_DETECT_IP',
			'enable_tracking'        => 'N',
		] ) );
		$this->assertTrue( $repo->setOptionIncluded( $profile, 'enable_tracking', false ) );

		$payload = $this->captureExportJson( [
			'url'     => self::PROFILE_NETWORK_URL,
			'id'      => self::SLAVE_IMPORT_ID,
			'secret'  => $con->comps->import_export->getImportExportSecretKey(),
			'network' => 'Y',
		] );

		$this->assertExportJsonPayload( $payload );
		$this->assertSame( 'disabled', $payload[ 'data' ][ 'options' ][ 'display_plugin_badge' ] );
		$this->assertSame( 'AUTO_DETECT_IP', $payload[ 'data' ][ 'options' ][ 'visitor_address_source' ] );
		$this->assertArrayNotHasKey( 'enable_tracking', $payload[ 'data' ][ 'options' ] );
		$row = ( new SiteRepository() )->findByUrl( self::PROFILE_NETWORK_URL );
		$this->assertInstanceOf( SiteRecord::class, $row );
		$this->assertSame( self::SLAVE_IMPORT_ID, $row->import_id );
		$this->assertSame( $profile->id, $row->profile_ref );
		$this->assertSame( 'light', $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertSame( 'REMOTE_ADDR', $con->opts->optGet( 'visitor_address_source' ) );
		$this->assertSame( 'Y', $con->opts->optGet( 'enable_tracking' ) );
	}

	public function test_network_export_repairs_orphaned_profile_ref_to_default_profile() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'display_plugin_badge', 'light' )
			->optSet( 'visitor_address_source', 'REMOTE_ADDR' )
			->optSet( 'enable_tracking', 'Y' )
			->optSet( 'importexport_sites_migrated_at', 1 )
			->store();

		$profileRepo = new ProfileRepository();
		$profile = $profileRepo->ensureDefaultProfile();
		$this->assertNotEmpty( $profile );
		$this->assertTrue( $profileRepo->saveOptionValues( $profile, [
			'display_plugin_badge'   => 'disabled',
			'visitor_address_source' => 'AUTO_DETECT_IP',
			'enable_tracking'        => 'N',
		] ) );
		$this->assertTrue( $profileRepo->setOptionIncluded( $profile, 'enable_tracking', false ) );

		$siteRepo = new SiteRepository();
		$row = $this->seedActiveSyncSite( self::PROFILE_ORPHAN_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$orphanProfileRef = $profile->id + 10000;
		$this->requireController()->db_con->import_export_sites->getQueryUpdater()->updateById( $row->id, [
			'profile_ref' => $orphanProfileRef,
		] );
		$this->assertSame( $orphanProfileRef, $siteRepo->findById( $row->id, true )->profile_ref );

		$payload = $this->captureExportJson( [
			'url' => self::PROFILE_ORPHAN_URL,
			'id'  => self::SLAVE_IMPORT_ID,
		] );

		$this->assertExportJsonPayload( $payload );
		$this->assertSame( 'disabled', $payload[ 'data' ][ 'options' ][ 'display_plugin_badge' ] );
		$this->assertSame( 'AUTO_DETECT_IP', $payload[ 'data' ][ 'options' ][ 'visitor_address_source' ] );
		$this->assertArrayNotHasKey( 'enable_tracking', $payload[ 'data' ][ 'options' ] );
		$this->assertSame( $profile->id, $siteRepo->findById( $row->id, true )->profile_ref );
	}

	public function test_file_import_and_export_need_the_file_capability() :void {
		$con = $this->requireController();
		$con->opts->optSet( 'display_plugin_badge', 'light' )->store();
		$file = $this->writeTempFile( \implode( "\n", ( new Export() )->toStandardArray() ) );
		$con->opts->optSet( 'display_plugin_badge', 'disabled' )->store();
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );

		$this->assertThrows( fn() => ( new Export() )->toStandardArray() );
		$this->assertThrows( fn() => ( new Import() )->fromFile( $file, true ) );
		$this->assertFileExists( $file );
		$this->assertSame( 'disabled', $con->opts->optGet( 'display_plugin_badge' ) );
	}

	public function test_import_from_site_needs_the_sync_capability() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_enable', 'N' )
			->optSet( 'importexport_masterurl', '' )
			->store();
		$this->enablePremiumCapabilities( [ 'import_export_level_1' ] );
		$requests = 0;
		$countRequests = static function () use ( &$requests ) {
			$requests++;
			return new \WP_Error( 'test_no_network' );
		};
		\add_filter( 'pre_http_request', $countRequests );

		try {
			$this->assertThrows( fn() => ( new Import() )->fromSite( 'https://93.184.216.80/master', \str_repeat( 'a', 40 ), true ) );
		}
		finally {
			\remove_filter( 'pre_http_request', $countRequests );
		}

		$this->assertSame( 0, $requests );
		$this->assertSame( '', $con->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_standard_file_import_applies_transferable_options_respects_exclusions_and_deletes_file() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'display_plugin_badge', 'light' )
			->optSet( 'visitor_address_source', 'REMOTE_ADDR' )
			->optSet( 'enable_tracking', 'Y' )
			->optSet( 'xfer_excluded', [] )
			->store();

		$file = $this->writeTempFile( \implode( "\n", ( new Export() )->toStandardArray() ) );

		$con->opts
			->optSet( 'display_plugin_badge', 'disabled' )
			->optSet( 'visitor_address_source', 'AUTO_DETECT_IP' )
			->optSet( 'enable_tracking', 'N' )
			->optSet( 'xfer_excluded', [ 'enable_tracking' ] )
			->store();
		$this->captureShieldEvents();

		( new Import() )->fromFile( $file, true );

		$this->assertFileDoesNotExist( $file );
		$this->assertSame( 'light', $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertSame( 'REMOTE_ADDR', $con->opts->optGet( 'visitor_address_source' ) );
		$this->assertSame( 'N', $con->opts->optGet( 'enable_tracking' ) );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'options_imported' ) );
	}

	public function test_importing_old_alert_settings_honours_local_exclusions_and_exports_new_choices() :void {
		$opts = self::con()->opts;
		$opts->optSet( 'scan_alert_core', 'email' )
			 ->optSet( 'scan_alert_malware', 'email' )
			 ->optSet( 'scan_alert_abandoned', 'email' )
			 ->optSet( 'xfer_excluded', [ 'scan_alert_core' ] )->store();
		$data = ( new Export() )->getExportData();
		$data[ 'options' ] = [ 'frequency_alert' => 'disabled', 'instant_alert_vulnerabilities' => 'email' ];
		$file = $this->writeTempFile( "# legacy alerts\n".\wp_json_encode( $data ) );
		( new Import() )->fromFile( $file, true );
		$this->assertSame( 'email', $opts->optGet( 'scan_alert_core' ) );
		$export = ( new Export() )->getExportData()[ 'options' ];
		$this->assertSame( 'email', $export[ 'scan_alert_vulnerabilities' ] );
		$this->assertSame( 'disabled', $export[ 'scan_alert_malware' ] );
		$this->assertSame( 'disabled', $export[ 'scan_alert_abandoned' ] );
		$this->assertSame( 'email', $export[ 'scan_alert_core' ] );
		$this->assertArrayNotHasKey( 'frequency_alert', $export );
		$this->assertArrayNotHasKey( 'instant_alert_vulnerabilities', $export );
	}

	public function test_file_import_migrates_an_hourly_summary_frequency_to_daily() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'frequency_info', 'monthly' )
			->optSet( 'xfer_excluded', [] )
			->store();
		$export = ( new Export() )->getExportData();
		$export[ 'options' ][ 'frequency_info' ] = 'hourly';
		$file = $this->writeTempFile( \implode( "\n", [
			'# hourly report migration fixture',
			\wp_json_encode( $export ),
		] ) );
		$this->captureShieldEvents();

		( new Import() )->fromFile( $file, true );

		$this->assertFileDoesNotExist( $file );
		$this->assertSame( 'daily', $con->opts->optGet( 'frequency_info' ) );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'options_imported' ) );
	}

	public function test_import_enabling_email_authentication_does_not_send_verification_mail() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'enable_email_authentication', 'Y' )
			->optSet( 'email_can_send_verified_at', 0 )
			->optSet( 'email_can_send_verification_sent_at', 0 )
			->optSet( 'xfer_excluded', [] )
			->store();
		$export = ( new Export() )->getExportData();

		$con->opts
			->optSet( 'enable_email_authentication', 'N' )
			->optSet( 'email_can_send_verified_at', 0 )
			->optSet( 'email_can_send_verification_sent_at', 0 )
			->store();

		$mails = [];
		$capture = static function ( $pre, array $atts ) use ( &$mails ) :bool {
			$mails[] = $atts;
			return true;
		};
		\add_filter( 'pre_wp_mail', $capture, 10, 2 );

		try {
			$file = $this->writeTempFile( \implode( "\n", [
				'# email 2fa import fixture',
				\wp_json_encode( $export ),
			] ) );

			( new Import() )->fromFile( $file, true );
		}
		finally {
			\remove_filter( 'pre_wp_mail', $capture, 10 );
		}

		$this->assertSame( 'Y', $con->opts->optGet( 'enable_email_authentication' ) );
		$this->assertSame( 0, $con->opts->optGet( 'email_can_send_verified_at' ) );
		$this->assertSame( 0, $con->opts->optGet( 'email_can_send_verification_sent_at' ) );
		$this->assertCount( 0, $mails );
	}

	public function test_invalid_file_inputs_fail_without_changing_options() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'display_plugin_badge', 'disabled' )
			->optSet( 'visitor_address_source', 'AUTO_DETECT_IP' )
			->optSet( 'enable_tracking', 'N' )
			->store();

		$missing = $this->writeTempFile( 'temporary' );
		@\unlink( $missing );

		foreach ( [
			$missing,
			$this->writeTempFile( '' ),
			$this->writeTempFile( "# comment only\nnot-json" ),
			$this->writeTempFile( "{not-json" ),
		] as $path ) {
			$this->assertFileImportFailsWithoutOptionChanges( $path );
		}
	}

	public function test_file_import_rejects_scalar_options_without_mutating_rules() :void {
		$ip = '10.22.33.45';
		$this->resetIpCaches();
		$this->assertCount( 0, $this->loadManualBypassRulesForIp( $ip ) );
		$file = $this->writeTempFile( (string)\wp_json_encode( [
			'options'  => 'not-an-array',
			'ip_rules' => [
				[
					'type'  => $this->requireController()->db_con->ip_rules::T_MANUAL_BYPASS,
					'ip'    => $ip,
					'label' => 'must not be imported',
				],
			],
		] ) );

		try {
			( new Import() )->fromFile( $file, true );
			$this->fail( 'Expected scalar import options to be rejected.' );
		}
		catch ( \Exception $e ) {
			$this->resetIpCaches();
			$this->assertCount( 0, $this->loadManualBypassRulesForIp( $ip ) );
		}
	}

	public function test_file_import_prevalidates_processed_rules_before_option_mutation() :void {
		$con = $this->requireController();
		$ip = '10.22.33.46';
		$con->opts
			->optSet( 'display_plugin_badge', 'disabled' )
			->optSet( 'xfer_excluded', [] )
			->store();
		$this->resetIpCaches();
		$this->assertCount( 0, $this->loadManualBypassRulesForIp( $ip ) );
		$file = $this->writeTempFile( (string)\wp_json_encode( [
			'options'  => [
				'display_plugin_badge' => 'light',
			],
			'ip_rules' => [
				[
					'type'  => $con->db_con->ip_rules::T_MANUAL_BYPASS,
					'ip'    => $ip,
					'label' => [ 'not-a-string' ],
				],
			],
		] ) );

		try {
			( new Import() )->fromFile( $file, true );
			$this->fail( 'Expected malformed processed IP rule to be rejected.' );
		}
		catch ( \Exception $e ) {
			$this->resetIpCaches();
			$this->assertSame( 'disabled', $con->opts->optGet( 'display_plugin_badge' ) );
			$this->assertCount( 0, $this->loadManualBypassRulesForIp( $ip ) );
		}
	}

	public function test_file_upload_rejects_malformed_upload_record() :void {
		$files = $_FILES;
		$adminBypass = '__return_true';
		\add_filter( $this->requireController()->prefix( 'bypass_is_plugin_admin' ), $adminBypass );
		$this->applyCurrentRequestState(
			[ 'REQUEST_METHOD' => 'POST' ],
			[],
			[ 'confirm' => 'Y' ],
			[ 'is_security_admin' => true ]
		);
		$_FILES = [ 'import_file' => new \stdClass() ];

		try {
			( new Import() )->fromFileUpload( [ 'confirm' => 'Y' ] );
			$this->fail( 'Expected malformed upload metadata to be rejected.' );
		}
		catch ( \Exception $e ) {
			$this->assertStringContainsString( 'select a file', $e->getMessage() );
		}
		finally {
			$_FILES = $files;
			\remove_filter( $this->requireController()->prefix( 'bypass_is_plugin_admin' ), $adminBypass );
		}
	}

	public function test_file_upload_uses_nested_error_before_importing_file() :void {
		$files = $_FILES;
		$adminBypass = '__return_true';
		\add_filter( $this->requireController()->prefix( 'bypass_is_plugin_admin' ), $adminBypass );
		$file = $this->writeTempFile( (string)\wp_json_encode( [
			'options'  => [],
			'ip_rules' => [],
		] ) );
		$this->applyCurrentRequestState(
			[ 'REQUEST_METHOD' => 'POST' ],
			[],
			[ 'confirm' => 'Y' ],
			[ 'is_security_admin' => true ]
		);
		$_FILES = [
			'import_file' => [
				'tmp_name' => $file,
				'error'    => \UPLOAD_ERR_PARTIAL,
				'size'     => \filesize( $file ),
			],
		];

		try {
			( new Import() )->fromFileUpload( [ 'confirm' => 'Y' ] );
			$this->fail( 'Expected the nested upload error to reject the file.' );
		}
		catch ( \Exception $e ) {
			$this->assertStringContainsString( 'Uploading of file failed', $e->getMessage() );
			$this->assertFileExists( $file );
		}
		finally {
			$_FILES = $files;
			\remove_filter( $this->requireController()->prefix( 'bypass_is_plugin_admin' ), $adminBypass );
		}
	}

	public function test_import_rejects_malformed_multiple_select_without_losing_current_value() :void {
		$con = $this->requireController();
		$con->opts->optSet( 'file_locker', [ 'wpconfig' ] )->store();
		$this->assertSame( [ 'wpconfig' ], $con->opts->optGet( 'file_locker' ) );
		$export = ( new Export() )->getExportData();
		$export[ 'options' ][ 'file_locker' ] = [ 'root_index', [ 'wpconfig' ] ];
		$file = $this->writeTempFile( (string)\wp_json_encode( $export ) );

		( new Import() )->fromFile( $file, true );

		$this->assertSame( [ 'wpconfig' ], $con->opts->optGet( 'file_locker' ) );
	}

	public function test_exported_manual_bypass_rules_are_imported_for_exported_ip() :void {
		$con = $this->requireController();
		$ip = '10.22.33.44';
		$sourceRecord = ( new AddRule() )
			->setIP( $ip )
			->toManualWhitelist( 'source bypass' );

		$export = ( new Export() )->getExportData();
		$this->assertNotEmpty( $export[ 'ip_rules' ] );

		$con->db_con->ip_rules->getQueryDeleter()->deleteById( $sourceRecord->id );
		$this->resetIpCaches();
		$this->assertCount( 0, $this->loadManualBypassRulesForIp( $ip ) );

		$file = $this->writeTempFile( \implode( "\n", [
			'# contract fixture',
			\wp_json_encode( $export ),
		] ) );

		( new Import() )->fromFile( $file, true );
		$this->resetIpCaches();

		$rules = $this->loadManualBypassRulesForIp( $ip );
		$this->assertCount( 1, $rules );
		$this->assertSame( $con->db_con->ip_rules::T_MANUAL_BYPASS, $rules[ 0 ]->type );
		$this->assertTrue( $rules[ 0 ]->can_export );
		$this->assertGreaterThan( 0, $rules[ 0 ]->imported_at );
	}

	public function test_export_json_success_path_stores_import_id_and_fires_events() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_whitelist', [] )
			->optSet( 'import_url_ids', [] )
			->optSet( NetworkInviteRepository::OPTION_KEY, $this->pendingNetworkInviteFixture() )
			->optSet( NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY, 1713225600 )
			->optSet( 'importexport_sites_migrated_at', 1 )
			->store();
		$secret = $con->comps->import_export->getImportExportSecretKey();
		$this->captureShieldEvents();

		$addPayload = $this->captureExportJson( [
			'url'     => self::SLAVE_URL,
			'id'      => self::SLAVE_IMPORT_ID,
			'secret'  => $secret,
			'network' => 'Y',
		] );

		$this->assertExportJsonPayload( $addPayload );
		$row = ( new SiteRepository() )->findByUrl( self::SLAVE_URL );
		$this->assertInstanceOf( SiteRecord::class, $row );
		$this->assertSame( self::SLAVE_IMPORT_ID, $row->import_id );
		$this->assertSame( SyncObservation::RESULT_EXPORT_SERVED,
			( new SiteRepository() )->readObservation( $row, SyncObservation::PHASE_EXPORT )[ 'result' ] ?? null );
		$this->assertSame( [], $con->opts->optGet( 'import_url_ids' ) );
		$this->assertSame( [], $con->opts->optGet( 'importexport_whitelist' ) );
		$this->assertSame( [], $con->opts->optGet( NetworkInviteRepository::OPTION_KEY ) );
		$this->assertSame( 1713225600, (int)$con->opts->optGet( NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY ) );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'options_exported' ) );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'whitelist_site_added' ) );

		$removePayload = $this->captureExportJson( [
			'url'     => self::SLAVE_URL,
			'id'      => self::SLAVE_IMPORT_ID,
			'secret'  => $secret,
			'network' => 'N',
		] );

		$this->assertExportJsonPayload( $removePayload );
		$this->assertArrayNotHasKey( 'fw_rule_overrides', $removePayload[ 'data' ][ 'options' ] );
		$this->assertArrayNotHasKey( 'fw_rule_allows', $removePayload[ 'data' ][ 'options' ] );
		$row = ( new SiteRepository() )->findByUrl( self::SLAVE_URL, true );
		$this->assertInstanceOf( SiteRecord::class, $row );
		$this->assertSame( SitesDB::STATUS_DELETED, $row->status );
		$this->assertSame( [], $con->opts->optGet( 'importexport_whitelist' ) );
		$this->assertCount( 2, $this->getCapturedEventsByKey( 'options_exported' ) );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'whitelist_site_removed' ) );
	}

	public function test_secret_only_export_preserves_existing_row_diagnostic_observation() :void {
		$con = $this->requireController();
		$con->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$repo = new SiteRepository();
		$row = $this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$priorObservation = SyncObservation::create(
			Services::Request()->ts() - 1,
			SyncObservation::PHASE_EXPORT,
			SyncObservation::RESULT_EXPORT_EXCEPTION,
			SyncObservation::VERIFICATION_ESTABLISHED
		);
		$this->assertTrue( $repo->saveObservation( $row, SyncObservation::PHASE_EXPORT, $priorObservation ) );

		$payload = $this->captureExportJson( [
			'url'    => self::MANUAL_PUBLIC_URL,
			'secret' => $con->comps->import_export->getImportExportSecretKey(),
		] );

		$this->assertExportJsonPayload( $payload );
		$this->assertArrayNotHasKey( 'fw_rule_overrides', $payload[ 'data' ][ 'options' ] );
		$this->assertArrayNotHasKey( 'fw_rule_allows', $payload[ 'data' ][ 'options' ] );
		$fresh = $repo->findById( $row->id, true );
		$this->assertInstanceOf( SiteRecord::class, $fresh );
		$this->assertSame( $priorObservation,
			$repo->readObservation( $fresh, SyncObservation::PHASE_EXPORT ) );
		$this->assertGreaterThan( 0, $fresh->last_export_success_at );
		$this->assertSame( SitesDB::EXPORT_RESULT_SUCCESS, $fresh->last_export_result_code );
	}

	public function test_secret_only_export_without_existing_row_remains_rowless() :void {
		$con = $this->requireController();
		$con->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$url = 'https://93.184.216.71/secret-rowless';
		$con->opts->optSet( 'display_plugin_badge', 'light' )->store();
		$profiles = new ProfileRepository();
		$profile = $profiles->ensureDefaultProfile();
		$this->assertTrue( $profiles->saveOptionValues( $profile, [ 'display_plugin_badge' => 'disabled' ] ) );
		$this->assertTrue( $profiles->setOptionIncluded( $profile, 'enable_tracking', false ) );

		$payload = $this->captureExportJson( [
			'url'    => $url,
			'secret' => $con->comps->import_export->getImportExportSecretKey(),
		] );

		$this->assertExportJsonPayload( $payload );
		$this->assertSame( 'disabled', $payload[ 'data' ][ 'options' ][ 'display_plugin_badge' ] );
		$this->assertArrayNotHasKey( 'enable_tracking', $payload[ 'data' ][ 'options' ] );
		$this->assertArrayNotHasKey( 'ip_rules', $payload[ 'data' ] );
		$this->assertNull( ( new SiteRepository() )->findByUrl( $url, true ) );
	}

	public function test_network_enrollment_existing_row_uses_returned_operation_snapshot() :void {
		$con = $this->requireController();
		$con->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$row = $this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL, 'old-id' );

		$payload = $this->captureExportJson( [
			'url'     => self::MANUAL_PUBLIC_URL,
			'id'      => self::SLAVE_IMPORT_ID,
			'secret'  => $con->comps->import_export->getImportExportSecretKey(),
			'network' => 'Y',
		] );

		$this->assertExportJsonPayload( $payload );
		$fresh = ( new SiteRepository() )->findById( $row->id, true );
		$this->assertSame( self::SLAVE_IMPORT_ID, $fresh->import_id );
		$this->assertSame( SitesDB::QUEUE_IDLE, $fresh->queue_status );
		$this->assertGreaterThan( 0, $fresh->last_export_success_at );
	}

	#[DataProvider( 'provideExportSuccessWriteFailures' )]
	public function test_export_json_success_survives_export_success_write_failure( int $failures ) :void {
		global $wpdb;
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$row = $this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$table = $this->requireController()->db_con->import_export_sites->getTable();
		$attempts = 0;
		$filter = function ( string $query ) use ( $failures, $table, &$attempts ) :string {
			if ( $this->isExportSuccessUpdate( $query, $table ) ) {
				$attempts++;
				if ( $attempts <= $failures ) {
					return 'UPDATE intentionally_invalid_export_success_sql';
				}
			}
			return $query;
		};
		$previousSuppressErrors = $wpdb->suppress_errors( true );
		\add_filter( 'query', $filter, 1000 );
		try {
			$payload = $this->captureExportJson( [
				'url' => self::MANUAL_PUBLIC_URL,
				'id'  => self::SLAVE_IMPORT_ID,
			] );
		}
		finally {
			\remove_filter( 'query', $filter, 1000 );
			$wpdb->suppress_errors( $previousSuppressErrors );
		}

		$this->assertExportJsonPayload( $payload );
		$this->assertSame( 2, $attempts );
		$fresh = ( new SiteRepository() )->findById( $row->id, true );
		if ( $failures === 1 ) {
			$this->assertGreaterThan( 0, $fresh->last_export_success_at );
		}
		else {
			$this->assertSame( 0, $fresh->last_export_success_at );
		}
	}

	public static function provideExportSuccessWriteFailures() :array {
		return [
			'transient failure'  => [ 1 ],
			'persistent failure' => [ 2 ],
		];
	}

	public function test_export_json_succeeds_through_active_sync_site_import_id_without_secret() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );

		$payload = $this->captureExportJson( [
			'url' => 'HTTPS://93.184.216.71:443/manual-public-slave/',
			'id'  => self::SLAVE_IMPORT_ID,
		] );

		$this->assertExportJsonPayload( $payload );
		$fresh = ( new SiteRepository() )->findByUrl( self::MANUAL_PUBLIC_URL );
		$this->assertSame( SyncObservation::RESULT_VERIFICATION_PASSED,
			$fresh->meta[ 'sync_observations' ][ SyncObservation::PHASE_VERIFICATION ][ 'result' ] );
		$this->assertSame( SyncObservation::RESULT_EXPORT_SERVED,
			$fresh->meta[ 'sync_observations' ][ SyncObservation::PHASE_EXPORT ][ 'result' ] );
	}

	public function test_export_json_trailing_slash_only_resolves_same_import_id_site_without_handshake() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$repo = new SiteRepository();
		$validator = new SyncSiteUrlValidator();
		$storedUrl = self::MANUAL_PUBLIC_URL;
		$claimedUrl = $storedUrl.'/';
		$row = $this->seedActiveSyncSite( $storedUrl, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$storedCanonical = $validator->canonicalize( $storedUrl );
		$claimedCanonical = $validator->canonicalize( $claimedUrl );

		$this->assertNotSame( $storedUrl, $claimedUrl );
		$this->assertSame( '/', \substr( $claimedUrl, \strlen( $storedUrl ) ) );
		$this->assertSame( $storedCanonical, $claimedCanonical );
		$this->assertSame( $storedCanonical, $row->url );

		$handshakeRequests = 0;
		$filter = static function ( $preempt, array $args, string $requestUrl ) use ( &$handshakeRequests ) {
			if ( \str_contains( $requestUrl, '93.184.216.71' ) ) {
				$handshakeRequests++;
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$payload = $this->captureExportJson( [
				'url' => $claimedUrl,
				'id'  => self::SLAVE_IMPORT_ID,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->assertExportJsonPayload( $payload );
		$this->assertSame( 0, $handshakeRequests );
		$fresh = $repo->findByUrl( $claimedUrl );
		$this->assertInstanceOf( SiteRecord::class, $fresh );
		$this->assertSame( $row->id, $fresh->id );
		$this->assertSame( $storedCanonical, $fresh->url );
		$this->assertSame( self::SLAVE_IMPORT_ID, $fresh->import_id );
		$this->assertSame( SyncObservation::RESULT_VERIFICATION_PASSED,
			$repo->readObservation( $fresh, SyncObservation::PHASE_VERIFICATION )[ 'result' ] ?? null );
		$this->assertSame( SyncObservation::RESULT_EXPORT_SERVED,
			$repo->readObservation( $fresh, SyncObservation::PHASE_EXPORT )[ 'result' ] ?? null );
	}

	public function test_export_json_one_path_segment_difference_is_unassociated_without_handshake_or_export() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$repo = new SiteRepository();
		$validator = new SyncSiteUrlValidator();
		$storedUrl = self::MANUAL_PUBLIC_URL;
		$claimedUrl = 'https://93.184.216.71/manual-public-neighbor';
		$row = $this->seedActiveSyncSite( $storedUrl, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$storedCanonical = $validator->canonicalize( $storedUrl );
		$claimedCanonical = $validator->canonicalize( $claimedUrl );
		$storedParts = \wp_parse_url( $storedCanonical );
		$claimedParts = \wp_parse_url( $claimedCanonical );
		$this->assertIsArray( $storedParts );
		$this->assertIsArray( $claimedParts );
		$storedSegments = \explode( '/', \trim( $storedParts[ 'path' ], '/' ) );
		$claimedSegments = \explode( '/', \trim( $claimedParts[ 'path' ], '/' ) );
		$before = $row->getRawData();

		$this->assertSame( [ 'path' => $claimedParts[ 'path' ] ], \array_diff_assoc( $claimedParts, $storedParts ) );
		$this->assertSame( [ 'path' => $storedParts[ 'path' ] ], \array_diff_assoc( $storedParts, $claimedParts ) );
		$this->assertCount( 1, $storedSegments );
		$this->assertCount( 1, $claimedSegments );
		$this->assertNotSame( $storedSegments[ 0 ], $claimedSegments[ 0 ] );
		$this->assertSame( $storedCanonical, $row->url );
		$this->assertNull( $repo->findByUrl( $claimedCanonical ) );

		$handshakeRequests = 0;
		$filter = static function ( $preempt, array $args, string $requestUrl ) use ( &$handshakeRequests ) {
			if ( \str_contains( $requestUrl, '93.184.216.71' ) ) {
				$handshakeRequests++;
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$this->assertExportSilentRejection( [
				'url' => $claimedUrl,
				'id'  => self::SLAVE_IMPORT_ID,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->assertSame( 0, $handshakeRequests );
		$this->assertNull( $repo->findByUrl( $claimedCanonical ) );
		$fresh = $repo->findById( $row->id, true );
		$this->assertInstanceOf( SiteRecord::class, $fresh );
		$this->assertSame( $before, $fresh->getRawData() );
		$this->assertSame( $storedCanonical, $fresh->url );
		$this->assertNull( $repo->readObservation( $fresh, SyncObservation::PHASE_EXPORT ) );
		$observation = ( new ObservationStore() )->readUnassociatedRejection();
		$this->assertIsArray( $observation );
		$this->assertSame( [ 'observed_at', 'phase', 'result', 'verification' ], \array_keys( $observation ) );
		$this->assertSame( SyncObservation::PHASE_VERIFICATION, $observation[ 'phase' ] );
		$this->assertSame( SyncObservation::RESULT_NO_AUTHORIZED_ROW, $observation[ 'result' ] );
		$this->assertSame( SyncObservation::VERIFICATION_FAILED, $observation[ 'verification' ] );
	}

	public function test_export_json_no_id_legacy_sync_site_learns_import_id_after_handshake() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$row = $this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL );
		$handshakeRequests = 0;
		$filter = static function ( $preempt, array $args, string $url ) use ( &$handshakeRequests ) {
			if ( \str_contains( $url, '93.184.216.71' ) ) {
				$handshakeRequests++;
				return [
					'headers'  => [],
					'body'     => \wp_json_encode( [ 'success' => true ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$payload = $this->captureExportJson( [
				'url' => self::MANUAL_PUBLIC_URL,
				'id'  => self::SLAVE_IMPORT_ID,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->assertExportJsonPayload( $payload );
		$this->assertSame( 1, $handshakeRequests );
		$this->assertSame( self::SLAVE_IMPORT_ID, ( new SiteRepository() )->findById( $row->id, true )->import_id );
	}

	/**
	 * What a pull that's cut off (the client gave up, so LiteSpeed stopped PHP) leaves behind, read at the moment the
	 * master calls the client back and at the moment the export is being built, where it's interrupted.
	 */
	public function test_export_json_keeps_import_id_confirmed_by_handshake_when_the_pull_is_cut_off() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$row = ( new SiteRepository() )->upsertPendingClientSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL, false );
		$atHandshake = null;
		$handshake = static function ( $preempt, array $args, string $url ) use ( &$atHandshake, $row ) {
			if ( !\str_contains( $url, '93.184.216.71' ) ) {
				return $preempt;
			}
			$atHandshake = ( new SiteRepository() )->findById( $row->id, true );
			return [
				'headers'  => [],
				'body'     => \wp_json_encode( [ 'success' => true ] ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};
		$atCutOff = null;
		$cutOff = static function () use ( &$atCutOff, $row ) :bool {
			$atCutOff = ( new SiteRepository() )->findById( $row->id, true );
			throw new \RuntimeException( 'cut-off-sentinel' );
		};
		\add_filter( 'pre_http_request', $handshake, 10, 3 );
		\add_filter( 'shield/export_include_ip_rules', $cutOff );

		try {
			$this->captureExportJson( [
				'url' => self::MANUAL_PUBLIC_URL,
				'id'  => self::SLAVE_IMPORT_ID,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $handshake, 10 );
			\remove_filter( 'shield/export_include_ip_rules', $cutOff );
		}

		// The pull already shows as made, should the call back be where it's cut off.
		$this->assertInstanceOf( SiteRecord::class, $atHandshake );
		$this->assertGreaterThan( 0, $atHandshake->last_export_request_at );
		$this->assertInstanceOf( SiteRecord::class, $atCutOff );
		$this->assertSame( 0, $atCutOff->last_export_success_at );
		$this->assertSame( self::SLAVE_IMPORT_ID, $atCutOff->import_id );
		$this->assertSame( $row->queue_status, $atCutOff->queue_status );
	}

	public function test_export_json_no_id_export_source_scopes_callback_to_stored_trusted_target() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$repo = new SiteRepository();
		$row = $this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_EXPORT );
		$storedUrl = $row->url;
		$targetHost = (string)\wp_parse_url( $storedUrl, \PHP_URL_HOST );
		$observed = [];
		$filter = static function ( $preempt, array $args, string $requestUrl ) use ( &$observed, $storedUrl, $targetHost ) {
			if ( \str_starts_with( $requestUrl, $storedUrl ) ) {
				$observed[] = [
					'canonical_target' => ( new SyncSiteUrlValidator() )->canonicalize( $requestUrl ),
					'reject_unsafe_urls' => $args[ 'reject_unsafe_urls' ] ?? null,
					'target_allowed' => \apply_filters( 'http_request_host_is_external', false, $targetHost, $requestUrl ),
					'other_denied' => \apply_filters( 'http_request_host_is_external', false, 'other.example.com', $requestUrl ),
					'other_preserved' => \apply_filters( 'http_request_host_is_external', true, 'other.example.com', $requestUrl ),
				];
				return [
					'headers'  => [],
					'body'     => \wp_json_encode( [ 'success' => true ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$payload = $this->captureExportJson( [
				'url' => 'HTTPS://93.184.216.71:443/manual-public-slave/',
				'id'  => self::SLAVE_IMPORT_ID,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->assertExportJsonPayload( $payload );
		$this->assertSame( [ [
			'canonical_target' => $storedUrl,
			'reject_unsafe_urls' => true,
			'target_allowed' => true,
			'other_denied' => false,
			'other_preserved' => true,
		] ], $observed );
		$this->assertFalse( \apply_filters( 'http_request_host_is_external', false, $targetHost, $storedUrl ) );
		$fresh = $repo->findById( $row->id, true );
		$this->assertSame( self::SLAVE_IMPORT_ID, $fresh->import_id );
		$this->assertSame( SyncObservation::RESULT_VERIFICATION_PASSED,
			$repo->readObservation( $fresh, SyncObservation::PHASE_VERIFICATION )[ 'result' ] ?? null );
		$this->assertSame( SyncObservation::RESULT_EXPORT_SERVED,
			$repo->readObservation( $fresh, SyncObservation::PHASE_EXPORT )[ 'result' ] ?? null );
	}

	public function test_export_json_no_id_export_source_rejects_literal_private_target_before_callback() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$repo = new SiteRepository();
		$row = $this->seedActiveSyncSite( self::EXPORT_PRIVATE_URL, SitesDB::SOURCE_EXPORT );
		$callbackRequests = 0;
		$filter = static function ( $preempt, array $args, string $requestUrl ) use ( &$callbackRequests ) {
			if ( \str_contains( $requestUrl, '10.0.0.27' ) ) {
				$callbackRequests++;
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$this->assertExportSilentRejection( [
				'url' => self::EXPORT_PRIVATE_URL,
				'id'  => self::SLAVE_IMPORT_ID,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->assertSame( 0, $callbackRequests );
		$fresh = $repo->findById( $row->id, true );
		$this->assertSame( '', $fresh->import_id );
		$this->assertSame( SyncObservation::RESULT_TRUSTED_TARGET_VALIDATION_FAILED,
			$repo->readObservation( $fresh, SyncObservation::PHASE_VERIFICATION )[ 'result' ] ?? null );
		$this->assertNull( $repo->readObservation( $fresh, SyncObservation::PHASE_EXPORT ) );
	}

	#[DataProvider( 'provideHandshakeCallbackOutcomes' )]
	public function test_export_json_records_callback_outcome_without_changing_handshake_predicate(
		string $case,
		?string $body,
		int $httpStatus,
		string $expectedResult,
		bool $verified
	) :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$repo = new SiteRepository();
		$row = $this->seedActiveSyncSite(
			"https://93.184.216.71/callback-{$case}",
			SitesDB::SOURCE_MANUAL
		);
		$priorExport = SyncObservation::create(
			Services::Request()->ts() - 1,
			SyncObservation::PHASE_EXPORT,
			SyncObservation::RESULT_EXPORT_EXCEPTION,
			SyncObservation::VERIFICATION_ESTABLISHED
		);
		$this->assertTrue( $repo->saveObservation( $row, SyncObservation::PHASE_EXPORT, $priorExport ) );
		$url = $row->url;
		$filter = static function ( $preempt, array $args, string $requestUrl ) use ( $url, $body, $httpStatus ) {
			if ( \str_starts_with( $requestUrl, $url ) ) {
				return $body === null
					? new \WP_Error( 'transport', 'bounded transport failure' )
					: [
						'headers'  => [],
						'body'     => $body,
						'response' => [
							'code'    => $httpStatus,
							'message' => 'Callback response',
						],
						'cookies'  => [],
						'filename' => null,
					];
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$attempt = $this->captureExportAttempt( [
				'url' => $url,
				'id'  => self::SLAVE_IMPORT_ID,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$fresh = $repo->findById( $row->id, true );
		$verification = $repo->readObservation( $fresh, SyncObservation::PHASE_VERIFICATION );
		$this->assertSame( $expectedResult, $verification[ 'result' ] ?? null );
		$this->assertSame( $verified ? SyncObservation::VERIFICATION_ESTABLISHED : SyncObservation::VERIFICATION_FAILED,
			$verification[ 'verification' ] ?? null );
		$this->assertSame( $body === null ? null : $httpStatus, $verification[ 'http_status' ] ?? null );
		$this->assertSame( $verified ? self::SLAVE_IMPORT_ID : '', $fresh->import_id );
		if ( $verified ) {
			$this->assertTrue( $attempt[ 'terminated' ] );
			$this->assertCapturedExportStatus( $attempt );
			$this->assertIsArray( $attempt[ 'payload' ] );
			$this->assertTrue( (bool)( $attempt[ 'payload' ][ 'success' ] ?? false ) );
			$this->assertSame( SyncObservation::RESULT_EXPORT_SERVED,
				$repo->readObservation( $fresh, SyncObservation::PHASE_EXPORT )[ 'result' ] ?? null );
		}
		else {
			$this->assertFalse( $attempt[ 'terminated' ] );
			$this->assertSame( '', \trim( $attempt[ 'output' ] ) );
			$this->assertNull( $attempt[ 'payload' ] );
			$this->assertNull( $attempt[ 'status' ] );
			$this->assertSame( $priorExport, $repo->readObservation( $fresh, SyncObservation::PHASE_EXPORT ) );
		}
	}

	public static function provideHandshakeCallbackOutcomes() :array {
		return [
			'no response'             => [ 'no-response', null, 0, SyncObservation::RESULT_CALLBACK_TRANSPORT_FAILURE, false ],
			'empty response'          => [ 'empty', '', 200, SyncObservation::RESULT_CALLBACK_INVALID_RESPONSE, false ],
			'malformed json'          => [ 'malformed', '{not-json', 200, SyncObservation::RESULT_CALLBACK_INVALID_RESPONSE, false ],
			'json null'               => [ 'null', 'null', 200, SyncObservation::RESULT_CALLBACK_INVALID_RESPONSE, false ],
			'json scalar'             => [ 'scalar', '"value"', 200, SyncObservation::RESULT_CALLBACK_INVALID_RESPONSE, false ],
			'empty array'             => [ 'empty-array', '[]', 200, SyncObservation::RESULT_CALLBACK_DID_NOT_CONFIRM, false ],
			'missing success'         => [ 'missing-success', '{"ready":true}', 200, SyncObservation::RESULT_CALLBACK_DID_NOT_CONFIRM, false ],
			'success null'            => [ 'success-null', '{"success":null}', 200, SyncObservation::RESULT_CALLBACK_DID_NOT_CONFIRM, false ],
			'success false'           => [ 'success-false', '{"success":false}', 200, SyncObservation::RESULT_CALLBACK_DID_NOT_CONFIRM, false ],
			'success string true'     => [ 'success-string', '{"success":"true"}', 200, SyncObservation::RESULT_CALLBACK_DID_NOT_CONFIRM, false ],
			'boolean true over 403'   => [ 'success-true', '{"success":true}', 403, SyncObservation::RESULT_VERIFICATION_PASSED, true ],
		];
	}

	public function test_export_json_row_with_import_id_silently_rejects_missing_id_without_handshake() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$row = $this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$repo = new SiteRepository();
		$before = $repo->findById( $row->id, true );
		$handshakeRequests = 0;
		$filter = static function ( $preempt, array $args, string $url ) use ( &$handshakeRequests ) {
			if ( \str_contains( $url, '93.184.216.71' ) ) {
				$handshakeRequests++;
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$this->assertExportSilentRejection( [
				'url' => self::MANUAL_PUBLIC_URL,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->assertSame( 0, $handshakeRequests );
		$this->assertRefusedPullRecordedWithoutFailure( $before, $repo->findById( $row->id, true ) );
		$this->assertSame( SyncObservation::RESULT_MISSING_ID,
			$repo->readObservation( $repo->findById( $row->id, true ), SyncObservation::PHASE_VERIFICATION )[ 'result' ] );
	}

	public function test_export_json_row_with_import_id_silently_rejects_wrong_id_without_handshake() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$row = $this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$repo = new SiteRepository();
		$before = $repo->findById( $row->id, true );
		$handshakeRequests = 0;
		$filter = static function ( $preempt, array $args, string $url ) use ( &$handshakeRequests ) {
			if ( \str_contains( $url, '93.184.216.71' ) ) {
				$handshakeRequests++;
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$this->assertExportSilentRejection( [
				'url' => self::MANUAL_PUBLIC_URL,
				'id'  => self::SLAVE_IMPORT_ID.'-wrong',
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->assertSame( 0, $handshakeRequests );
		$this->assertRefusedPullRecordedWithoutFailure( $before, $repo->findById( $row->id, true ) );
		$this->assertSame( SyncObservation::RESULT_MISMATCHED_ID,
			$repo->readObservation( $repo->findById( $row->id, true ), SyncObservation::PHASE_VERIFICATION )[ 'result' ] );
	}

	public function test_export_json_silently_rejects_unknown_url() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();

		$this->assertExportSilentRejection( [
			'url' => self::UNKNOWN_PUBLIC_URL,
			'id'  => self::SLAVE_IMPORT_ID,
		] );
		$this->assertSame( SyncObservation::RESULT_NO_AUTHORIZED_ROW,
			( new ObservationStore() )->readUnassociatedRejection()[ 'result' ] );
	}

	public function test_export_json_silently_rejects_invalid_claimed_url_with_bounded_observation() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();

		$this->assertExportSilentRejection( [
			'url' => 'not-a-url',
			'id'  => self::SLAVE_IMPORT_ID,
		] );
		$this->assertSame( SyncObservation::RESULT_INVALID_CLAIMED_URL,
			( new ObservationStore() )->readUnassociatedRejection()[ 'result' ] );
	}

	public function test_export_authorization_is_revoked_after_managed_site_removal() :void {
		$url = 'https://93.184.216.85/revoked-site';
		$repo = new SiteRepository();
		$row = $this->seedActiveSyncSite( $url, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );

		$this->assertExportJsonPayload( $this->captureExportJson( [
			'url' => $url,
			'id'  => self::SLAVE_IMPORT_ID,
		] ) );
		$this->assertSame( 1, $repo->deleteByIds( [ $row->id ] ) );

		$this->assertExportSilentRejection( [
			'url' => $url,
			'id'  => self::SLAVE_IMPORT_ID,
		] );
		$this->assertNull( $repo->findById( $row->id, true ) );
	}

	public function test_export_action_silent_rejection_returns_empty_action_payload() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$this->applyCurrentRequestState( [
			'REQUEST_METHOD' => 'GET',
			'REQUEST_URI'    => '/',
		], [
			'url' => self::UNKNOWN_PUBLIC_URL,
			'id'  => self::SLAVE_IMPORT_ID,
		] );

		$payload = $this->requireController()->action_router->action(
			PluginImportExportExportAction::class,
			[ 'method' => 'json' ],
			ActionRoutingController::ACTION_SHIELD
		)->payload();

		$this->assertSame( [], $payload );
	}

	public function test_export_json_no_id_row_refuses_a_request_without_an_id_before_any_handshake() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$row = $this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL );
		$repo = new SiteRepository();
		$before = $repo->findById( $row->id, true );
		$handshakeRequests = 0;
		$filter = static function ( $preempt, array $args, string $url ) use ( &$handshakeRequests ) {
			if ( \str_contains( $url, '93.184.216.71' ) ) {
				$handshakeRequests++;
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$this->assertExportSilentRejection( [
				'url' => self::MANUAL_PUBLIC_URL,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->assertSame( 0, $handshakeRequests );
		$fresh = $repo->findById( $row->id, true );
		$this->assertSame( '', $fresh->import_id );
		$this->assertRefusedPullRecordedWithoutFailure( $before, $fresh );
	}

	public function test_export_json_no_id_row_asks_the_site_on_every_request() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$row = $this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL );
		$repo = new SiteRepository();
		$handshakeRequests = 0;
		$filter = static function ( $preempt, array $args, string $url ) use ( &$handshakeRequests ) {
			if ( \str_contains( $url, '93.184.216.71' ) ) {
				$handshakeRequests++;
				return [
					'headers'  => [],
					'body'     => \wp_json_encode( [ 'success' => false ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			foreach ( [ 1, 2 ] as $attempt ) {
				$this->assertExportSilentRejection( [
					'url' => self::MANUAL_PUBLIC_URL,
					'id'  => self::SLAVE_IMPORT_ID,
				] );
			}
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->assertSame( 2, $handshakeRequests );
		$this->assertSame( '', $repo->findById( $row->id, true )->import_id );
	}

	public function test_export_json_repeated_valid_export_is_served_each_time() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );

		foreach ( [ 1, 2 ] as $attempt ) {
			$this->assertExportJsonPayload( $this->captureExportJson( [
				'url' => self::MANUAL_PUBLIC_URL,
				'id'  => self::SLAVE_IMPORT_ID,
			] ) );
		}
	}

	public function test_export_json_is_served_while_the_site_waits_for_it() :void {
		$repo = new SiteRepository();
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$row = $this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$this->assertExportJsonPayload( $this->captureExportJson( [
			'url' => self::MANUAL_PUBLIC_URL,
			'id'  => self::SLAVE_IMPORT_ID,
		] ) );

		$this->requireController()->db_con->import_export_sites->getQueryUpdater()->updateById( $row->id, [
			'last_export_success_at' => Services::Request()->ts() - 1,
		] );
		$row = $repo->findById( $row->id, true );
		$this->assertTrue( $repo->startNotificationAttempt( $row, Services::Request()->ts() ) );
		$this->assertSame( 1, $repo->recordNotifyDispatched( $row, 0, Services::Request()->ts() + 600 ) );
		$payload = $this->captureExportJson( [
			'url' => self::MANUAL_PUBLIC_URL,
			'id'  => self::SLAVE_IMPORT_ID,
		] );

		$this->assertExportJsonPayload( $payload );
	}

	public function test_export_json_manual_sync_site_handshake_rejects_unsafe_redirects() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL );
		$handshakeRejectUnsafeFlags = [];
		$filter = static function ( $preempt, array $args, string $url ) use ( &$handshakeRejectUnsafeFlags ) {
			if ( \str_contains( $url, '93.184.216.71' ) ) {
				$handshakeRejectUnsafeFlags[] = $args[ 'reject_unsafe_urls' ] ?? null;
				return [
					'headers'  => [],
					'body'     => \wp_json_encode( [ 'success' => true ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$payload = $this->captureExportJson( [
				'url' => self::MANUAL_PUBLIC_URL,
				'id'  => self::SLAVE_IMPORT_ID,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->assertExportJsonPayload( $payload );
		$this->assertSame( [ true ], $handshakeRejectUnsafeFlags );
	}

	public function test_export_json_rejects_manual_private_sync_site_even_with_matching_import_id() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$row = $this->seedActiveSyncSite( self::MANUAL_PRIVATE_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );

		$this->assertExportSilentRejection( [
			'url' => self::MANUAL_PRIVATE_URL,
			'id'  => self::SLAVE_IMPORT_ID,
		] );
		$row = ( new SiteRepository() )->findById( $row->id, true );
		$this->assertSame( SyncObservation::RESULT_TRUSTED_TARGET_VALIDATION_FAILED,
			( new SiteRepository() )->readObservation( $row, SyncObservation::PHASE_VERIFICATION )[ 'result' ] ?? null );
	}

	public function test_export_json_records_bounded_export_exception_without_leaking_details() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$row = $this->seedActiveSyncSite( self::MANUAL_PUBLIC_URL, SitesDB::SOURCE_MANUAL, self::SLAVE_IMPORT_ID );
		$filter = static function () :bool {
			throw new \RuntimeException( 'bounded export failure' );
		};
		$table = $this->requireController()->db_con->import_export_sites->getTable();
		$successWrites = 0;
		$queryFilter = function ( string $query ) use ( $table, &$successWrites ) :string {
			if ( $this->isExportSuccessUpdate( $query, $table ) ) {
				$successWrites++;
			}
			return $query;
		};
		\add_filter( 'shield/export_include_ip_rules', $filter );
		\add_filter( 'query', $queryFilter, 1000 );

		try {
			$attempt = $this->captureExportAttempt( [
				'url' => self::MANUAL_PUBLIC_URL,
				'id'  => self::SLAVE_IMPORT_ID,
			] );
		}
		finally {
			\remove_filter( 'shield/export_include_ip_rules', $filter );
			\remove_filter( 'query', $queryFilter, 1000 );
		}

		$this->assertTrue( $attempt[ 'terminated' ] );
		$this->assertCapturedExportStatus( $attempt );
		$this->assertFalse( (bool)( $attempt[ 'payload' ][ 'success' ] ?? true ) );
		$this->assertSame( 4, $attempt[ 'payload' ][ 'code' ] ?? null );
		$this->assertStringNotContainsString( 'bounded export failure', $attempt[ 'payload' ][ 'message' ] );
		$fresh = ( new SiteRepository() )->findById( $row->id, true );
		$this->assertSame( SyncObservation::RESULT_VERIFICATION_PASSED,
			( new SiteRepository() )->readObservation( $fresh, SyncObservation::PHASE_VERIFICATION )[ 'result' ] ?? null );
		$observation = ( new SiteRepository() )->readObservation( $fresh, SyncObservation::PHASE_EXPORT );
		$this->assertSame( SyncObservation::RESULT_EXPORT_EXCEPTION, $observation[ 'result' ] ?? null );
		$this->assertSame( SyncObservation::ERROR_REMOTE_EXPORT_EXCEPTION, $observation[ 'error_category' ] ?? null );
		$this->assertSame( 0, $successWrites );
	}

	public function test_export_json_rejects_manual_private_sync_site_before_handshake() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$this->seedActiveSyncSite( self::MANUAL_PRIVATE_URL, SitesDB::SOURCE_MANUAL );
		$outboundPrivateRequests = [];
		$filter = static function ( $preempt, array $args, string $url ) use ( &$outboundPrivateRequests ) {
			if ( \str_contains( $url, '10.0.0.25' ) ) {
				$outboundPrivateRequests[] = $url;
				return [
					'headers'  => [],
					'body'     => \wp_json_encode( [ 'success' => true ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$this->assertExportSilentRejection( [
				'url' => self::MANUAL_PRIVATE_URL,
			] );
		}
		finally {
			\remove_filter( 'pre_http_request', $filter, 10 );
		}

		$this->assertSame( [], $outboundPrivateRequests );
	}

	public function test_export_json_preserves_legacy_private_sync_site_import_id_trust() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$this->seedActiveSyncSite( self::LEGACY_PRIVATE_URL, SitesDB::SOURCE_LEGACY_OPTION, self::SLAVE_IMPORT_ID );

		$payload = $this->captureExportJson( [
			'url' => self::LEGACY_PRIVATE_URL,
			'id'  => self::SLAVE_IMPORT_ID,
		] );

		$this->assertExportJsonPayload( $payload );
	}

	public function test_export_json_preserves_export_source_private_sync_site_import_id_trust() :void {
		$this->requireController()->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$this->seedActiveSyncSite( self::EXPORT_PRIVATE_URL, SitesDB::SOURCE_EXPORT, self::SLAVE_IMPORT_ID );

		$payload = $this->captureExportJson( [
			'url' => self::EXPORT_PRIVATE_URL,
			'id'  => self::SLAVE_IMPORT_ID,
		] );

		$this->assertExportJsonPayload( $payload );
	}

	public function test_export_json_secret_key_trust_bypasses_manual_row_public_guard() :void {
		$con = $this->requireController();
		$con->opts->optSet( 'importexport_sites_migrated_at', 1 )->store();
		$this->seedActiveSyncSite( self::MANUAL_PRIVATE_URL, SitesDB::SOURCE_MANUAL );

		$payload = $this->captureExportJson( [
			'url'    => self::MANUAL_PRIVATE_URL,
			'secret' => $con->comps->import_export->getImportExportSecretKey(),
		] );

		$this->assertExportJsonPayload( $payload );
	}

	public function test_export_json_silently_rejects_when_only_legacy_options_contain_url_after_migration() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_sites_migrated_at', 1 )
			->optSet( 'importexport_whitelist', [ self::SLAVE_URL ] )
			->optSet( 'import_url_ids', [
				\hash( 'md5', self::SLAVE_URL ) => self::SLAVE_IMPORT_ID,
			] )
			->store();

		$this->assertExportSilentRejection( [
			'url' => self::SLAVE_URL,
			'id'  => self::SLAVE_IMPORT_ID,
		] );
	}

	private function assertThrows( callable $call ) :void {
		$thrown = false;
		try {
			$call();
		}
		catch ( \Exception $e ) {
			$thrown = true;
		}
		$this->assertTrue( $thrown );
	}

	private function assertFileImportFailsWithoutOptionChanges( string $path ) :void {
		$before = $this->currentOptionValues( [
			'display_plugin_badge',
			'visitor_address_source',
			'enable_tracking',
		] );

		try {
			( new Import() )->fromFile( $path );
			$this->fail( 'Expected import from invalid file to fail.' );
		}
		catch ( \Exception $e ) {
			$this->assertSame( $before, $this->currentOptionValues( \array_keys( $before ) ) );
		}
	}

	private function assertExportJsonPayload( array $payload ) :void {
		$this->assertArrayHasKey( 'success', $payload );
		$this->assertArrayHasKey( 'code', $payload );
		$this->assertArrayHasKey( 'data', $payload );
		$this->assertTrue( (bool)$payload[ 'success' ] );
		$this->assertSame( 0, $payload[ 'code' ] );
		$this->assertArrayHasKey( 'message', $payload );
		$this->assertIsArray( $payload[ 'data' ] );
		foreach ( [ 'site_url', 'exported_at', 'exported_date', 'slug', 'version', 'options' ] as $key ) {
			$this->assertArrayHasKey( $key, $payload[ 'data' ] );
		}
	}

	private function isExportSuccessUpdate( string $query, string $table ) :bool {
		$successColumn = \strpos( $query, '`last_export_success_at`=' );
		$where = \strpos( $query, ' WHERE ' );
		return \strpos( $query, "UPDATE `{$table}` SET " ) === 0
			   && $successColumn !== false
			   && $where !== false
			   && $successColumn < $where;
	}

	private function assertExportSilentRejection( array $query ) :void {
		$attempt = $this->captureExportAttempt( $query );

		$this->assertFalse( $attempt[ 'terminated' ], 'Expected export request to return silently.' );
		$this->assertSame( '', \trim( $attempt[ 'output' ] ) );
		$this->assertNull( $attempt[ 'payload' ] );
		$this->assertNull( $attempt[ 'status' ] );
	}

	private function assertRefusedPullRecordedWithoutFailure( ?SiteRecord $before, ?SiteRecord $after ) :void {
		$this->assertInstanceOf( SiteRecord::class, $before );
		$this->assertInstanceOf( SiteRecord::class, $after );
		// The pull shows as made, so the site's status can say it was refused rather than never asked.
		$this->assertSame( 0, $before->last_export_request_at );
		$this->assertGreaterThan( 0, $after->last_export_request_at );
		$this->assertSame( $before->last_export_failure_at, $after->last_export_failure_at );
		$this->assertSame( $before->last_export_result_code, $after->last_export_result_code );
		$this->assertSame( $before->last_export_error, $after->last_export_error );
		$this->assertSame( $before->consecutive_failures, $after->consecutive_failures );
	}

	private function assertCapturedExportStatus( array $attempt ) :void {
		if ( $attempt[ 'status' ] === null ) {
			$this->assertTrue( \headers_sent(), 'status_header must only be unavailable after the test runner has sent headers.' );
		}
		else {
			$this->assertSame( $attempt[ 'payload' ][ 'success' ] ? 200 : 500, $attempt[ 'status' ] );
		}
	}

	private function seedActiveSyncSite( string $url, string $source, string $importID = '' ) :SiteRecord {
		$row = ( new SiteRepository() )->upsertActive( $url, $source, $importID );
		$this->assertInstanceOf( SiteRecord::class, $row );
		return $row;
	}

	private function pendingNetworkInviteFixture() :array {
		$url = 'https://93.184.216.92/pending-master';
		$id = \hash( 'sha256', $url );
		return [
			$id => [
				'id'         => $id,
				'master_url' => $url,
				'created_at' => 1712620800,
				'updated_at' => 1712620800,
			],
		];
	}

	private function captureExportJson( array $query ) :array {
		$attempt = $this->captureExportAttempt( $query );

		$this->assertTrue( $attempt[ 'terminated' ], 'Expected export JSON to terminate through wp_die().' );
		$this->assertIsArray( $attempt[ 'payload' ] );
		$this->assertCapturedExportStatus( $attempt );
		return $attempt[ 'payload' ];
	}

	/**
	 * @return array{terminated:bool,output:string,payload:?array,status:?int}
	 */
	private function captureExportAttempt( array $query ) :array {
		$this->applyCurrentRequestState( [
			'REQUEST_METHOD' => 'GET',
			'REQUEST_URI'    => '/',
		], $query );

		$caught = false;
		$status = null;
		$level = \ob_get_level();
		$ajaxFilter = '__return_true';
		$filter = static fn() => static function () :void {
			throw new ImportExportContractsWpDieException();
		};
		\add_filter( 'wp_doing_ajax', $ajaxFilter );
		\add_filter( 'wp_die_ajax_handler', $filter );
		$statusFilter = static function ( string $header, int $code ) use ( &$status ) :string {
			$status = $code;
			return $header;
		};
		\add_filter( 'status_header', $statusFilter, 10, 2 );
		\ob_start();

		try {
			( new Export() )->run( 'json', $query );
		}
		catch ( ImportExportContractsWpDieException $e ) {
			$caught = true;
		}
		finally {
			\remove_filter( 'status_header', $statusFilter, 10 );
			\remove_filter( 'wp_die_ajax_handler', $filter );
			\remove_filter( 'wp_doing_ajax', $ajaxFilter );
			$output = \ob_get_level() > $level ? (string)\ob_get_clean() : '';
		}

		$decoded = \json_decode( \trim( $output ), true );
		return [
			'terminated' => $caught,
			'output'     => $output,
			'payload'    => \is_array( $decoded ) ? $decoded : null,
			'status'     => $status,
		];
	}

	private function writeTempFile( string $content ) :string {
		$path = \tempnam( \sys_get_temp_dir(), 'shi280_' );
		if ( $path === false ) {
			$this->fail( 'Could not create temporary import file.' );
		}
		\file_put_contents( $path, $content );
		$this->tempFiles[] = $path;
		return $path;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function currentOptionValues( array $keys ) :array {
		$con = $this->requireController();
		$values = [];
		foreach ( $keys as $key ) {
			$values[ (string)$key ] = $con->opts->optGet( (string)$key );
		}
		return $values;
	}

	/**
	 * @return \FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\Ops\Record[]
	 */
	private function loadManualBypassRulesForIp( string $ip ) :array {
		$loader = ( new LoadIpRules() )->setIP( $ip );
		$loader->wheres = [
			sprintf( "`ir`.`type`='%s'", $this->requireController()->db_con->ip_rules::T_MANUAL_BYPASS ),
		];
		return \array_values( $loader->select() );
	}
}

class ImportExportControllerContractProbe extends ImportExportController {

	public function canRunForTest() :bool {
		return $this->canRun();
	}
}

class ImportExportContractsWpDieException extends \Error {
}
