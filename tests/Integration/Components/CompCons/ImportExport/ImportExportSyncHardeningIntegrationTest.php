<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Components\CompCons\ImportExport;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginImportExport_UpdateNotified;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginImportExport_Export;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportSites\Ops\Handler as SitesDB;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Import;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\ObservationStore;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\SyncObservation;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SetupGuideState;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcuts;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcutMenu;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ServicesState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Core\General;
use PHPUnit\Framework\Attributes\DataProvider;

class ImportExportSyncHardeningIntegrationTest extends ShieldIntegrationTestCase {

	private const SOURCE_MASTER_URL = 'https://example.com';
	private const CONFIGURED_MASTER_URL = 'https://example.com/configured-master';

	private array $optionsSnapshot = [];
	private array $servicesSnapshot = [];
	private string $notifyCronHook = '';
	/** @var callable|null */
	private $httpStub = null;

	public function set_up() {
		parent::set_up();
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->servicesSnapshot = ServicesState::snapshot();
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [
			'importexport_enable',
			'importexport_masterurl',
			'importexport_handshake_expires_at',
			'import_id',
			'importexport_secretkey',
			'importexport_secretkey_expires_at',
			'display_plugin_badge',
			'fw_rule_overrides',
			'fw_rule_allows',
			'fw_rules_state',
			'enable_tracking',
			'xfer_excluded',
			SetupGuideState::OPT_KEY,
		] );
		$this->notifyCronHook = $this->requireController()->prefix( PluginImportExport_UpdateNotified::SLUG );
		\wp_clear_scheduled_hook( $this->notifyCronHook );
		\delete_option( $this->clientObservationOptionKey() );
	}

	public function tear_down() {
		if ( \is_callable( $this->httpStub ) ) {
			remove_filter( 'pre_http_request', $this->httpStub, 10 );
			$this->httpStub = null;
		}
		\wp_clear_scheduled_hook( $this->notifyCronHook );
		\delete_option( $this->clientObservationOptionKey() );
		$this->restoreSelectedOptions( $this->optionsSnapshot );
		ServicesState::restore( $this->servicesSnapshot );
		parent::tear_down();
	}

	#[DataProvider( 'firewallTransferModes' )]
	public function test_firewall_exceptions_only_change_on_manual_import( string $secret, ?bool $join, bool $manual ) :void {
		$opts = $this->requireController()->opts;
		$overrides = [ 942100 => 'log' ];
		$allows = [ [ 'rule' => 942100, 'path' => '/products', 'param' => 'q' ] ];
		$opts->optSet( 'fw_rule_overrides', $overrides )
			->optSet( 'fw_rule_allows', $allows )
			->optSet( 'display_plugin_badge', 'light' )
			->store();
		$this->stubImportResponse( [
			'fw_rule_overrides'    => [],
			'fw_rule_allows'       => [],
			'display_plugin_badge' => 'dark',
		] );

		( new Import() )->fromSite( self::SOURCE_MASTER_URL, $secret, $join );

		$this->assertSame( 'dark', $opts->optGet( 'display_plugin_badge' ) );
		$this->assertSame( $manual ? [] : $overrides, $opts->optGet( 'fw_rule_overrides' ) );
		$this->assertSame( $manual ? [] : $allows, $opts->optGet( 'fw_rule_allows' ) );
	}

	public static function firewallTransferModes() :array {
		$secret = \str_repeat( 'a', 40 );
		return [
			'registered client' => [ '', null, false ],
			'joining network'   => [ $secret, true, false ],
			'leaving network'   => [ $secret, false, false ],
			'import once'       => [ $secret, null, true ],
		];
	}

	public function test_connected_sidebar_shortcuts_replace_only_the_managed_list_and_clear_on_disconnect() :void {
		$store = new SidebarShortcuts();
		$menu = new SidebarShortcutMenu();
		$destinations = $menu->destinations();
		$this->assertTrue( $store->change( 'add', 'reports:list', $destinations ) );
		$reply = function ( array $ids ) :void {
			$this->stubRawImportResponse( \wp_json_encode( [
				'success' => true,
				'data'    => [
					'options'           => [ 'importexport_masterurl' => 'https://other.example.com' ],
					'sidebar_shortcuts' => $ids,
				],
			] ) );
		};
		$reply( [ 'tools:importexport', 'reports:list', 'tools:importexport' ] );
		( new Import() )->fromSite( self::SOURCE_MASTER_URL );
		$this->assertSame( [], $store->synced(), 'A one-time import must not leave locked shortcuts.' );
		( new Import() )->fromSite( self::SOURCE_MASTER_URL, '', true );
		$this->assertSame( [ 'tools:importexport', 'reports:list' ], $store->synced() );
		$this->assertCount( 2, $menu->items( $destinations ) );
		$reply( [ 'configure:login' ] );
		( new Import() )->fromSite( self::CONFIGURED_MASTER_URL );
		$this->assertSame( [ 'tools:importexport', 'reports:list' ], $store->synced() );
		( new Import() )->fromSite();
		$this->assertSame( [ 'configure:login' ], $store->synced() );
		$this->stubRawImportResponse( \wp_json_encode( [ 'success' => false, 'code' => 3, 'message' => 'retry later' ] ), 429 );
		( new Import() )->autoImportFromMaster();
		$this->assertSame( [ 'configure:login' ], $store->synced(), 'A failed sync must keep the last successful list.' );
		$reply( [] );
		( new Import() )->fromSite();
		$this->assertSame( [], $store->synced() );
		$reply( [ 'investigate:activity' ] );
		( new Import() )->fromSite();
		$this->requireController()->comps->import_export->disconnectMasterSite();
		$this->assertSame( [], $store->synced() );
		( new Import() )->fromSite( self::SOURCE_MASTER_URL, '', true );
		$this->assertSame( [ 'investigate:activity' ], $store->synced() );
		( new Import() )->fromSite( self::SOURCE_MASTER_URL, '', false );
		$this->assertSame( [], $store->synced() );
		$this->assertSame( [ 'reports:list' ], $store->local() );
		( new Import() )->fromSite( self::SOURCE_MASTER_URL, '', true );
		$this->requireController()->opts->optSet( 'importexport_masterurl', self::CONFIGURED_MASTER_URL )->store();
		$this->assertSame( [], $store->synced(), 'Changing master outside Network Sync must also release shortcuts.' );
	}

	public function test_join_and_subsequent_sync_keep_local_exclusions_even_with_an_older_master() :void {
		$opts = $this->requireController()->opts;
		$opts->optSet( 'display_plugin_badge', 'disabled' )
			 ->optSet( 'enable_tracking', 'N' )
			 ->optSet( 'xfer_excluded', [ 'enable_tracking' ] )->store();
		$this->stubImportResponse( [
			'display_plugin_badge' => 'light',
			'enable_tracking'      => 'Y',
			'xfer_excluded'        => [ 'display_plugin_badge' ],
		] );
		( new Import() )->fromSite( self::SOURCE_MASTER_URL, '', true );
		$this->assertSame( 'light', $opts->optGet( 'display_plugin_badge' ) );
		$this->assertSame( 'N', $opts->optGet( 'enable_tracking' ) );
		$this->assertSame( [ 'enable_tracking' ], $opts->optGet( 'xfer_excluded' ) );
		( new Import() )->fromSite();
		$this->assertSame( 'N', $opts->optGet( 'enable_tracking' ) );
		$opts->optSet( 'xfer_excluded', [] )->store();
		( new Import() )->fromSite();
		$this->assertSame( 'Y', $opts->optGet( 'enable_tracking' ) );
	}

	public function test_explicit_url_import_restores_local_master_url_and_enables_sync() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( SetupGuideState::OPT_KEY, [] )
			->optSet( 'importexport_enable', 'N' )
			->optSet( 'importexport_masterurl', 'https://current-master.example.com' )
			->store();

		$this->stubImportResponse( [
			'importexport_enable'    => 'N',
			'importexport_masterurl' => 'https://imported-master.example.com',
		] );

		( new Import() )->fromSite( self::SOURCE_MASTER_URL );

		$this->assertSame( 'Y', (string)$con->opts->optGet( 'importexport_enable' ) );
		$this->assertSame( 'https://current-master.example.com', (string)$con->opts->optGet( 'importexport_masterurl' ) );
		$this->assertFalse( ( new SetupGuideState() )->isDismissed() );
	}

	public function test_cron_import_preserves_local_sync_state_and_master_url() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( SetupGuideState::OPT_KEY, [] )
			->optSet( 'importexport_enable', 'N' )
			->optSet( 'importexport_masterurl', self::CONFIGURED_MASTER_URL )
			->store();

		$this->forceCronMode( true );
		$this->stubImportResponse( [
			'importexport_enable'    => 'Y',
			'importexport_masterurl' => 'https://imported-master.example.com',
		] );

		( new Import() )->fromSite();

		$this->assertSame( 'N', (string)$con->opts->optGet( 'importexport_enable' ) );
		$this->assertSame( self::CONFIGURED_MASTER_URL, (string)$con->opts->optGet( 'importexport_masterurl' ) );
		$this->assertFalse( ( new SetupGuideState() )->isDismissed() );
	}

	public function test_explicit_network_add_sets_requested_master_url() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_enable', 'N' )
			->optSet( 'importexport_masterurl', 'https://current-master.example.com' )
			->store();

		$this->stubImportResponse( [
			'importexport_enable'    => 'N',
			'importexport_masterurl' => 'https://imported-master.example.com',
		] );

		( new Import() )->fromSite( self::SOURCE_MASTER_URL, '', true );

		$this->assertSame( 'Y', (string)$con->opts->optGet( 'importexport_enable' ) );
		$this->assertSame( self::SOURCE_MASTER_URL, (string)$con->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_legacy_import_from_site_still_allows_private_master_url() :void {
		$con = $this->requireController();
		$privateMaster = 'http://10.0.0.25/private-master';
		$con->opts
			->optSet( 'importexport_enable', 'N' )
			->optSet( 'importexport_masterurl', '' )
			->store();

		$this->stubImportResponse( [
			'importexport_enable'    => 'N',
			'importexport_masterurl' => '',
		] );

		( new Import() )->fromSite( $privateMaster, '', true );

		$this->assertSame( 'Y', (string)$con->opts->optGet( 'importexport_enable' ) );
		$this->assertSame( $privateMaster, (string)$con->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_disconnect_clears_client_observation_after_master_url_is_stored() :void {
		$con = $this->requireController();
		$con->opts->optSet( 'importexport_masterurl', self::CONFIGURED_MASTER_URL )->store();
		\add_option( $this->clientObservationOptionKey(), SyncObservation::create(
			\time(),
			SyncObservation::PHASE_CLIENT_IMPORT,
			SyncObservation::RESULT_NETWORK_IMPORT_COMPLETED,
			SyncObservation::VERIFICATION_NOT_APPLICABLE,
			[ 'target_fingerprint' => SyncObservation::targetFingerprint( self::CONFIGURED_MASTER_URL ) ]
		), '', false );

		$con->comps->import_export->disconnectMasterSite();

		$this->assertSame( '', (string)$con->opts->optGet( 'importexport_masterurl' ) );
		$this->assertFalse( \get_option( $this->clientObservationOptionKey(), false ) );
	}

	public function test_auto_import_swallows_failed_outcome_and_persists_diagnostic() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_enable', 'Y' )
			->optSet( 'importexport_masterurl', self::CONFIGURED_MASTER_URL )
			->store();
		$this->stubRawImportResponse( \wp_json_encode( [
			'success' => false,
			'code'    => 3,
			'message' => 'retry later',
		] ), 429 );

		$result = ( new Import() )->autoImportFromMaster();

		$this->assertNull( $result );
		$observation = ( new ObservationStore() )->readClientImport();
		$this->assertIsArray( $observation );
		$this->assertSame( SyncObservation::RESULT_PARSED_REJECTION, $observation[ 'result' ] ?? null );
		$this->assertSame( 429, $observation[ 'http_status' ] ?? null );
		$this->assertSame( SyncObservation::ERROR_REMOTE_COOLDOWN, $observation[ 'error_category' ] ?? null );
	}

	public function test_multisite_keeps_observation_options_blog_local_and_registry_network_wide() :void {
		if ( !\is_multisite() ) {
			$this->markTestSkipped( 'Multisite-only observation isolation proof.' );
		}
		$this->assertTrue( \is_multisite() );

		$sitesDb = $this->requireDb( SitesDB::DB_KEY );
		$store = new ObservationStore();
		$repo = new SiteRepository();
		$originalBlogId = \get_current_blog_id();
		$originalObservation = SyncObservation::create(
			\time(),
			SyncObservation::PHASE_CLIENT_IMPORT,
			SyncObservation::RESULT_EMPTY_RESPONSE,
			SyncObservation::VERIFICATION_NOT_APPLICABLE
		);
		$secondaryObservation = SyncObservation::create(
			\time() + 1,
			SyncObservation::PHASE_CLIENT_IMPORT,
			SyncObservation::RESULT_INVALID_RESPONSE,
			SyncObservation::VERIFICATION_NOT_APPLICABLE
		);
		$secondaryBlogId = (int)self::factory()->blog->create();

		try {
			$row = $repo->upsertActive( 'https://network-client.example.com', SitesDB::SOURCE_MANUAL );
			$this->assertNotNull( $row );
			$tableName = $sitesDb->getTableSchema()->table;
			$this->assertTrue( $store->saveClientImport( $originalObservation ) );
			\switch_to_blog( $secondaryBlogId );
			$store->deleteClientImport();
			$this->assertTrue( $store->saveClientImport( $secondaryObservation ) );
			$this->assertSame( $secondaryObservation, $store->readClientImport() );
			$this->assertSame( $tableName, $sitesDb->getTableSchema()->table );
			$this->assertSame( $row->id, $repo->findById( $row->id, true )->id ?? null );

			\restore_current_blog();
			$this->assertSame( $originalBlogId, \get_current_blog_id() );
			$this->assertSame( $originalObservation, $store->readClientImport() );
			$this->assertSame( $tableName, $sitesDb->getTableSchema()->table );
			$this->assertSame( $row->id, $repo->findById( $row->id, true )->id ?? null );
		}
		finally {
			while ( \get_current_blog_id() !== $originalBlogId && \restore_current_blog() ) {
			}
			\switch_to_blog( $secondaryBlogId );
			$store->deleteClientImport();
			\restore_current_blog();
			$store->deleteClientImport();
			\wpmu_delete_blog( $secondaryBlogId, true );
		}
	}

	public function test_notify_noops_when_local_sync_is_disabled() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_enable', 'N' )
			->optSet( 'importexport_masterurl', self::CONFIGURED_MASTER_URL )
			->store();
		$this->captureShieldEvents();

		$accepted = $con->comps->import_export->runOptionsUpdateNotified();

		$this->assertFalse( $accepted );
		$this->assertFalse( \wp_next_scheduled( $this->notifyCronHook ) );
		$this->assertCount( 0, $this->getCapturedEventsByKey( 'import_notify_received' ) );
	}

	public function test_notify_schedules_due_now_when_local_sync_is_enabled_and_master_is_configured() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_enable', 'Y' )
			->optSet( 'importexport_masterurl', self::CONFIGURED_MASTER_URL )
			->store();
		$this->captureShieldEvents();
		$before = \time();

		$accepted = $con->comps->import_export->runOptionsUpdateNotified();

		$scheduled = \wp_next_scheduled( $this->notifyCronHook );
		$this->assertTrue( $accepted );
		$this->assertGreaterThanOrEqual( $before, $scheduled );
		$this->assertLessThanOrEqual( \time() + 1, $scheduled );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'import_notify_received' ) );
	}

	public function test_notify_replaces_future_import_event_with_due_now_event() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_enable', 'Y' )
			->optSet( 'importexport_masterurl', self::CONFIGURED_MASTER_URL )
			->store();
		$future = \time() + 300;
		\wp_schedule_single_event( $future, $this->notifyCronHook );
		$this->assertSame( $future, \wp_next_scheduled( $this->notifyCronHook ) );

		$accepted = $con->comps->import_export->runOptionsUpdateNotified();

		$this->assertTrue( $accepted );
		$this->assertLessThan( $future, \wp_next_scheduled( $this->notifyCronHook ) );
	}

	#[DataProvider( 'provideUpdateNotifiedOutcomes' )]
	public function test_update_notified_action_answers_only_a_site_that_pulls_from_a_master(
		string $enabled,
		string $masterUrl,
		bool $pulls
	) :void {
		$this->requireController()->opts
			->optSet( 'importexport_enable', $enabled )
			->optSet( 'importexport_masterurl', $masterUrl )
			->store();

		$action = new PluginImportExport_UpdateNotified( [
			'master_url' => 'https://example.com/other-master',
			'id'         => 'other-import-id',
		] );
		$method = new \ReflectionMethod( $action, 'exec' );
		$method->setAccessible( true );
		$terminated = false;
		$ajaxFilter = '__return_true';
		$dieFilter = static fn() => static function () :void {
			throw new ImportExportSyncHardeningWpDieException();
		};
		\add_filter( 'wp_doing_ajax', $ajaxFilter );
		\add_filter( 'wp_die_ajax_handler', $dieFilter );
		\ob_start();
		try {
			$method->invoke( $action );
		}
		catch ( ImportExportSyncHardeningWpDieException $e ) {
			$terminated = true;
		}
		finally {
			\remove_filter( 'wp_die_ajax_handler', $dieFilter );
			\remove_filter( 'wp_doing_ajax', $ajaxFilter );
			$output = (string)\ob_get_clean();
		}

		$this->assertSame( $pulls, \wp_next_scheduled( $this->notifyCronHook ) !== false );
		if ( $pulls ) {
			$this->assertTrue( $terminated );
			$this->assertSame( [], \json_decode( $output, true ) );
		}
		else {
			// Nothing is sent and the request carries on, so the site shows its ordinary page.
			$this->assertFalse( $terminated );
			$this->assertSame( '', $output );
		}
	}

	public static function provideUpdateNotifiedOutcomes() :array {
		return [
			'linked to a master' => [ 'Y', self::CONFIGURED_MASTER_URL, true ],
			'sync off'           => [ 'N', self::CONFIGURED_MASTER_URL, false ],
			'no master'          => [ 'Y', '', false ],
		];
	}

	public function test_secret_key_verification_accepts_exact_match() :void {
		$this->seedSecretKey( 'fixture-import-export-secret' );

		$this->assertTrue(
			$this->requireController()->comps->import_export->verifySecretKey( 'fixture-import-export-secret' )
		);
	}

	#[DataProvider( 'invalidSecretProvider' )]
	public function test_secret_key_verification_rejects_non_exact_values( string $stored, string $provided ) :void {
		$this->seedSecretKey( $stored );

		$this->assertFalse(
			$this->requireController()->comps->import_export->verifySecretKey( $provided )
		);
	}

	public static function invalidSecretProvider() :array {
		return [
			'empty provided secret'   => [ 'fixture-import-export-secret', '' ],
			'mismatched secret'       => [ 'fixture-import-export-secret', 'fixture-import-export-secret-2' ],
			'numeric-looking secret'  => [ '12345', '12346' ],
			'zero exponent loose hit' => [ '0e123456789', '0' ],
			'zero exponent mismatch'  => [ '0e123456789', '0e987654321' ],
		];
	}

	private function forceCronMode( bool $isCron ) :void {
		ServicesState::mergeItems( [
			'service_wpgeneral' => new class( $isCron ) extends General {

				private bool $isCron;

				public function __construct( bool $isCron ) {
					$this->isCron = $isCron;
				}

				public function isCron() :bool {
					return $this->isCron;
				}
			}
		] );
	}

	private function stubImportResponse( array $options ) :void {
		$this->stubRawImportResponse( \wp_json_encode( [
			'success' => true,
			'data'    => [
				'options' => $options,
				'ip_rules' => [],
			],
		] ) );
	}

	private function stubRawImportResponse( string $body, int $status = 200 ) :void {
		if ( \is_callable( $this->httpStub ) ) {
			remove_filter( 'pre_http_request', $this->httpStub, 10 );
		}

		$this->httpStub = static function ( $pre, $args, $url ) use ( $body, $status ) {
			if ( !\is_string( $url ) ) {
				return $pre;
			}
			$query = [];
			\parse_str( (string)( \wp_parse_url( $url, \PHP_URL_QUERY ) ?? '' ), $query );
			if ( (string)( $query[ 'ex' ] ?? '' ) !== PluginImportExport_Export::SLUG ) {
				return $pre;
			}

			return [
				'headers'  => [],
				'body'     => $body,
				'response' => [
					'code'    => $status,
					'message' => $status >= 400 ? 'Error' : 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $this->httpStub, 10, 3 );
	}

	private function seedSecretKey( string $secret ) :void {
		$this->requireController()->opts
			->optSet( 'importexport_secretkey', $secret )
			->optSet( 'importexport_secretkey_expires_at', \time() + \DAY_IN_SECONDS )
			->store();
	}

	private function clientObservationOptionKey() :string {
		return $this->requireController()->prefix( 'importexport_client_observation', '_' );
	}
}

class ImportExportSyncHardeningWpDieException extends \Error {
}
