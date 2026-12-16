<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionProcessor;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Constants;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginAdmin\PluginAdminPageHandler;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginImportExport_DisconnectMaster;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginImportExport_SetEnabled;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\ImportExport\FormAuthoriseUrls;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\PageImportExport;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\BuildOptionsForDisplay;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportProfiles\Ops\Handler as ProfilesDB;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportSites\Ops\Handler as SitesDB;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\ImportExportController;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\NetworkInviteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\{
	ObservationStore,
	SyncObservation
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ServicesState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Core\Request;

class ImportExportPageRenderContractIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionsSnapshot = [];
	private ?array $servicesSnapshot = null;

	public function set_up() {
		parent::set_up();
		$this->loginAsSecurityAdmin();
		$this->requireDb( ProfilesDB::DB_KEY );
		$this->requireDb( SitesDB::DB_KEY );
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [
			'import_id',
			'importexport_enable',
			'importexport_masterurl',
			'importexport_secretkey',
			'importexport_secretkey_expires_at',
			'importexport_pending_network_invites',
			'importexport_network_invite_block_until',
		] );
		$this->clearDiagnosticOptions();
	}

	public function tear_down() {
		if ( $this->servicesSnapshot !== null ) {
			ServicesState::restore( $this->servicesSnapshot );
		}
		$this->clearDiagnosticOptions();
		$this->restoreSelectedOptions( $this->optionsSnapshot );
		parent::tear_down();
	}

	public function test_render_flags_reflect_file_and_sync_capabilities() :void {
		$this->assertCapabilityFlags( [], false, false, false );
		$this->assertCapabilityFlags( [ 'import_export_level_1' ], true, true, false );
		$this->assertCapabilityFlags( [ 'import_export_level_2' ], true, false, true );
		$this->assertCapabilityFlags( [ 'import_export_level_1', 'import_export_level_2' ], true, true, true );
	}

	public function test_master_url_value_reflects_network_sync_contract() :void {
		$con = $this->requireController();

		$con->opts->optSet( 'importexport_masterurl', '' )->store();
		$this->assertSame( '', $this->renderVars()[ 'network_sync' ][ 'connect' ][ 'form' ][ 'master_site_url_value' ] );

		$con->opts->optSet( 'importexport_masterurl', 'https://master.example.com' )->store();
		$connected = $this->renderVars()[ 'network_sync' ][ 'connect' ][ 'connected' ];
		$this->assertSame( 'master.example.com', $connected[ 'master_host' ] );
		$this->assertArrayNotHasKey( 'master_url', $connected );
	}

	public function test_tabs_contract_uses_two_machine_tabs_and_network_default() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_1', 'import_export_level_2' ] );

		$tabs = $this->renderVars()[ 'import_export_tabs' ];
		$this->assertSame( [ 'network_sync', 'file' ], \array_column( $tabs, 'key' ) );
		$this->assertSame( [ true, false ], \array_column( $tabs, 'is_active' ) );
		$this->assertSame( [ true, true ], \array_column( $tabs, 'is_available' ) );

		$html = ( new PageImportExportContractProbe() )->renderOutputForTest();
		$this->assertStringContainsString( 'data-import-export-tab="network_sync"', $html );
		$this->assertStringContainsString( 'data-import-export-tab="file"', $html );
		$this->assertStringContainsString( 'data-import-export-panel="network_sync"', $html );
		$this->assertStringContainsString( 'data-import-export-panel="file"', $html );
		$this->assertStringNotContainsString( 'data-import-export-tab="network_setup"', $html );
		$this->assertStringNotContainsString( 'data-import-export-tab="sync_sites"', $html );
		$this->assertStringNotContainsString( 'data-import-export-panel="network_setup"', $html );
		$this->assertStringNotContainsString( 'data-import-export-panel="sync_sites"', $html );
		$this->assertStringContainsString( 'id="ImportExportFileForm"', $html );
		$this->assertStringContainsString( 'id="ImportFile"', $html );
		$this->assertStringContainsString( 'id="SubmitForm"', $html );
		$this->assertStringContainsString( 'id="ExportDownload"', $html );
	}

	public function test_file_only_capability_makes_file_the_active_tab() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_1' ] );

		$tabs = $this->renderVars()[ 'import_export_tabs' ];

		$this->assertSame( [ false, true ], \array_column( $tabs, 'is_active' ) );
		$this->assertSame( [ false, true ], \array_column( $tabs, 'is_available' ) );
	}

	public function test_invitation_pause_displays_the_site_local_deadline_only_while_active() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$until = \time() + \HOUR_IN_SECONDS;
		$opts = $this->requireController()->opts;
		$opts->optSet( 'importexport_enable', 'Y' )
			 ->optSet( NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY, $until )->store();
		$deadline = wp_date( 'j M Y, H:i T', $until );
		$this->assertStringContainsString( $deadline, $this->renderVars()[ 'network_sync' ][ 'status' ][ 'summary' ] );
		$opts->optSet( NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY, 0 )->store();
		$this->assertStringNotContainsString( $deadline, $this->renderVars()[ 'network_sync' ][ 'status' ][ 'summary' ] );
	}

	public function test_network_sync_contract_exposes_task_and_connection_modes() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->requireController()->opts
			->optSet( 'importexport_enable', 'Y' )
			->optSet( 'importexport_masterurl', '' )
			->store();

		$networkSync = $this->renderVars()[ 'network_sync' ];

		$this->assertSame( ImportExportController::SYNC_STATE_ENABLED, $networkSync[ 'sync_state' ] );
		$this->assertSame( [ 'clients', 'connect' ], \array_column( $networkSync[ 'tasks' ], 'key' ) );
		$connect = $networkSync[ 'connect' ];
		$this->assertFalse( (bool)$connect[ 'is_connected' ] );
		$this->assertArrayHasKey( 'form', $connect );
		$this->assertArrayNotHasKey( 'connected', $connect );
		$this->assertArrayNotHasKey( 'sync_now', $connect );
		$this->assertSame( [ 'NC', 'Y' ], \array_column( $connect[ 'form' ][ 'import_mode_options' ], 'value' ) );
		foreach ( $connect[ 'form' ][ 'import_mode_options' ] as $option ) {
			$this->assertArrayHasKey( 'action_label', $option );
			$this->assertNotSame( '', $option[ 'action_label' ] );
		}
		$this->assertSame( [ 'trusted', 'key' ], \array_column( $connect[ 'form' ][ 'verification_options' ], 'value' ) );
	}

	public function test_profile_copy_from_master_contract_is_rendered_for_enabled_sync() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->requireController()->opts
			->optSet( 'importexport_enable', 'Y' )
			->store();
		$page = new PageImportExportContractProbe( [ 'sync_profile' => '1' ] );
		$profile = $page->renderDataForTest()[ 'vars' ][ 'network_sync' ][ 'profile' ];
		$this->assertNotEmpty( $profile[ 'form_html' ] );
		$this->assertArrayHasKey( 'copy_from_master', $profile );
		$this->assertSame( 'ImportExportProfileCopyFromMaster', $profile[ 'copy_from_master' ][ 'id' ] );
		$this->assertArrayHasKey( 'confirm_message', $profile[ 'copy_from_master' ] );
		$this->assertArrayHasKey( 'confirm_label', $profile[ 'copy_from_master' ] );
		$this->assertNotSame( '', $profile[ 'copy_from_master' ][ 'confirm_message' ] );
		$this->assertNotSame( '', $profile[ 'copy_from_master' ][ 'confirm_label' ] );

		$html = $page->renderOutputForTest();
		$this->assertStringContainsString( 'id="ImportExportProfileCopyFromMaster"', $html );
		$this->assertStringContainsString( 'data-import-export-profile-copy-from-master="1"', $html );
		$this->assertStringContainsString( 'data-confirm-label=', $html );
	}

	public function test_disconnect_control_appears_only_when_master_url_exists() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$con = $this->requireController();

		$con->opts->optSet( 'importexport_masterurl', '' )->store();
		$connect = $this->renderVars()[ 'network_sync' ][ 'connect' ];
		$this->assertFalse( (bool)$connect[ 'is_connected' ] );
		$this->assertArrayNotHasKey( 'disconnect', $connect );

		$con->opts->optSet( 'importexport_masterurl', 'https://master.example.com' )->store();
		$connect = $this->renderVars()[ 'network_sync' ][ 'connect' ];

		$this->assertTrue( (bool)$connect[ 'is_connected' ] );
		$this->assertArrayHasKey( 'label', $connect[ 'disconnect' ] );
		$this->assertArrayHasKey( 'summary', $connect[ 'disconnect' ] );
		$this->assertNotSame( '', $connect[ 'disconnect' ][ 'summary' ] );
	}

	public function test_disabled_sync_hides_workbench_and_table() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->requireController()->opts->optSet( 'importexport_enable', 'N' )->store();

		$data = $this->renderData();
		$networkSync = $data[ 'vars' ][ 'network_sync' ];

		$this->assertSame( ImportExportController::SYNC_STATE_DISABLED, $data[ 'flags' ][ 'network_sync_state' ] );
		$this->assertSame( ImportExportController::SYNC_STATE_DISABLED, $networkSync[ 'sync_state' ] );
		$this->assertFalse( (bool)$networkSync[ 'is_enabled' ] );

		$html = ( new PageImportExportContractProbe() )->renderOutputForTest();
		$this->assertStringContainsString( 'data-import-export-network-disabled="1"', $html );
		$this->assertStringNotContainsString( 'data-import-export-workbench="1"', $html );
		$this->assertStringNotContainsString( 'ShieldTable-ImportExportSites', $html );
	}

	public function test_enabled_sync_without_connected_clients_hides_client_table() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->requireController()->opts
			->optSet( 'importexport_enable', 'Y' )
			->optSet( 'importexport_masterurl', '' )
			->store();

		$this->assertSame( ImportExportController::SYNC_STATE_ENABLED, $this->renderFlags()[ 'network_sync_state' ] );
		$networkSync = $this->renderVars()[ 'network_sync' ];
		$this->assertTrue( (bool)$networkSync[ 'is_enabled' ] );
		$this->assertSame( 0, $networkSync[ 'clients' ][ 'active_count' ] );
		$this->assertFalse( (bool)$networkSync[ 'clients' ][ 'has_connected_sites' ] );
		$this->assertSame( '', $networkSync[ 'active_task' ] );
		$this->assertSame( '', $networkSync[ 'profile' ][ 'form_html' ] );
		$this->assertSame( '', $this->renderVars()[ 'network_consent' ][ 'href' ] );
		$this->assertNotSame( '', $networkSync[ 'clients' ][ 'empty_message' ] );

		$html = ( new PageImportExportContractProbe() )->renderOutputForTest();

		$this->assertStringContainsString( 'data-import-export-workbench="1"', $html );
		$this->assertStringContainsString( 'data-import-export-task="connect"', $html );
		$this->assertStringContainsString( 'data-import-export-task="clients"', $html );
		$this->assertStringNotContainsString( 'id="ImportExportProfileCopyFromMaster"', $html );
		$this->assertStringContainsString( 'name="trust"', $html );
		$this->assertStringContainsString( $networkSync[ 'clients' ][ 'empty_message' ], $html );
		$this->assertStringNotContainsString( 'ShieldTable-ImportExportSites', $html );
		$this->assertStringContainsString( 'name="ShieldNetwork"', $html );
		$this->assertStringContainsString( 'value="NC"', $html );
		$this->assertStringContainsString( 'value="Y"', $html );
		$this->assertStringContainsString( 'data-import-export-auth-choice="trusted"', $html );
		$this->assertStringContainsString( 'data-import-export-auth-choice="key"', $html );
		$this->assertStringNotContainsString( 'id="ImportExportMasterSecretKey"', $html );
	}

	public function test_enabled_sync_with_connected_clients_renders_client_table() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->requireController()->opts
			->optSet( 'importexport_enable', 'Y' )
			->optSet( 'importexport_masterurl', '' )
			->store();
		( new SiteRepository() )->upsertActive( 'https://connected-client.example.com', SitesDB::SOURCE_MANUAL );

		$networkSync = $this->renderVars()[ 'network_sync' ];

		$this->assertSame( 1, $networkSync[ 'clients' ][ 'active_count' ] );
		$this->assertTrue( (bool)$networkSync[ 'clients' ][ 'has_connected_sites' ] );
		$this->assertSame( 'clients', $networkSync[ 'active_task' ] );
		$this->assertSame( '', $networkSync[ 'profile' ][ 'form_html' ] );
		$this->assertStringContainsString(
			'ShieldTable-ImportExportSites',
			( new PageImportExportContractProbe() )->renderOutputForTest()
		);
	}

	public function test_connected_sync_renders_master_host_without_connect_form() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->requireController()->opts
			->optSet( 'importexport_enable', 'Y' )
			->optSet( 'importexport_masterurl', 'https://master.example.com/import' )
			->optSet( 'import_id', 'client-import-id' )
			->store();

		$connect = $this->renderVars()[ 'network_sync' ][ 'connect' ];
		$this->assertTrue( (bool)$connect[ 'is_connected' ] );
		$this->assertSame( 'master.example.com', $connect[ 'connected' ][ 'master_host' ] );
		$this->assertNotSame( '', $connect[ 'connected' ][ 'import_id' ][ 'label' ] );
		$this->assertSame( 'client-import-id', $connect[ 'connected' ][ 'import_id' ][ 'value' ] );
		$this->assertSame( 'ImportExportSyncNow', $connect[ 'sync_now' ][ 'id' ] );
		$this->assertSame( 'Sync settings now', $connect[ 'sync_now' ][ 'label' ] );
		$this->assertArrayNotHasKey( 'master_url', $connect[ 'connected' ] );
		$this->assertArrayNotHasKey( 'summary', $connect );
		$this->assertArrayNotHasKey( 'summary', $connect[ 'connected' ] );
		$this->assertArrayNotHasKey( 'form', $connect );

		$html = ( new PageImportExportContractProbe() )->renderOutputForTest();

		$this->assertStringContainsString( 'data-import-export-connected-master="1"', $html );
		$this->assertStringContainsString( 'data-import-export-disconnect="1"', $html );
		$this->assertStringContainsString( 'data-import-export-sync-now="1"', $html );
		$this->assertStringContainsString( 'id="ImportExportSyncNow"', $html );
		$this->assertStringContainsString( 'Sync settings now', $html );
		$this->assertStringContainsString( 'master.example.com', $html );
		$this->assertStringContainsString( 'data-import-export-local-import-id="client-import-id"', $html );
		$this->assertStringNotContainsString( 'https://master.example.com/import', $html );
		$this->assertStringNotContainsString( 'Current master connection', $html );
		$this->assertStringNotContainsString( 'id="ImportSiteForm"', $html );

		$masterPosition = \strpos( $html, 'master.example.com' );
		$syncPosition = \strpos( $html, 'data-import-export-sync-now="1"' );
		$this->assertIsInt( $masterPosition );
		$this->assertIsInt( $syncPosition );
		$this->assertLessThan( $syncPosition, $masterPosition );
	}

	public function test_client_diagnostic_is_exposed_only_for_the_configured_master() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_enable', 'Y' )
			->optSet( 'importexport_masterurl', 'https://master.example.com/path?ignored=1' )
			->store();
		$matching = SyncObservation::create(
			1712620800,
			SyncObservation::PHASE_CLIENT_IMPORT,
			SyncObservation::RESULT_NETWORK_IMPORT_COMPLETED,
			SyncObservation::VERIFICATION_ESTABLISHED,
			[ 'target_fingerprint' => SyncObservation::targetFingerprint( 'https://master.example.com/path' ) ]
		);
		$this->assertTrue( ( new ObservationStore() )->saveClientImport( $matching ) );

		$status = $this->renderVars()[ 'network_sync' ][ 'client_status' ];
		$this->assertTrue( $status[ 'success' ] );
		$this->assertSame( '', $status[ 'help' ] );
		$this->assertStringContainsString( \esc_html( $status[ 'time' ] ), ( new PageImportExportContractProbe() )->renderOutputForTest() );

		( new SiteRepository() )->upsertActive( 'https://another.example.com', SitesDB::SOURCE_MANUAL );
		$this->assertSame( 'clients', $this->renderVars()[ 'network_sync' ][ 'active_task' ] );
		$failure = SyncObservation::create(
			1712620900,
			SyncObservation::PHASE_CLIENT_IMPORT,
			SyncObservation::RESULT_INVALID_RESPONSE,
			SyncObservation::VERIFICATION_NOT_APPLICABLE,
			[ 'target_fingerprint' => $matching[ 'target_fingerprint' ], 'http_status' => 403 ]
		);
		$store = new ObservationStore();
		foreach ( [ true, true, false ] as $retrying ) {
			$this->assertTrue( $store->saveClientImport( $failure, true ) );
			$network = $this->renderVars()[ 'network_sync' ];
			$this->assertSame( $retrying, $network[ 'client_status' ][ 'retrying' ] );
			$this->assertSame( $retrying ? 'clients' : 'connect', $network[ 'active_task' ] );
		}
		$this->assertTrue( $store->saveClientImport( $matching, true ) );
		$this->assertTrue( $this->renderVars()[ 'network_sync' ][ 'client_status' ][ 'success' ] );
		$this->assertTrue( $store->saveClientImport( $failure ) );
		$network = $this->renderVars()[ 'network_sync' ];
		$this->assertSame( 'connect', $network[ 'active_task' ] );
		$this->assertFalse( $network[ 'client_status' ][ 'success' ] );
		$this->assertNotEmpty( $network[ 'client_status' ][ 'help' ] );
		$this->assertStringNotContainsString( '403', $network[ 'client_status' ][ 'help' ] );

		$con->opts->optSet( 'importexport_masterurl', 'https://different.example.com' )->store();
		$this->assertNull( $this->renderVars()[ 'network_sync' ][ 'client_status' ] );
	}

	public function test_unassociated_rejection_contract_is_bounded_and_omits_untrusted_identity() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->requireController()->opts->optSet( 'importexport_enable', 'Y' )->store();
		$observation = SyncObservation::create(
			1712620800,
			SyncObservation::PHASE_VERIFICATION,
			SyncObservation::RESULT_NO_AUTHORIZED_ROW,
			SyncObservation::VERIFICATION_FAILED,
			[ 'http_status' => 403 ]
		);
		$this->assertTrue( ( new ObservationStore() )->saveUnassociatedRejection( $observation ) );

		$network = $this->renderVars()[ 'network_sync' ];
		$this->assertArrayNotHasKey( 'diagnostics', $network );
		$this->assertNull( $network[ 'client_status' ] );
		$this->assertSame( $observation, ( new ObservationStore() )->readUnassociatedRejection() );
	}

	public function test_backup_uses_the_existing_file_export() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_1', 'import_export_level_2' ] );
		$vars = $this->renderVars();
		$this->assertNotEmpty( $vars[ 'network_consent' ][ 'href' ] );
		$this->assertSame( $vars[ 'file_transfer' ][ 'export' ][ 'href' ], $vars[ 'network_consent' ][ 'href' ] );
	}

	public function test_sync_pro_gate_is_not_replaced_by_disabled_gate() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_1' ] );
		$this->requireController()->opts->optSet( 'importexport_enable', 'N' )->store();

		$this->assertSame( ImportExportController::SYNC_STATE_UNAVAILABLE, $this->renderFlags()[ 'network_sync_state' ] );

		$html = ( new PageImportExportContractProbe() )->renderOutputForTest();

		$this->assertStringNotContainsString( 'data-import-export-network-disabled="1"', $html );
		$this->assertStringNotContainsString( 'ShieldTable-ImportExportSites', $html );
	}

	public function test_only_displaying_a_key_with_at_most_five_minutes_left_renews_it_early() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$con = $this->requireController();
		$sync = $con->comps->import_export;
		$now = $this->freezeRequestTime();
		$key = $sync->getImportExportSecretKey();
		$con->opts->optSet( 'importexport_secretkey_expires_at', $now + 301 )->store();
		$this->assertStringContainsString( $key, $con->action_router->render( FormAuthoriseUrls::class ) );
		$this->assertSame( $now + 301, $con->opts->optGet( 'importexport_secretkey_expires_at' ) );

		$con->opts->optSet( 'importexport_secretkey_expires_at', $now + 300 )->store();
		$this->assertTrue( $sync->verifySecretKey( $key ) );
		$this->assertSame( $now + 300, $con->opts->optGet( 'importexport_secretkey_expires_at' ) );

		$html = $con->action_router->render( FormAuthoriseUrls::class );
		$renewed = $sync->getImportExportSecretKey();
		$this->assertFalse( $sync->verifySecretKey( $key ) );
		$this->assertTrue( $sync->verifySecretKey( $renewed ) );
		$this->assertSame( $now + \DAY_IN_SECONDS, $con->opts->optGet( 'importexport_secretkey_expires_at' ) );
		$this->assertStringContainsString( $renewed, $html );
		$this->assertStringContainsString( $renewed, $con->action_router->render( FormAuthoriseUrls::class ) );
	}

	public function test_master_key_option_renews_a_key_with_ten_seconds_left_before_display() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$con = $this->requireController();
		$now = $this->freezeRequestTime();
		$old = $con->comps->import_export->getImportExportSecretKey();
		$con->opts->optSet( 'importexport_secretkey_expires_at', $now + 10 )->store();

		$sections = ( new BuildOptionsForDisplay( [ 'importexport_secretkey' ] ) )->standard();
		$option = \reset( $sections )[ 'options' ][ 0 ];
		$this->assertSame( $now + \DAY_IN_SECONDS, $con->opts->optGet( 'importexport_secretkey_expires_at' ) );
		$this->assertFalse( $con->comps->import_export->verifySecretKey( $old ) );
		$this->assertTrue( $con->comps->import_export->verifySecretKey( $option[ 'value' ] ) );
	}

	public function test_authorise_client_sites_form_contains_readonly_secret_key() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );

		$html = self::con()->action_router->render( FormAuthoriseUrls::class );

		$this->assertStringContainsString( 'id="ImportExportMasterSecretKey"', $html );
		$this->assertStringContainsString( 'readonly', $html );
		$this->assertStringContainsString( $this->requireController()->comps->import_export->getImportExportSecretKey(), $html );
	}

	public function test_set_enabled_action_stores_disabled_state_and_clears_pending_invites() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$con = $this->requireController();
		$con->opts->optSet( 'importexport_enable', 'Y' )->store();
		$invite = ( new NetworkInviteRepository() )->receive( 'https://93.184.216.42/master' );
		$this->assertNotEmpty( $invite );

		$payload = ( new ActionProcessor() )->processAction( PluginImportExport_SetEnabled::SLUG, [
			'enabled' => 'N',
		] )->payload();

		$this->assertTrue( (bool)$payload[ 'success' ] );
		$this->assertTrue( (bool)$payload[ 'page_reload' ] );
		$this->assertSame( 'N', (string)$con->opts->optGet( 'importexport_enable' ) );
		$this->assertSame( [], $con->opts->optGet( NetworkInviteRepository::OPTION_KEY ) );
	}

	public function test_set_enabled_action_stores_enabled_state() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$con = $this->requireController();
		$con->opts->optSet( 'importexport_enable', 'N' )->store();

		$payload = ( new ActionProcessor() )->processAction( PluginImportExport_SetEnabled::SLUG, [
			'enabled' => 'Y',
		] )->payload();

		$this->assertTrue( (bool)$payload[ 'success' ] );
		$this->assertTrue( (bool)$payload[ 'page_reload' ] );
		$this->assertSame( 'Y', (string)$con->opts->optGet( 'importexport_enable' ) );
	}

	public function test_set_enabled_action_rejects_sync_enable_without_sync_capability() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_1' ] );
		$con = $this->requireController();
		$con->opts->optSet( 'importexport_enable', 'N' )->store();

		$payload = ( new ActionProcessor() )->processAction( PluginImportExport_SetEnabled::SLUG, [
			'enabled' => 'Y',
		] )->payload();

		$this->assertFalse( (bool)$payload[ 'success' ] );
		$this->assertFalse( (bool)$payload[ 'page_reload' ] );
		$this->assertSame( 'N', (string)$con->opts->optGet( 'importexport_enable' ) );
	}

	public function test_set_enabled_action_rejects_invalid_enabled_payload_without_mutation() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$con = $this->requireController();
		$con->opts->optSet( 'importexport_enable', 'Y' )->store();

		$payload = ( new ActionProcessor() )->processAction( PluginImportExport_SetEnabled::SLUG, [
			'enabled' => 'maybe',
		] )->payload();

		$this->assertFalse( (bool)$payload[ 'success' ] );
		$this->assertFalse( (bool)$payload[ 'page_reload' ] );
		$this->assertSame( 'Y', (string)$con->opts->optGet( 'importexport_enable' ) );
	}

	public function test_disconnect_master_action_clears_master_url() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_enable', 'Y' )
			->optSet( 'importexport_masterurl', 'https://master.example.com' )
			->store();

		$payload = ( new ActionProcessor() )->processAction( PluginImportExport_DisconnectMaster::SLUG )->payload();

		$this->assertTrue( (bool)$payload[ 'success' ] );
		$this->assertTrue( (bool)$payload[ 'page_reload' ] );
		$this->assertSame( '', (string)$con->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_network_invite_review_mode_renders_focused_review_surface() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->requireController()->opts->optSet( 'importexport_enable', 'Y' )->store();
		$invite = ( new NetworkInviteRepository() )->receive( 'https://93.184.216.42/review-master' );
		$page = new PageImportExportContractProbe( [
			NetworkInviteRepository::REVIEW_QUERY_KEY => $invite[ 'id' ],
		] );

		$data = $page->renderDataForTest();
		$review = $data[ 'vars' ][ 'network_invite_review' ];

		$this->assertTrue( (bool)$data[ 'flags' ][ 'has_network_invite_review' ] );
		$this->assertNotNull( $review );
		$this->assertSame( $invite[ 'id' ], $review[ 'invite' ][ 'id' ] );
		$this->assertArrayNotHasKey( 'actions', $review );

		$html = $page->renderOutputForTest();
		$this->assertStringContainsString( 'data-import-export-network-invite-review="1"', $html );
		$this->assertStringContainsString( 'ImportExportNetworkInviteAcceptForm', $html );
		$this->assertStringContainsString( 'ImportExportNetworkInviteRejectForm', $html );
		$rejectPosition = \strpos( $html, 'id="ImportExportNetworkInviteRejectForm"' );
		$acceptPosition = \strpos( $html, 'form="ImportExportNetworkInviteAcceptForm"' );
		$this->assertIsInt( $rejectPosition );
		$this->assertIsInt( $acceptPosition );
		$this->assertLessThan( $acceptPosition, $rejectPosition );
		$this->assertStringNotContainsString( 'data-import-export-tab="file"', $html );
		$this->assertStringNotContainsString( 'data-import-export-tab="network_sync"', $html );
	}

	public function test_network_invite_review_mode_renders_from_plugin_admin_page_callback() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->requireController()->opts->optSet( 'importexport_enable', 'Y' )->store();
		$invite = ( new NetworkInviteRepository() )->receive( 'https://93.184.216.42/callback-review-master' );

		$html = $this->capturePluginAdminPageCallbackOutput( [
			Constants::NAV_ID                        => PluginNavs::NAV_TOOLS,
			Constants::NAV_SUB_ID                    => PluginNavs::SUBNAV_TOOLS_IMPORT,
			NetworkInviteRepository::REVIEW_QUERY_KEY => $invite[ 'id' ],
			'unrelated'                             => 'drop-me',
		] );

		$this->assertStringContainsString( 'data-import-export-network-invite-review="1"', $html );
		$this->assertStringNotContainsString( 'data-import-export-tab="file"', $html );
		$this->assertStringNotContainsString( 'data-import-export-tab="network_sync"', $html );
	}

	public function test_network_invite_review_mode_hides_stale_invite_when_master_url_exists() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_enable', 'Y' )
			->optSet( 'importexport_masterurl', 'https://master.example.com' )
			->store();
		$invite = $this->seedPendingInvite( 'https://93.184.216.42/stale-review-master' );
		$page = new PageImportExportContractProbe( [
			NetworkInviteRepository::REVIEW_QUERY_KEY => $invite[ 'id' ],
		] );

		$data = $page->renderDataForTest();

		$this->assertFalse( (bool)$data[ 'flags' ][ 'has_network_invite_review' ] );
		$this->assertNull( $data[ 'vars' ][ 'network_invite_review' ] );
	}

	private function freezeRequestTime() :int {
		$this->servicesSnapshot = ServicesState::snapshot();
		$request = new class extends Request {
			public function ts( bool $update = true ) :int {
				return parent::ts( false );
			}
		};
		ServicesState::mergeItems( [ 'service_request' => $request ] );
		return $request->ts();
	}

	private function assertCapabilityFlags(
		array $capabilities,
		bool $canImportExport,
		bool $canImportExportFile,
		bool $canImportExportSync
	) :void {
		$this->enablePremiumCapabilities( $capabilities );
		$flags = $this->renderFlags();

		$this->assertSame( $canImportExport, (bool)$flags[ 'can_importexport' ] );
		$this->assertSame( $canImportExportFile, (bool)$flags[ 'can_importexport_file' ] );
		$this->assertSame( $canImportExportSync, (bool)$flags[ 'can_importexport_sync' ] );
	}

	private function renderFlags() :array {
		$data = $this->renderData();
		$this->assertIsArray( $data[ 'flags' ] );
		return $data[ 'flags' ];
	}

	private function renderVars() :array {
		$data = $this->renderData();
		$this->assertIsArray( $data[ 'vars' ] );
		return $data[ 'vars' ];
	}

	private function renderData() :array {
		return ( new PageImportExportContractProbe() )->renderDataForTest();
	}

	private function seedPendingInvite( string $masterUrl ) :array {
		$id = \hash( 'sha256', $masterUrl );
		$invite = [
			'id'         => $id,
			'master_url' => $masterUrl,
			'created_at' => 1712620800,
			'updated_at' => 1712620800,
		];
		$this->requireController()->opts->optSet( NetworkInviteRepository::OPTION_KEY, [
			$id => $invite,
		] )->store();
		return $invite;
	}

	private function capturePluginAdminPageCallbackOutput( array $actionData ) :string {
		$con = $this->requireController();
		$filter = $con->prefix( 'bypass_is_plugin_admin' );
		$isSecurityAdminSnapshot = $con->this_req->is_security_admin;
		$wpIsAjaxSnapshot = $con->this_req->wp_is_ajax;
		$level = \ob_get_level();
		\add_filter( $filter, '__return_true', 1000 );
		$con->this_req->is_security_admin = true;
		$con->this_req->wp_is_ajax = false;
		\ob_start();
		try {
			( new PluginAdminPageHandler( $actionData ) )->displayModuleAdminPage();
			return (string)\ob_get_clean();
		}
		finally {
			while ( \ob_get_level() > $level ) {
				\ob_end_clean();
			}
			$con->this_req->is_security_admin = $isSecurityAdminSnapshot;
			$con->this_req->wp_is_ajax = $wpIsAjaxSnapshot;
			\remove_filter( $filter, '__return_true', 1000 );
		}
	}

	private function clearDiagnosticOptions() :void {
		$con = $this->requireController();
		\delete_option( $con->prefix( 'importexport_client_observation', '_' ) );
		\delete_option( $con->prefix( 'importexport_unassociated_rejection', '_' ) );
	}
}

class PageImportExportContractProbe extends PageImportExport {

	public function renderDataForTest() :array {
		return $this->getRenderData();
	}

	public function renderOutputForTest() :string {
		return $this->buildRenderOutput( $this->buildRenderData() );
	}
}
