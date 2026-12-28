<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Options\OptionsFormFor;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Reports\PrivacyData;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportSites\Ops\Handler as SitesDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\PluginTelemetry;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\GetOptionsForZoneComponents;

class PrivacyDataIntegrationTest extends ShieldIntegrationTestCase {

	private array $snapshot;

	public function set_up() {
		parent::set_up();
		$this->loginAsSecurityAdmin();
		$this->snapshot = $this->snapshotSelectedOptions( [
			'file_scan_areas', 'enable_core_file_integrity_scan', 'enable_tracking', 'global_enable_plugin_features', 'enable_password_policies', 'pass_prevent_pwned',
			'cs_block', 'cs_enroll_id', 'importexport_enable', 'importexport_masterurl', 'enable_comments_human_spam_filter',
			'enable_email_authentication', 'email_can_send_verified_at', 'suresend_emails',
		] );
	}

	public function tear_down() {
		$this->disablePremiumCapabilities();
		$this->restoreSelectedOptions( $this->snapshot );
		parent::tear_down();
	}

	public function test_malware_privacy_row_tracks_automatic_reporting() :void {
		$this->enablePremiumCapabilities( [ 'scan_pluginsthemes_local', 'scan_malware_local', 'scan_malware_malai' ] );
		$opts = $this->requireController()->opts;
		$opts->optSet( 'enable_core_file_integrity_scan', 'Y' )->optSet( 'file_scan_areas', [ 'plugins' ] );
		$manual = $this->sections()[ 'active' ][ 'rows' ][ 'malware' ];
		$this->assertSame( 'Status checks and files you submit manually', $manual[ 'trigger' ] );
		$opts->optSet( 'file_scan_areas', [ 'plugins', 'malware_php' ] );
		$automatic = $this->sections()[ 'active' ][ 'rows' ][ 'malware' ];
		$this->assertSame( 'After a scan or when you submit a file', $automatic[ 'trigger' ] );
		$opts->optSet( 'global_enable_plugin_features', 'N' );
		$this->assertSame( $manual[ 'trigger' ], $this->sections()[ 'active' ][ 'rows' ][ 'malware' ][ 'trigger' ] );
	}

	public function test_pro_telemetry_follows_consent_and_can_be_vetoed() :void {
		$this->enablePremiumCapabilities();
		$con = $this->requireController();
		$this->assertTrue( $con->isPremiumActive() );
		$con->opts->optSet( 'enable_tracking', 'N' );
		$telemetry = new PluginTelemetry();
		$this->assertFalse( $telemetry->isEnabled() );
		$this->assertArrayHasKey( 'telemetry', $this->sections()[ 'off' ][ 'rows' ] );

		$con->opts->optSet( 'enable_tracking', 'Y' );
		$this->assertTrue( $telemetry->isEnabled() );
		$this->assertArrayHasKey( 'telemetry', $this->sections()[ 'active' ][ 'rows' ] );
		add_filter( 'shield/can_send_telemetry', '__return_false' );
		try {
			$this->assertFalse( $telemetry->isEnabled() );
			$this->assertArrayHasKey( 'telemetry', $this->sections()[ 'off' ][ 'rows' ] );
		}
		finally {
			remove_filter( 'shield/can_send_telemetry', '__return_false' );
		}
	}

	public function test_forced_telemetry_cannot_bypass_consent() :void {
		$this->enablePremiumCapabilities();
		$opts = $this->requireController()->opts;
		$telemetry = new class extends PluginTelemetry {
			public int $collections = 0;

			public function collectTrackingData() :array {
				++$this->collections;
				return [];
			}
		};
		add_filter( 'shield/can_send_telemetry', '__return_true' );
		try {
			$opts->optSet( 'enable_tracking', 'N' );
			$telemetry->collectAndSend( true );
			$this->assertSame( 0, $telemetry->collections );
			$opts->optSet( 'enable_tracking', 'Y' );
			$telemetry->collectAndSend( true );
			$this->assertSame( 1, $telemetry->collections );
		}
		finally {
			remove_filter( 'shield/can_send_telemetry', '__return_true' );
		}
	}

	public function test_blocklist_and_dictionary_follow_their_own_settings() :void {
		$this->enablePremiumCapabilities();
		$con = $this->requireController();
		$con->opts->optSet( 'global_enable_plugin_features', 'Y' )
				  ->optSet( 'cs_block', 'disabled' )
				  ->optSet( 'enable_comments_human_spam_filter', 'N' );
		$off = $this->sections()[ 'off' ][ 'rows' ];
		foreach ( [ 'blocklist', 'crowdsec', 'spam' ] as $feature ) {
			$this->assertArrayHasKey( $feature, $off );
		}
		$con->opts->optSet( 'cs_block', 'block' )
				  ->optSet( 'enable_comments_human_spam_filter', 'Y' );
		$live = $con->is_mode_live;
		try {
			$con->is_mode_live = false;
			$sections = $this->sections();
			foreach ( [ 'blocklist', 'spam' ] as $feature ) {
				$this->assertArrayHasKey( $feature, $sections[ 'active' ][ 'rows' ] );
			}
			$this->assertArrayHasKey( 'crowdsec', $sections[ 'off' ][ 'rows' ] );
			$con->is_mode_live = true;
			$active = $this->sections()[ 'active' ][ 'rows' ];
			$this->assertArrayHasKey( 'crowdsec', $active );
			$this->assertSame( 'enable_core_file_integrity_scan,file_scan_areas', $active[ 'integrity' ][ 'drawer' ][ 'option_keys' ] );
			$this->assertGreaterThan( \count( $sections[ 'active' ][ 'rows' ][ 'integrity' ][ 'fields' ] ), \count( $active[ 'integrity' ][ 'fields' ] ) );
		}
		finally {
			$con->is_mode_live = $live;
		}
	}

