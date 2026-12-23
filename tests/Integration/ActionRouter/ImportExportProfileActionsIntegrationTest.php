<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\{
	ImportExportLocalExclusions,
	ImportExportProfileCopyFromMaster,
	ImportExportProfileOptionIncludeToggle,
	ImportExportProfileOptionsIncludeToggle,
	ImportExportProfileOptionsSave
};
use FernleafSystems\Wordpress\Plugin\Core\Databases\Common\TableReadyCache;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\ImportExport\ProfileOptionsForm;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\OptionsCorrections;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportProfiles\Ops\Handler as ProfilesDB;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\{
	NetworkInviteRepository,
	Profiles\ProfileOptionsCatalog,
	Profiles\ProfileRepository
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\PluginAdminRouteRuntime;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\RuntimeTestState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Forms\FormParams;
use FernleafSystems\Wordpress\Services\Services;

class ImportExportProfileActionsIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionsSnapshot = [];

	public function set_up() {
		parent::set_up();
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->loginAsSecurityAdmin();
		$this->requireDb( ProfilesDB::DB_KEY );
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [
			'admin_access_timeout',
			'bot_protection_locations',
			'dashboard_display',
			'display_plugin_badge',
			'enable_tracking',
			'enable_upgrade_admin_notice',
			'import_id',
			'import_url_ids',
			'importexport_enable',
			'importexport_handshake_expires_at',
			'importexport_masterurl',
			'importexport_network_invite_block_until',
			'importexport_pending_network_invites',
			'importexport_secretkey',
			'importexport_secretkey_expires_at',
			'importexport_sites_migrated_at',
			'scan_path_exclusions',
			'visitor_address_source',
			'xfer_excluded',
		] );
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->optionsSnapshot );
		parent::tear_down();
	}

	public function test_upgrade_retires_scan_exclusions_in_the_saved_sync_profile_only_once() :void {
		$repo = new ProfileRepository();
		$profile = $repo->ensureDefaultProfile();
		$this->assertNotNull( $profile );
		$key = 'scan_path_exclusions';
		$paths = [ 'wp-content/cache/', 'wp-content/wflogs/', 'custom/*.php', '*/sucuri-*.php', 'wp-content/uploads/sucuri/sucuri-*.php' ];
		// Before 22.4 the profile had no dashboard_display and the site used a separate notices switch.
		$con = $this->requireController();
		$con->opts->optSet( 'dashboard_display', [ 'notices', 'admin_bar' ] )->optSet( 'enable_upgrade_admin_notice', 'N' );
		$this->assertTrue( $con->db_con->import_export_profiles->getQueryUpdater()->updateById( $profile->id, [
			'config' => \wp_json_encode( [ 'options' => [ $key => $paths ] ] ),
		] ) );

		$corrections = new OptionsCorrections();
		$corrections->runUpgradeMigrations( '22.3.4' );
		$profile = $repo->findById( $profile->id );
		$this->assertNotNull( $profile );
		$this->assertSame( [ 'options' => [ $key => [ 'custom/*.php' ] ] ], \json_decode( $profile->config, true ) );
		$export = $repo->exportForProfile( $profile )[ 'options' ];
		$this->assertSame( [ 'custom/*.php' ], $export[ $key ] );
		$this->assertSame( [ 'admin_bar' ], $export[ 'dashboard_display' ] );

		$this->assertTrue( $repo->saveOptionValues( $profile, [ $key => $paths ] ) );
		$corrections->runUpgradeMigrations( '23.0.0' );
		$profile = $repo->findById( $profile->id );
		$this->assertNotNull( $profile );
		$this->assertSame( $paths, $repo->exportForProfile( $profile )[ 'options' ][ $key ] );
	}

	public function test_upgrade_maps_each_saved_profile_before_filling_from_the_managing_site() :void {
		$repository = new ProfileRepository();
		$profile = $repository->ensureDefaultProfile();
		$profile->config = \wp_json_encode( [
			'options' => [
				'frequency_alert' => 'disabled',
				'instant_alert_vulnerabilities' => 'email',
				'instant_alert_admin_login' => 'email',
			],
			'excluded' => [ 'instant_alert_vulnerabilities', 'frequency_info' ],
		] );
		$config = $repository->configForProfile( $profile );
		$this->assertSame( 'disabled', $config[ 'options' ][ 'scan_alert_core' ] );
		$this->assertSame( 'email', $config[ 'options' ][ 'scan_alert_vulnerabilities' ] );
		$this->assertSame( 'email', $config[ 'options' ][ 'instant_alert_admin_login' ] );
		$this->assertArrayNotHasKey( 'frequency_alert', $config[ 'options' ] );
		$this->assertArrayNotHasKey( 'instant_alert_vulnerabilities', $config[ 'options' ] );
		$export = $repository->exportForProfile( $profile )[ 'options' ];
		$this->assertArrayNotHasKey( 'scan_alert_vulnerabilities', $export );
		$this->assertArrayNotHasKey( 'frequency_info', $export );
		$this->assertSame( 'disabled', $export[ 'scan_alert_malware' ] );

		$profile->config = \wp_json_encode( [
			'options' => [ 'frequency_alert' => 'weekly', 'scan_alert_plugins' => 'disabled' ],
			'excluded' => [ 'frequency_alert' ],
		] );
		$mapped = $repository->configForProfile( $profile );
		$this->assertSame( 'email', $mapped[ 'options' ][ 'scan_alert_themes' ] );
		$this->assertSame( 'disabled', $mapped[ 'options' ][ 'scan_alert_plugins' ] );
		$this->assertSame( 'disabled', $mapped[ 'options' ][ 'scan_alert_abandoned' ] );
		$this->assertArrayNotHasKey( 'scan_alert_themes', $repository->exportForProfile( $profile )[ 'options' ] );
	}

	public function test_profile_options_form_renders_profile_action_contract() :void {
		$payload = $this->routeRuntime()->processActionPayloadWithAdminBypass( ProfileOptionsForm::SLUG );

		$this->assertArrayHasKey( 'render_output', $payload );
		$this->assertArrayHasKey( 'render_data', $payload );
		$this->assertArrayHasKey( 'success', $payload );
		$this->assertArrayHasKey( 'render_error', $payload );
		$this->assertTrue( $payload[ 'success' ] );
		$this->assertFalse( (bool)$payload[ 'render_error' ] );

		$this->assertIsString( $payload[ 'render_output' ] );
		$this->assertNotSame( '', \trim( $payload[ 'render_output' ] ) );
		$renderData = $payload[ 'render_data' ];
		$this->assertIsArray( $renderData );
		$this->assertArrayHasKey( 'flags', $renderData );
		$this->assertIsArray( $renderData[ 'flags' ] );
		$this->assertArrayHasKey( 'vars', $renderData );
		$this->assertIsArray( $renderData[ 'vars' ] );
		$this->assertArrayHasKey( 'profile_available', $renderData[ 'flags' ] );
		$this->assertTrue( $renderData[ 'flags' ][ 'profile_available' ] );
		$this->assertArrayHasKey( 'form_context', $renderData[ 'vars' ] );
		$this->assertArrayHasKey( 'options_save_action', $renderData[ 'vars' ] );
		$this->assertArrayHasKey( 'transfer_action', $renderData[ 'vars' ] );
		$this->assertArrayHasKey( 'transfer_group_action', $renderData[ 'vars' ] );
		$this->assertArrayHasKey( 'all_opts_keys', $renderData[ 'vars' ] );
		$this->assertArrayHasKey( 'groups', $renderData[ 'vars' ] );
		$this->assertSame( 'import_export_profile', $renderData[ 'vars' ][ 'form_context' ] );
		$this->assertSame( 'profile_form_save', $renderData[ 'vars' ][ 'options_save_action' ] );
		$this->assertSame( 'profile_xfer_include_toggle', $renderData[ 'vars' ][ 'transfer_action' ] );
		$this->assertSame( 'profile_xfer_group_include_toggle', $renderData[ 'vars' ][ 'transfer_group_action' ] );
		$this->assertEqualsCanonicalizing( ( new ProfileOptionsCatalog() )->profileableKeys(), $renderData[ 'vars' ][ 'all_opts_keys' ] );
		$this->assertIsArray( $renderData[ 'vars' ][ 'groups' ] );
		$this->assertSame(
			[
				'plugin',
				'admin_access_restriction',
				'ips',
				'hack_protect',
				'firewall',
				'login_protect',
				'user_management',
				'comments_filter',
				'integrations',
			],
			\array_column( $renderData[ 'vars' ][ 'groups' ], 'slug' )
		);
		$this->assertProfileRenderGroupsCoverProfileableKeysOnce( $renderData[ 'vars' ][ 'groups' ] );
	}

	public function test_default_profile_is_created_with_default_flag_and_default_slug() :void {
		$repo = new ProfileRepository();
		$profile = $repo->ensureDefaultProfile();

		$this->assertNotEmpty( $profile );
		$this->assertSame( ProfileRepository::DEFAULT_SLUG, $profile->slug );
		$this->assertSame( ProfileRepository::DEFAULT_LABEL, $profile->label );
		$this->assertTrue( $profile->is_default );
	}

	public function test_default_profile_flag_is_normalised_to_single_profile() :void {
		$repo = new ProfileRepository();
		$default = $repo->ensureDefaultProfile();
		$this->assertNotEmpty( $default );

		$dbh = $this->requireController()->db_con->import_export_profiles;
		$now = \time();
		$record = $dbh->getRecord();
		$record->slug = 'temporary-default';
		$record->label = 'Temporary Default';
		$record->is_default = true;
		$record->config = \wp_json_encode( $repo->emptyConfig() );
		$record->created_at = $now;
		$record->updated_at = $now;
		$dbh->getQueryInserter()->insert( $record );
		$extraDefault = $repo->findBySlug( 'temporary-default' );
		$this->assertNotEmpty( $extraDefault );
		$this->assertTrue( $extraDefault->is_default );

		$repo->ensureDefaultProfile();

		$this->assertTrue( $repo->findById( $default->id )->is_default );
		$this->assertFalse( $repo->findById( $extraDefault->id )->is_default );
	}

	public function test_non_canonical_default_flag_is_not_adopted_as_default_profile() :void {
		$repo = new ProfileRepository();
		$dbh = $this->requireController()->db_con->import_export_profiles;
		$now = \time();
		$record = $dbh->getRecord();
		$record->slug = 'temporary-default';
		$record->label = 'Temporary Default';
		$record->is_default = true;
		$record->config = \wp_json_encode( $repo->emptyConfig() );
		$record->created_at = $now;
		$record->updated_at = $now;
		$dbh->getQueryInserter()->insert( $record );

		$profile = $repo->ensureDefaultProfile();

		$this->assertNotEmpty( $profile );
		$this->assertSame( ProfileRepository::DEFAULT_SLUG, $profile->slug );
		$this->assertTrue( $profile->is_default );
		$this->assertFalse( $repo->findBySlug( 'temporary-default' )->is_default );
	}

	#[\PHPUnit\Framework\Attributes\Group( 'database-transaction-exception' )]
	public function test_profiles_table_recreates_after_warm_ready_cache_table_loss() :void {
		global $wpdb;

		$readyCacheSnapshot = Services::WpGeneral()->getOption( TableReadyCache::DB_STATUS_KEY );
		$table = $this->requireController()->db_con->import_export_profiles->getTable();
		$baselineRows = $wpdb->get_results( "SELECT * FROM `{$table}` ORDER BY `id` ASC", ARRAY_A );
		$this->assertIsArray( $baselineRows );

		$this->runWithPersistentDatabaseMutation(
			function () :void {
				$this->requireDb( ProfilesDB::DB_KEY );
				$con = $this->requireController();
				$repo = new ProfileRepository();
				$profile = $repo->ensureDefaultProfile();
				$this->assertNotEmpty( $profile );

				$schema = $con->db_con->import_export_profiles->getTableSchema();
				ProfilesDB::GetTableReadyCache()->setReady( $schema );
				$this->dropImportExportProfilesTable( false );

				$cachedHandler = $this->newImportExportProfilesHandler( true );
				$cachedHandler->execute();

				$this->assertTrue( $cachedHandler->isReady() );
				$this->assertTrue( Services::WpDb()->tableExists( $cachedHandler->getTable() ) );
				$this->assertTrue( ProfilesDB::GetTableReadyCache()->isReady( $cachedHandler->getTableSchema() ) );

				$con->db_con->reset();
				$profile = ( new ProfileRepository() )->ensureDefaultProfile();

				$this->assertNotEmpty( $profile );
				$this->assertSame( ProfileRepository::DEFAULT_SLUG, $profile->slug );
				$this->assertTrue( $profile->is_default );
			},
			function () use ( $wpdb, $readyCacheSnapshot, $table, $baselineRows ) :void {
				$this->recreateCanonicalImportExportProfilesTable();
				foreach ( $baselineRows as $row ) {
					$this->assertNotFalse( $wpdb->insert( $table, $row ) );
				}
				RuntimeTestState::restoreTableReadyCache( $readyCacheSnapshot );
			}
		);
	}

	public function test_profile_save_and_include_toggle_update_default_profile_only() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_enable', 'N' )
			->optSet( 'display_plugin_badge', 'light' )
			->optSet( 'visitor_address_source', 'REMOTE_ADDR' )
			->optSet( 'enable_tracking', 'Y' )
			->store();

		$repo = new ProfileRepository();
		$profile = $repo->ensureDefaultProfile();
		$this->assertNotEmpty( $profile );

		$savePayload = $this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileOptionsSave::SLUG, [
			'form_enc'    => [ FormParams::ENC_BASE64, FormParams::ENC_JSON ],
			'form_params' => \base64_encode( \wp_json_encode( [
				'all_opts_keys'          => 'display_plugin_badge,visitor_address_source,enable_tracking',
				'include_ip_rules'       => 'Y',
				'include_shortcuts'      => 'Y',
				'display_plugin_badge'   => 'disabled',
				'visitor_address_source' => 'AUTO_DETECT_IP',
				'enable_tracking'        => 'N',
			] ) ),
		] );
		$this->assertTrue( $savePayload[ 'success' ] );
		$this->assertFalse( $savePayload[ 'share_shortcuts' ], 'Saving the preference does not enable Network Sync.' );
		$profile = $repo->findById( $profile->id );
		$this->assertNotEmpty( $profile );
		$config = $repo->configForProfile( $profile );
		$this->assertTrue( $config[ 'include_ip_rules' ] );
		$this->assertTrue( $config[ 'include_shortcuts' ] );
		$this->assertSame( 'disabled', $config[ 'options' ][ 'display_plugin_badge' ] );
		$this->assertSame( 'AUTO_DETECT_IP', $config[ 'options' ][ 'visitor_address_source' ] );
		$this->assertSame( 'N', $config[ 'options' ][ 'enable_tracking' ] );
		$this->assertSame( 'light', $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertSame( 'REMOTE_ADDR', $con->opts->optGet( 'visitor_address_source' ) );
		$this->assertSame( 'Y', $con->opts->optGet( 'enable_tracking' ) );

		$excludePayload = $this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileOptionIncludeToggle::SLUG, [
			'key'    => 'enable_tracking',
			'status' => 'exclude',
		] );
		$this->assertTrue( $excludePayload[ 'success' ] );
		$profile = $repo->findById( $profile->id );
		$this->assertNotEmpty( $profile );
		$this->assertContains( 'enable_tracking', $repo->configForProfile( $profile )[ 'excluded' ] );

		$includePayload = $this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileOptionIncludeToggle::SLUG, [
			'key'    => 'enable_tracking',
			'status' => 'include',
		] );
		$this->assertTrue( $includePayload[ 'success' ] );
		$profile = $repo->findById( $profile->id );
		$this->assertNotEmpty( $profile );
		$this->assertNotContains( 'enable_tracking', $repo->configForProfile( $profile )[ 'excluded' ] );

		$groupExcludePayload = $this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileOptionsIncludeToggle::SLUG, [
			'keys'   => 'display_plugin_badge,enable_tracking,importexport_enable,not_a_real_option',
			'status' => 'exclude',
		] );
		$this->assertTrue( $groupExcludePayload[ 'success' ] );
		$profile = $repo->findById( $profile->id );
		$this->assertNotEmpty( $profile );
		$config = $repo->configForProfile( $profile );
		$this->assertContains( 'display_plugin_badge', $config[ 'excluded' ] );
		$this->assertContains( 'enable_tracking', $config[ 'excluded' ] );
		$this->assertNotContains( 'importexport_enable', $config[ 'excluded' ] );
		$this->assertNotContains( 'not_a_real_option', $config[ 'excluded' ] );

		$groupIncludePayload = $this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileOptionsIncludeToggle::SLUG, [
			'keys'   => 'display_plugin_badge,enable_tracking',
			'status' => 'include',
		] );
		$this->assertTrue( $groupIncludePayload[ 'success' ] );
		$profile = $repo->findById( $profile->id );
		$this->assertNotEmpty( $profile );
		$config = $repo->configForProfile( $profile );
		$this->assertNotContains( 'display_plugin_badge', $config[ 'excluded' ] );
		$this->assertNotContains( 'enable_tracking', $config[ 'excluded' ] );
	}

	public function test_local_exclusions_show_current_site_values_and_only_count_editable_settings() :void {
		$this->requireController()->opts
			->optSet( 'enable_tracking', 'Y' )
			->optSet( 'xfer_excluded', [ 'legacy_key', 'enable_tracking' ] )->store();
		$render = $this->routeRuntime()->processActionPayloadWithAdminBypass( ProfileOptionsForm::SLUG, [
			'local_exclusions' => true,
		] )[ 'render_data' ];
		$this->assertTrue( $render[ 'flags' ][ 'local' ] );
		$this->assertSame( 1, $render[ 'vars' ][ 'excluded_count' ] );
		$groups = $render[ 'vars' ][ 'groups' ];
		$this->assertProfileRenderGroupsCoverProfileableKeysOnce( $groups );
		$sections = \array_merge( ...\array_column( $groups, 'sections' ) );
		$options = \array_column( \array_merge( ...\array_column( $sections, 'options' ) ), null, 'key' );
		$this->assertFalse( $options[ 'enable_tracking' ][ 'is_sync_included' ] );
		$this->assertSame( __( 'Enabled', 'wp-simple-firewall' ), $options[ 'enable_tracking' ][ 'current_value' ] );
		$this->assertArrayNotHasKey( 'value', $options[ 'enable_tracking' ] );
		$this->assertSame( __( 'Hidden', 'wp-simple-firewall' ), $options[ 'admin_access_key' ][ 'current_value' ] );
		$this->assertArrayNotHasKey( 'value', $options[ 'admin_access_key' ] );
	}

	public function test_local_exclusions_preserve_other_choices_and_the_shared_profile() :void {
		$con = $this->requireController();
		$con->opts->optSet( 'importexport_enable', 'Y' )->optSet( 'xfer_excluded', [ 'legacy_key' ] )->store();
		$repo = new ProfileRepository();
		$profile = $repo->ensureDefaultProfile();
		$before = $repo->configForProfile( $profile );
		$change = fn( string $keys, string $status ) => $this->routeRuntime()->processActionPayloadWithAdminBypass(
			ImportExportLocalExclusions::SLUG, [ 'keys' => $keys, 'status' => $status ]
		)[ 'success' ];

		$this->assertTrue( $change( 'display_plugin_badge,enable_tracking', 'exclude' ) );
		$this->assertTrue( $change( 'enable_tracking', 'exclude' ) );
		$this->assertFalse( $change( 'enable_tracking,xfer_excluded', 'include' ) );
		$this->assertFalse( $change( 'enable_tracking', 'invalid' ) );
		$this->assertSame( [ 'legacy_key', 'display_plugin_badge', 'enable_tracking' ], $con->comps->opts_lookup->getXferExcluded() );
		$this->assertTrue( $change( 'display_plugin_badge', 'include' ) );
		$this->assertSame( [ 'legacy_key', 'enable_tracking' ], $con->comps->opts_lookup->getXferExcluded() );
		$this->assertSame( $before, $repo->configForProfile( $repo->findById( $profile->id ) ) );
		$this->enablePremiumCapabilities( [ 'import_export_level_1' ] );
		$this->assertFalse( $change( 'enable_tracking', 'include' ) );
		$this->enablePremiumCapabilities( [ 'import_export_level_1', 'import_export_level_2' ] );
		$con->opts->optSet( 'importexport_enable', 'N' )->store();
		$this->assertFalse( $change( 'enable_tracking', 'include' ) );
		$this->assertSame( [ 'legacy_key', 'enable_tracking' ], $con->comps->opts_lookup->getXferExcluded() );
	}

	public function test_profile_actions_change_nothing_without_the_sync_capability() :void {
		$this->requireController()->opts->optSet( 'enable_tracking', 'Y' )->store();
		$repo = new ProfileRepository();
		$profile = $repo->ensureDefaultProfile();
		$this->assertNotEmpty( $profile );
		// Differs from the live site, so a copy from it would show.
		$this->assertTrue( $repo->saveOptionValues( $profile, [ 'enable_tracking' => 'N' ] ) );
		$before = $repo->configForProfile( $repo->findById( $profile->id ) );
		$this->enablePremiumCapabilities( [ 'import_export_level_1' ] );

		$payloads = [
			$this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileOptionsSave::SLUG, [
				'form_enc'    => [ FormParams::ENC_BASE64, FormParams::ENC_JSON ],
				'form_params' => \base64_encode( \wp_json_encode( [
					'all_opts_keys'   => 'enable_tracking',
					'enable_tracking' => $before[ 'options' ][ 'enable_tracking' ] === 'Y' ? 'N' : 'Y',
				] ) ),
			] ),
			$this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileOptionIncludeToggle::SLUG, [
				'key'    => 'enable_tracking',
				'status' => 'exclude',
			] ),
			$this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileOptionsIncludeToggle::SLUG, [
				'keys'   => 'display_plugin_badge',
				'status' => 'exclude',
			] ),
			$this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileCopyFromMaster::SLUG ),
		];

		foreach ( $payloads as $payload ) {
			$this->assertFalse( $payload[ 'success' ] );
		}
		$this->assertSame( $before, $repo->configForProfile( $repo->findById( $profile->id ) ) );
	}

	public function test_copy_from_master_updates_profile_values_and_preserves_profile_exclusions() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'display_plugin_badge', 'light' )
			->optSet( 'visitor_address_source', 'REMOTE_ADDR' )
			->optSet( 'enable_tracking', 'Y' )
			->optSet( 'xfer_excluded', [] )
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

		$con->opts
			->optSet( 'display_plugin_badge', 'dark' )
			->optSet( 'visitor_address_source', 'REMOTE_ADDR' )
			->optSet( 'enable_tracking', 'Y' )
			->optSet( 'xfer_excluded', [ 'display_plugin_badge' ] )
			->store();

		$payload = $this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileCopyFromMaster::SLUG );

		$this->assertTrue( $payload[ 'success' ] );
		$this->assertFalse( $payload[ 'page_reload' ] );
		$profile = $repo->findById( $profile->id );
		$this->assertNotEmpty( $profile );
		$config = $repo->configForProfile( $profile );
		$this->assertSame( 'dark', $config[ 'options' ][ 'display_plugin_badge' ] );
		$this->assertSame( 'REMOTE_ADDR', $config[ 'options' ][ 'visitor_address_source' ] );
		$this->assertSame( 'Y', $config[ 'options' ][ 'enable_tracking' ] );
		$this->assertSame( [ 'enable_tracking' ], $config[ 'excluded' ] );
	}

	public function test_new_profile_shares_the_masters_settings_whatever_it_excludes_from_its_own_imports() :void {
		$this->requireController()->opts
			->optSet( 'enable_tracking', 'Y' )
			->optSet( 'xfer_excluded', [ 'enable_tracking' ] )
			->store();

		$repo = new ProfileRepository();
		$config = $repo->configForProfile( $repo->ensureDefaultProfile() );
		$this->assertSame( 'Y', $config[ 'options' ][ 'enable_tracking' ] );
		$this->assertSame( [], $config[ 'excluded' ] );
	}

	public function test_profile_save_resolves_supported_option_types_without_mutating_live_options() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2', 'scan_pluginsthemes_local', 'scan_malware_local', 'scan_files_everywhere' ] );
		$con = $this->requireController();
		$liveAreas = $con->opts->optGet( 'file_scan_areas' );
		$profileAreas = [ 'plugins', 'malware_php', 'wpcontent' ];
		$profileKeys = [
			'admin_access_timeout',
			'bot_protection_locations',
			'display_plugin_badge',
			'enable_tracking',
			'file_scan_areas',
			'scan_path_exclusions',
		];
		$this->assertSame(
			[],
			\array_values( \array_diff( $profileKeys, ( new ProfileOptionsCatalog() )->profileableKeys() ) )
		);

		$con->opts
			->optSet( 'admin_access_timeout', 30 )
			->optSet( 'bot_protection_locations', [ 'password' ] )
			->optSet( 'display_plugin_badge', 'light' )
			->optSet( 'enable_tracking', 'Y' )
			->optSet( 'scan_path_exclusions', [ 'wp-content/existing/' ] )
			->store();
		// Storing corrects this list, so the live value is read back as stored.
		$liveExclusions = $con->opts->optGet( 'scan_path_exclusions' );

		$repo = new ProfileRepository();
		$profile = $repo->ensureDefaultProfile();
		$this->assertNotEmpty( $profile );

		$payload = $this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileOptionsSave::SLUG, [
			'form_enc'    => [ FormParams::ENC_BASE64, FormParams::ENC_JSON ],
			'form_params' => \base64_encode( \wp_json_encode( [
				'all_opts_keys'            => \implode( ',', $profileKeys ),
				'admin_access_timeout'     => '45',
				'bot_protection_locations' => [ 'login', 'register' ],
				'display_plugin_badge'     => 'dark',
				'file_scan_areas'          => $profileAreas,
				'scan_path_exclusions'     => "alpha,beta\n\n gamma,delta \n",
			] ) ),
		] );
		$this->assertTrue( $payload[ 'success' ] );

		$profile = $repo->findById( $profile->id );
		$this->assertNotEmpty( $profile );
		$config = $repo->configForProfile( $profile );
		$this->assertSame( 45, $config[ 'options' ][ 'admin_access_timeout' ] );
		$this->assertSame( [ 'login', 'register' ], $config[ 'options' ][ 'bot_protection_locations' ] );
		$this->assertSame( 'dark', $config[ 'options' ][ 'display_plugin_badge' ] );
		$this->assertSame( 'N', $config[ 'options' ][ 'enable_tracking' ] );
		$this->assertSame( [ 'alpha,beta', 'gamma,delta' ], $config[ 'options' ][ 'scan_path_exclusions' ] );
		// The grouped UI moves malware below plugins. The saved array keeps the original option order.
		$this->assertSame( [ 'malware_php', 'plugins', 'wpcontent' ], $config[ 'options' ][ 'file_scan_areas' ] );
		$this->assertSame( $liveAreas, $con->opts->optGet( 'file_scan_areas' ) );

		$this->assertSame( 30, $con->opts->optGet( 'admin_access_timeout' ) );
		$this->assertSame( [ 'password' ], $con->opts->optGet( 'bot_protection_locations' ) );
		$this->assertSame( 'light', $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertSame( 'Y', $con->opts->optGet( 'enable_tracking' ) );
		$this->assertSame( $liveExclusions, $con->opts->optGet( 'scan_path_exclusions' ) );

		$render = $this->routeRuntime()->processActionPayloadWithAdminBypass( ProfileOptionsForm::SLUG );
		$sections = \array_merge( ...\array_column( $render[ 'render_data' ][ 'vars' ][ 'groups' ], 'sections' ) );
		$options = \array_column( \array_merge( ...\array_column( $sections, 'options' ) ), null, 'key' );
		$this->assertSame( $config[ 'options' ][ 'file_scan_areas' ], $options[ 'file_scan_areas' ][ 'value' ] );
	}

	public function test_profile_catalog_excludes_sync_internal_state_and_hidden_options() :void {
		$con = $this->requireController();
		$keys = ( new ProfileOptionsCatalog() )->profileableKeys();

		foreach ( [
			'global_enable_plugin_features',
			'import_id',
			'import_url_ids',
			'importexport_enable',
			'importexport_handshake_expires_at',
			'importexport_masterurl',
			'importexport_network_invite_block_until',
			'importexport_pending_network_invites',
			'importexport_secretkey',
			'importexport_secretkey_expires_at',
			'importexport_sites_migrated_at',
			'enable_logger',
			'enable_live_log',
			NetworkInviteRepository::OPTION_KEY,
			NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY,
			'xfer_excluded',
		] as $internalKey ) {
			$this->assertNotContains( $internalKey, $keys );
		}

		foreach ( $keys as $key ) {
			$this->assertNotSame( 'section_hidden', $con->opts->optDef( $key )[ 'section' ] );
		}
		$this->assertContains( 'display_plugin_badge', $keys );
	}

	public function test_invalid_profile_values_do_not_refresh_profile_from_live_options() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'visitor_address_source', 'REMOTE_ADDR' )
			->store();

		$repo = new ProfileRepository();
		$profile = $repo->ensureDefaultProfile();
		$this->assertNotEmpty( $profile );
		$this->assertTrue( $repo->saveOptionValues( $profile, [
			'visitor_address_source' => 'AUTO_DETECT_IP',
		] ) );

		$payload = $this->routeRuntime()->processActionPayloadWithAdminBypass( ImportExportProfileOptionsSave::SLUG, [
			'form_enc'    => [ FormParams::ENC_BASE64, FormParams::ENC_JSON ],
			'form_params' => \base64_encode( \wp_json_encode( [
				'all_opts_keys'          => 'visitor_address_source',
				'visitor_address_source' => 'not-a-valid-address-source',
			] ) ),
		] );
		$this->assertFalse( $payload[ 'success' ] );

		$profile = $repo->findById( $profile->id );
		$this->assertNotEmpty( $profile );
		$this->assertSame( 'AUTO_DETECT_IP', $repo->configForProfile( $profile )[ 'options' ][ 'visitor_address_source' ] );
		$this->assertSame( 'REMOTE_ADDR', $con->opts->optGet( 'visitor_address_source' ) );
	}

	private function routeRuntime() :PluginAdminRouteRuntime {
		return new PluginAdminRouteRuntime();
	}

	private function newImportExportProfilesHandler( bool $useReadyCache ) :ProfilesDB {
		$con = $this->requireController();
		$dbDef = $con->db_con->getHandlers()[ ProfilesDB::DB_KEY ][ 'def' ];
		$dbDef[ 'table_prefix' ] = $con->getPluginPrefix( '_' );
		$handler = new ProfilesDB( $dbDef );
		$handler->use_table_ready_cache = $useReadyCache;
		return $handler;
	}

	private function dropImportExportProfilesTable( bool $resetDbCon = true ) :void {
		global $wpdb;

		$table = $this->requireController()->db_con->import_export_profiles->getTable();
		if ( $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ) === false ) {
			throw new \RuntimeException( 'Failed to drop the import/export profiles table: '.$wpdb->last_error );
		}
		Services::WpDb()->clearResultShowTables();
		if ( $resetDbCon ) {
			$this->requireController()->db_con->reset();
		}
	}

	private function recreateCanonicalImportExportProfilesTable() :void {
		$handler = $this->newImportExportProfilesHandler( false );
		$this->dropImportExportProfilesTable( false );
		$handler->execute();
		if ( !$handler->isReady() || !$handler->tableExists() ) {
			throw new \RuntimeException( 'Failed to restore the canonical import/export profiles table.' );
		}
		$this->requireController()->db_con->reset();
	}

	private function assertProfileRenderGroupsCoverProfileableKeysOnce( array $groups ) :void {
		$renderedKeys = [];
		foreach ( $groups as $group ) {
			$this->assertIsArray( $group );
			$this->assertArrayHasKey( 'sections', $group );
			$this->assertIsArray( $group[ 'sections' ] );
			foreach ( $group[ 'sections' ] as $section ) {
				$this->assertIsArray( $section );
				$this->assertArrayHasKey( 'options', $section );
				$this->assertIsArray( $section[ 'options' ] );
				foreach ( $section[ 'options' ] as $option ) {
					$this->assertIsArray( $option );
					$this->assertArrayHasKey( 'key', $option );
					$this->assertIsString( $option[ 'key' ] );
					$renderedKeys[] = $option[ 'key' ];
				}
			}
		}

		$profileableKeys = ( new ProfileOptionsCatalog() )->profileableKeys();
		$this->assertNotEmpty( $groups );
		$this->assertSame( \count( $renderedKeys ), \count( \array_unique( $renderedKeys ) ) );
		$this->assertEqualsCanonicalizing( $profileableKeys, $renderedKeys );
	}
}