	public function test_sync_shows_configured_transfers_without_disclosing_site_addresses() :void {
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->requireDb( SitesDB::DB_KEY );
		$opts = $this->requireController()->opts;
		$opts->optSet( 'importexport_enable', 'Y' )->optSet( 'importexport_masterurl', '' );
		$this->assertArrayHasKey( 'sync', $this->sections()[ 'off' ][ 'rows' ] );

		$opts->optSet( 'importexport_masterurl', 'https://master.example.org/network/?key=private' );
		$import = $this->sections()[ 'active' ][ 'rows' ][ 'sync' ];
		$this->assertNotEmpty( $import[ 'settings_url' ] );
		$this->assertStringNotContainsString( 'master.example.org', (string)wp_json_encode( $import ) );

		$repo = new SiteRepository();
		$client = 'https://client.example.org/blog';
		$this->assertNotNull( $repo->upsertActive( $client, SitesDB::SOURCE_MANUAL ) );
		$both = $this->sections()[ 'active' ][ 'rows' ][ 'sync' ];
		$this->assertStringNotContainsString( 'client.example.org', (string)wp_json_encode( $both ) );
		$this->assertGreaterThan( \count( $import[ 'fields' ] ), \count( $both[ 'fields' ] ) );
		$repo->softDeleteUrl( $client );
		$this->assertSame( $import[ 'fields' ], $this->sections()[ 'active' ][ 'rows' ][ 'sync' ][ 'fields' ] );
		$opts->optSet( 'importexport_enable', 'N' );
		$this->assertArrayHasKey( 'sync', $this->sections()[ 'off' ][ 'rows' ] );
	}

	public function test_crowdsec_enrolment_requires_blocking_and_a_usable_id() :void {
		$opts = $this->requireController()->opts;
		$opts->optSet( 'global_enable_plugin_features', 'Y' )
			 ->optSet( 'cs_block', 'block' )
			 ->optSet( 'cs_enroll_id', '---' );
		$this->assertArrayHasKey( 'enrolment', $this->sections()[ 'off' ][ 'rows' ] );
		$opts->optSet( 'cs_enroll_id', 'example123' );
		$active = $this->sections()[ 'active' ][ 'rows' ];
		$this->assertSame( 'cs_enroll_id', $active[ 'enrolment' ][ 'drawer' ][ 'option_keys' ] );
		$this->assertSame( 'cs_block', $active[ 'blocklist' ][ 'drawer' ][ 'option_keys' ] );
		$opts->optSet( 'cs_block', 'disabled' );
		$this->assertArrayHasKey( 'enrolment', $this->sections()[ 'off' ][ 'rows' ] );
	}

	public function test_suresend_requires_verified_email_and_login_code_delivery() :void {
		$this->enablePremiumCapabilities( [ '2fa_sure_send' ] );
		$opts = $this->requireController()->opts;
		$opts->optSet( 'global_enable_plugin_features', 'Y' )
			 ->optSet( 'enable_email_authentication', 'Y' )
			 ->optSet( 'email_can_send_verified_at', 0 )
			 ->optSet( 'suresend_emails', [ '2fa' ] );
		$this->assertArrayHasKey( 'suresend', $this->sections()[ 'off' ][ 'rows' ] );
		$opts->optSet( 'email_can_send_verified_at', 1234567890 );
		$this->assertArrayHasKey( 'suresend', $this->sections()[ 'active' ][ 'rows' ] );
		$opts->optSet( 'suresend_emails', [] );
		$this->assertArrayHasKey( 'suresend', $this->sections()[ 'off' ][ 'rows' ] );
	}

	public function test_password_check_needs_parent_policy() :void {
		$opts = $this->requireController()->opts;
		$opts->optSet( 'global_enable_plugin_features', 'Y' )
			 ->optSet( 'pass_prevent_pwned', 'Y' )
			 ->optSet( 'enable_password_policies', 'N' );
		$this->assertArrayHasKey( 'passwords', $this->sections()[ 'off' ][ 'rows' ] );
		$opts->optSet( 'enable_password_policies', 'Y' );
		$this->assertArrayHasKey( 'passwords', $this->sections()[ 'active' ][ 'rows' ] );
	}

	public function test_drawers_render_every_requested_option_in_their_configure_panel() :void {
		foreach ( $this->sections() as $section ) {
			foreach ( $section[ 'rows' ] as $key => $row ) {
				$drawer = $row[ 'drawer' ];
				if ( !empty( $drawer ) ) {
					$keys = \explode( ',', $drawer[ 'option_keys' ] );
					$form = new class( [
						'options'         => ( new GetOptionsForZoneComponents() )->run( \explode( ',', $drawer[ 'zone_component_slug' ] ), $keys ),
						'configure_panel' => $drawer[ 'configure_panel' ],
						'form_context'    => $drawer[ 'form_context' ],
					] ) extends OptionsFormFor {
						public function shownKeys() :array {
							return $this->getRenderData()[ 'vars' ][ 'all_opts_keys' ];
						}
					};
					$this->assertEqualsCanonicalizing( $keys, $form->shownKeys(), $key );
				}
			}
		}
	}

	private function sections() :array {
		return ( new class extends PrivacyData {
			public function sections() :array {
				return $this->getRenderData()[ 'vars' ][ 'sections' ];
			}
		} )->sections();
	}
}
