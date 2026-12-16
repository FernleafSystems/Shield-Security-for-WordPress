<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\{
	ActionData,
	ActionProcessor,
	CaptureAjaxAction,
	CapturePluginAction,
	Actions\ImportExportNetworkInviteAccept,
	Actions\ImportExportNetworkInviteReject,
	Actions\PluginImportFromSite,
	Actions\PluginImportExport_NetworkInviteRequest,
	Exceptions\SecurityAdminRequiredException
};
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportProfiles\Ops\Handler as ProfilesDB;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportSites\Ops\Handler as SitesDB;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\NetworkInviteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\{
	ObservationPresenter,
	SyncObservation
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\PluginNotices\ImportExportNetworkInvite;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SetupGuideState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Support\CurrentRequestFixture;
use FernleafSystems\Wordpress\Services\Services;

class ImportExportNetworkInviteIntegrationTest extends ShieldIntegrationTestCase {

	use CurrentRequestFixture;

	private const MASTER_INVITE_URL = 'https://93.184.216.31/master-invite';
	private const UNAVAILABLE_MASTER_URL = 'https://93.184.216.32/unavailable-master';
	private const NOTICE_MASTER_URL = 'https://93.184.216.33/notice-master';
	private const REJECT_MASTER_URL = 'https://93.184.216.34/reject-master';
	private const CONFIRM_MASTER_URL = 'https://93.184.216.35/confirm-master';
	private const DISABLED_ACCEPT_MASTER_URL = 'https://93.184.216.36/disabled-accept-master';
	private const ACCEPT_MASTER_URL = 'https://93.184.216.37/accept-master';
	private const SECADMIN_MASTER_URL = 'https://93.184.216.38/secadmin-master';
	private const AJAX_MASTER_URL = 'https://93.184.216.39/ajax-master';
	private const DIRECT_MASTER_URL = 'https://93.184.216.40/direct-master';
	private const GET_MASTER_URL = 'https://93.184.216.41/get-master';
	private const SECOND_MASTER_URL = 'https://93.184.216.42/second-master';
	private const CONNECTED_MASTER_URL = 'https://93.184.216.43/connected-master';
	private const ACTIVE_CLIENT_MASTER_URL = 'https://93.184.216.44/active-client-master';
	private const LEGACY_CLIENT_MASTER_URL = 'https://93.184.216.45/legacy-client-master';
	private const COOLDOWN_MASTER_URL = 'https://93.184.216.46/cooldown-master';
	private const STALE_MASTER_URL = 'https://93.184.216.47/stale-master';
	private const SAME_HOST_HOME = 'https://93.184.216.48/import4';
	private const SAME_HOST_MASTER_URL = 'https://93.184.216.48/import3';
	private const ROOT_SAME_HOST_HOME = 'https://93.184.216.49';
	private const ROOT_SAME_HOST_MASTER_URL = 'https://93.184.216.49/import4';
	private const REVOKED_ACCEPT_MASTER_URL = 'https://93.184.216.50/revoked-accept-master';
	private const HOSTILE_REJECTION_MASTER_URL = 'https://93.184.216.51/hostile-rejection-master';

	private array $optionsSnapshot = [];
	private array $requestSnapshot = [];

	public function set_up() {
		parent::set_up();
		$this->loginAsSecurityAdmin();
		$this->enablePremiumCapabilities( [ 'import_export_level_2' ] );
		$this->requireDb( ProfilesDB::DB_KEY );
		$this->requireDb( SitesDB::DB_KEY );
		$this->requestSnapshot = $this->snapshotCurrentRequestState();
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [
			'importexport_enable',
			'importexport_masterurl',
			'importexport_whitelist',
			'importexport_pending_network_invites',
			'importexport_network_invite_block_until',
			'importexport_sites_migrated_at',
			'importexport_handshake_expires_at',
			'import_id',
			'xfer_excluded',
			SetupGuideState::OPT_KEY,
		] );
		$this->requireController()->opts
								  ->optSet( 'importexport_enable', 'N' )
								  ->optSet( 'importexport_masterurl', '' )
								  ->optSet( 'importexport_whitelist', [] )
								  ->optSet( SetupGuideState::OPT_KEY, [] )
								  ->optSet( NetworkInviteRepository::OPTION_KEY, [] )
								  ->optSet( NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY, 0 )
								  ->optSet( 'importexport_sites_migrated_at', 1 )
								  ->store();
		\delete_option( $this->clientObservationOptionKey() );
		\add_filter( 'pre_http_request', [ $this, 'mockMasterExportResponse' ], 10, 3 );
	}

	public function tear_down() {
		\remove_filter( 'pre_http_request', [ $this, 'mockMasterExportResponse' ], 10 );
		\delete_option( $this->clientObservationOptionKey() );
		$this->restoreSelectedOptions( $this->optionsSnapshot );
		$this->restoreCurrentRequestState( $this->requestSnapshot );
		parent::tear_down();
	}

	public function test_anonymous_invite_request_rejects_disabled_import_export_without_mutation_or_payload() :void {
		$payload = $this->submitAnonymousInvite( self::MASTER_INVITE_URL );

		$this->assertSame( [], $payload );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
		$this->assertSame( 'N', (string)$this->requireController()->opts->optGet( 'importexport_enable' ) );
		$this->assertSame( [], $this->requireController()->db_con->import_export_sites->getQuerySelector()->queryWithResult() ?? [] );
	}

	public function test_anonymous_invite_request_rejects_unavailable_import_export_without_mutation_or_payload() :void {
		$this->disablePremiumCapabilities();
		$this->requireController()->opts->optSet( 'importexport_enable', 'Y' )->store();

		$payload = $this->submitAnonymousInvite( self::UNAVAILABLE_MASTER_URL );

		$this->assertSame( [], $payload );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
		$this->assertFalse( $this->requireController()->comps->import_export->isSyncAvailable() );
		$this->assertFalse( $this->requireController()->comps->import_export->isSyncEnabled() );
	}

	public function test_anonymous_invite_request_stores_only_pending_invite_when_import_export_enabled_without_payload() :void {
		$this->enableSync();

		$payload = $this->submitAnonymousInvite( self::MASTER_INVITE_URL );

		$this->assertSame( [], $payload );
		$this->assertCount( 1, ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
		$this->assertSame( 'Y', (string)$this->requireController()->opts->optGet( 'importexport_enable' ) );
		$this->assertSame( [], $this->requireController()->db_con->import_export_sites->getQuerySelector()->queryWithResult() ?? [] );
	}

	public function test_anonymous_invite_rejects_unsafe_url_without_mutation_or_payload() :void {
		$this->enableSync();

		$payload = $this->submitAnonymousInvite( 'http://127.0.0.1' );

		$this->assertSame( [], $payload );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_get_invite_request_does_not_mutate_state() :void {
		$this->enableSync();

		$payload = $this->submitAnonymousInvite( self::GET_MASTER_URL, 'GET' );

		$this->assertSame( [], $payload );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_post_invite_request_ignores_master_url_outside_post_body() :void {
		$this->enableSync();
		$this->applyCurrentRequestState(
			[
				'REQUEST_METHOD' => 'POST',
			],
			[],
			[]
		);

		$payload = ( new ActionProcessor() )->processAction( PluginImportExport_NetworkInviteRequest::SLUG, [
			'master_url' => self::MASTER_INVITE_URL,
		] )->payload();

		$this->assertSame( [], $payload );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_expired_invites_stop_blocking_new_ones_and_are_removed_hourly() :void {
		$this->enableSync();
		$con = $this->requireController();
		$repo = new NetworkInviteRepository();
		$invite = $repo->receive( self::MASTER_INVITE_URL );
		$con->comps->import_export->runHourlyCron();
		$this->assertSame( $invite, $repo->first() );

		$stored = $con->opts->optGet( NetworkInviteRepository::OPTION_KEY );
		$stored[ $invite[ 'id' ] ][ 'created_at' ] = Services::Request()->ts() - \WEEK_IN_SECONDS;
		$con->opts->optSet( NetworkInviteRepository::OPTION_KEY, $stored )->store();
		$this->assertNull( $repo->find( $invite[ 'id' ] ) );
		$this->assertTrue( $repo->canReceiveInvite() );
		$con->comps->import_export->runHourlyCron();
		$this->assertSame( [], $con->opts->optGet( NetworkInviteRepository::OPTION_KEY ) );
		$this->assertNotNull( $repo->receive( self::SECOND_MASTER_URL ) );
	}

	public function test_pending_invites_are_single_and_ignore_followup_requests() :void {
		$this->enableSync();
		$repo = new NetworkInviteRepository();
		$first = $repo->receive( self::MASTER_INVITE_URL );
		$duplicate = $repo->receive( self::MASTER_INVITE_URL );
		$second = $repo->receive( self::SECOND_MASTER_URL );

		$pending = $repo->pending();
		$this->assertIsArray( $first );
		$this->assertNull( $duplicate );
		$this->assertNull( $second );
		$this->assertCount( 1, $pending );
		$this->assertSame( self::MASTER_INVITE_URL, $pending[ 0 ][ 'master_url' ] );
		$this->assertSame( $first[ 'updated_at' ], $pending[ 0 ][ 'updated_at' ] );
		$this->assertNull( $repo->find( \hash( 'sha256', self::SECOND_MASTER_URL ) ) );
	}

	public function test_anonymous_invite_request_rejects_when_site_already_has_master_url_without_mutation_or_payload() :void {
		$this->enableSync();
		$this->requireController()->opts->optSet( 'importexport_masterurl', 'https://master.example.com' )->store();

		$payload = $this->submitAnonymousInvite( self::CONNECTED_MASTER_URL );

		$this->assertSame( [], $payload );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( [], $this->requireController()->opts->optGet( NetworkInviteRepository::OPTION_KEY ) );
	}

	public function test_anonymous_invite_request_rejects_when_site_has_active_client_rows_without_mutation_or_payload() :void {
		$this->enableSync();
		( new SiteRepository() )->upsertActive( 'https://93.184.216.72/client-site', SitesDB::SOURCE_MANUAL, '', true );

		$payload = $this->submitAnonymousInvite( self::ACTIVE_CLIENT_MASTER_URL );

		$this->assertSame( [], $payload );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( [], $this->requireController()->opts->optGet( NetworkInviteRepository::OPTION_KEY ) );
	}

	public function test_anonymous_invite_request_rejects_when_legacy_client_rows_import_as_active_without_payload() :void {
		$this->enableSync();
		$this->requireController()->opts
								  ->optSet( 'importexport_sites_migrated_at', 0 )
								  ->optSet( 'importexport_whitelist', [ 'https://93.184.216.73/legacy-client' ] )
								  ->store();

		$payload = $this->submitAnonymousInvite( self::LEGACY_CLIENT_MASTER_URL );

		$this->assertSame( [], $payload );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertGreaterThan( 0, ( new SiteRepository() )->countActiveRows() );
	}

	public function test_notice_is_non_dismissible_and_links_to_review() :void {
		$this->enableSync();
		$invite = ( new NetworkInviteRepository() )->receive( self::NOTICE_MASTER_URL );

		$notice = ( new ImportExportNetworkInvite() )->check();

		$this->assertIsArray( $notice );
		$this->assertFalse( (bool)$notice[ 'can_dismiss' ] );
		$this->assertContains( 'shield_admin_top_page', $notice[ 'locations' ] );
		$this->assertStringContainsString( $invite[ 'id' ], \implode( ' ', $notice[ 'text' ] ) );
	}

	public function test_reject_clears_invite_without_sync_state_change() :void {
		$this->enableSync();
		$invite = ( new NetworkInviteRepository() )->receive( self::REJECT_MASTER_URL );

		$payload = ( new ActionProcessor() )->processAction( ImportExportNetworkInviteReject::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'invite_id' => $invite[ 'id' ],
			],
		] ) )->payload();

		$this->assertTrue( $payload[ 'success' ] );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertGreaterThan( Services::Request()->ts(), (int)$this->requireController()->opts->optGet( NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY ) );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
		$this->assertSame( 'Y', (string)$this->requireController()->opts->optGet( 'importexport_enable' ) );
	}

	public function test_upgrading_shortens_a_week_long_invite_pause_without_restarting_it() :void {
		$repo = new NetworkInviteRepository();
		$rejectedAt = Services::Request()->ts() - 1800;
		$this->requireController()->opts->optSet( NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY, $rejectedAt + \WEEK_IN_SECONDS )->store();
		$repo->shortenLegacyCooldown();
		$this->assertSame( $rejectedAt + \HOUR_IN_SECONDS, $repo->blockUntil() );
		$repo->shortenLegacyCooldown();
		$this->assertSame( $rejectedAt + \HOUR_IN_SECONDS, $repo->blockUntil() );
	}

	public function test_rejected_invite_blocks_future_invites_for_one_hour() :void {
		$this->enableSync();
		$repo = new NetworkInviteRepository();
		$invite = $repo->receive( self::REJECT_MASTER_URL );
		( new ActionProcessor() )->processAction( ImportExportNetworkInviteReject::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'invite_id' => $invite[ 'id' ],
			],
		] ) );

		$this->assertSame( Services::Request()->ts() + \HOUR_IN_SECONDS, $repo->blockUntil() );
		$blockedPayload = $this->submitAnonymousInvite( self::COOLDOWN_MASTER_URL );
		$this->assertSame( [], $blockedPayload );
		$this->assertSame( [], $repo->pending() );
		$this->assertSame( [], $this->requireController()->opts->optGet( NetworkInviteRepository::OPTION_KEY ) );

		$this->requireController()->opts->optSet( NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY, Services::Request()->ts() - 1 )->store();
		$expiredPayload = $this->submitAnonymousInvite( self::COOLDOWN_MASTER_URL );

		$this->assertSame( [], $expiredPayload );
		$this->assertCount( 1, $repo->pending() );
		$this->assertSame( self::COOLDOWN_MASTER_URL, $repo->first()[ 'master_url' ] );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'incompleteConsentProvider' )]
	public function test_accept_requires_both_checkboxes_and_keeps_invite_on_failure( string $checked ) :void {
		$this->enableSync();
		$invite = ( new NetworkInviteRepository() )->receive( self::CONFIRM_MASTER_URL );

		$payload = ( new ActionProcessor() )->processAction( ImportExportNetworkInviteAccept::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'invite_id' => $invite[ 'id' ],
				$checked    => 'Y',
			],
		] ) )->payload();

		$this->assertFalse( $payload[ 'success' ] );
		$this->assertNotNull( ( new NetworkInviteRepository() )->find( $invite[ 'id' ] ) );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
	}

	public static function incompleteConsentProvider() :array {
		return [ 'trust only' => [ 'trust' ], 'overwrite only' => [ 'confirm' ] ];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'incompleteConsentProvider' )]
	public function test_manual_import_requires_both_checkboxes_before_contacting_master( string $checked ) :void {
		$this->enableSync();
		$payload = ( new ActionProcessor() )->processAction( PluginImportFromSite::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'MasterSiteUrl' => self::ACCEPT_MASTER_URL,
				'ShieldNetwork' => 'Y',
				$checked        => 'Y',
			],
		] ) )->payload();

		$this->assertFalse( $payload[ 'success' ] );
		$this->assertSame( '', $this->requireController()->comps->import_export->getImportExportMasterImportUrl() );
		$this->assertFalse( \get_option( $this->clientObservationOptionKey() ) );
	}

	public function test_accept_requires_enabled_import_export_and_keeps_invite_on_failure() :void {
		$this->enableSync();
		$this->requireController()->opts->optSet( 'importexport_enable', 'N' )->store();
		$invite = $this->seedPendingInvite( self::DISABLED_ACCEPT_MASTER_URL );

		$payload = ( new ActionProcessor() )->processAction( ImportExportNetworkInviteAccept::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'invite_id' => $invite[ 'id' ],
				'trust'     => 'Y',
				'confirm'   => 'Y',
			],
		] ) )->payload();

		$this->assertFalse( $payload[ 'success' ] );
		$this->assertArrayHasKey( $invite[ 'id' ], $this->requireController()->opts->optGet( NetworkInviteRepository::OPTION_KEY ) );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
		$this->assertSame( 'N', (string)$this->requireController()->opts->optGet( 'importexport_enable' ) );
	}

	public function test_accept_imports_from_master_sets_master_and_clears_invite() :void {
		$this->enableSync();
		$master = self::ACCEPT_MASTER_URL;
		$invite = ( new NetworkInviteRepository() )->receive( $master );

		$payload = ( new ActionProcessor() )->processAction( ImportExportNetworkInviteAccept::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'invite_id' => $invite[ 'id' ],
				'trust'     => 'Y',
				'confirm'   => 'Y',
			],
		] ) )->payload();

		$this->assertTrue( $payload[ 'success' ], (string)\wp_json_encode( $payload ) );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( $master, (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
		$this->assertTrue( ( new SetupGuideState() )->isDismissed() );
		$this->assertSame( 'Y', (string)$this->requireController()->opts->optGet( 'importexport_enable' ) );
	}

	public function test_accept_keeps_invite_and_hides_hostile_remote_rejection_message() :void {
		$this->enableSync();
		$repo = new NetworkInviteRepository();
		$invite = $repo->receive( self::HOSTILE_REJECTION_MASTER_URL );

		$payload = ( new ActionProcessor() )->processAction( ImportExportNetworkInviteAccept::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'invite_id' => $invite[ 'id' ],
				'trust'     => 'Y',
				'confirm'   => 'Y',
			],
		] ) )->payload();

		$this->assertFalse( $payload[ 'success' ] );
		$this->assertNotSame( '', $payload[ 'message' ] );
		$this->assertNotSame( '<script>remote secret</script>', $payload[ 'message' ] );
		$this->assertFalse( ( new SetupGuideState() )->isDismissed() );
		$this->assertStringNotContainsString( 'remote secret', $payload[ 'message' ] );
		$observation = \get_option( $this->clientObservationOptionKey(), [] );
		$this->assertIsArray( $observation );
		$this->assertSame(
			( new ObservationPresenter() )->failureMessage( $observation, '' ),
			$payload[ 'message' ]
		);
		$this->assertSame(
			SyncObservation::RESULT_PARSED_REJECTION,
			$observation[ 'result' ] ?? null
		);
		$this->assertArrayNotHasKey( 'error_category', $observation );
		$this->assertNotNull( $repo->find( $invite[ 'id' ] ) );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_manual_import_action_uses_current_bounded_attempt_when_observation_persistence_fails() :void {
		$optionKey = $this->clientObservationOptionKey();
		$hostile = '<script>remote secret</script>';
		$stale = SyncObservation::create(
			Services::Request()->ts() - 100,
			SyncObservation::PHASE_CLIENT_IMPORT,
			SyncObservation::RESULT_EMPTY_RESPONSE,
			SyncObservation::VERIFICATION_NOT_APPLICABLE,
			[ 'target_fingerprint' => SyncObservation::targetFingerprint( 'https://stale-master.example.com' ) ]
		);
		\update_option( $optionKey, $stale, false );
		$updateAttempts = 0;
		$rejectUpdate = static function ( $value, $oldValue ) use ( &$updateAttempts ) {
			$updateAttempts++;
			return $oldValue;
		};
		\add_filter( 'pre_update_option_'.$optionKey, $rejectUpdate, 10, 2 );
		$this->applyCurrentRequestState( [], [], [
			'form_params' => [
				'trust'               => 'Y',
				'confirm'             => 'Y',
				'MasterSiteUrl'       => self::HOSTILE_REJECTION_MASTER_URL,
				'MasterSiteSecretKey' => '',
				'ShieldNetwork'       => 'N',
			],
		] );
		$action = new PluginImportFromSite( ExternalEntryGuard::ActionDataFromTransport( Services::Request()->post ) );
		$exec = new \ReflectionMethod( $action, 'exec' );
		$exec->setAccessible( true );

		try {
			$exec->invoke( $action );
		}
		finally {
			\remove_filter( 'pre_update_option_'.$optionKey, $rejectUpdate, 10 );
		}

		$payload = $action->response()->payload();
		$current = SyncObservation::create(
			Services::Request()->ts(),
			SyncObservation::PHASE_CLIENT_IMPORT,
			SyncObservation::RESULT_PARSED_REJECTION,
			SyncObservation::VERIFICATION_NOT_APPLICABLE
		);
		$this->assertFalse( $payload[ 'success' ] );
		$this->assertSame( 1, $updateAttempts );
		$this->assertSame( $stale, \get_option( $optionKey ) );
		$this->assertSame( ( new ObservationPresenter() )->failureMessage( $current, '' ), $payload[ 'message' ] );
		$this->assertStringNotContainsString( $hostile, $payload[ 'message' ] );
		$this->assertNotSame( ( new ObservationPresenter() )->failureMessage( $stale, '' ), $payload[ 'message' ] );
	}

	public function test_manual_import_action_bounds_unknown_remote_rejection_and_persists_uncategorized_result() :void {
		$hostile = '<script>remote secret</script>';
		$this->applyCurrentRequestState( [], [], [
			'form_params' => [
				'trust'               => 'Y',
				'confirm'             => 'Y',
				'MasterSiteUrl'       => self::HOSTILE_REJECTION_MASTER_URL,
				'MasterSiteSecretKey' => '',
				'ShieldNetwork'       => 'N',
			],
		] );
		$action = new PluginImportFromSite( ExternalEntryGuard::ActionDataFromTransport( Services::Request()->post ) );
		$exec = new \ReflectionMethod( $action, 'exec' );
		$exec->setAccessible( true );

		$exec->invoke( $action );

		$payload = $action->response()->payload();
		$observation = \get_option( $this->clientObservationOptionKey(), [] );
		$this->assertIsArray( $observation );
		$this->assertFalse( $payload[ 'success' ] );
		$this->assertSame( SyncObservation::RESULT_PARSED_REJECTION, $observation[ 'result' ] ?? null );
		$this->assertArrayNotHasKey( 'error_category', $observation );
		$this->assertSame( ( new ObservationPresenter() )->failureMessage( $observation, '' ), $payload[ 'message' ] );
		$this->assertStringNotContainsString( $hostile, $payload[ 'message' ] );
	}

	public function test_accept_keeps_delivered_invite_when_master_authorisation_is_revoked() :void {
		$this->enableSync();
		$repo = new NetworkInviteRepository();
		$invite = $repo->receive( self::REVOKED_ACCEPT_MASTER_URL );
		$this->assertIsArray( $invite );

		$payload = ( new ActionProcessor() )->processAction( ImportExportNetworkInviteAccept::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'invite_id' => $invite[ 'id' ],
				'trust'     => 'Y',
				'confirm'   => 'Y',
			],
		] ) )->payload();

		$this->assertFalse( $payload[ 'success' ] );
		$this->assertNotNull( $repo->find( $invite[ 'id' ] ) );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_accept_allows_same_host_sibling_master_for_subdirectory_home() :void {
		$this->enableSync();
		$homeFilter = static fn() :string => self::SAME_HOST_HOME;
		\add_filter( 'home_url', $homeFilter );

		try {
			$invite = ( new NetworkInviteRepository() )->receive( self::SAME_HOST_MASTER_URL );
			$payload = ( new ActionProcessor() )->processAction( ImportExportNetworkInviteAccept::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
				'form_params' => [
					'invite_id' => $invite[ 'id' ],
					'trust'     => 'Y',
					'confirm'   => 'Y',
				],
			] ) )->payload();
		}
		finally {
			\remove_filter( 'home_url', $homeFilter );
		}

		$this->assertTrue( $payload[ 'success' ], (string)\wp_json_encode( $payload ) );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( self::SAME_HOST_MASTER_URL, (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_accept_allows_same_host_child_master_for_root_home() :void {
		$this->enableSync();
		$homeFilter = static fn() :string => self::ROOT_SAME_HOST_HOME;
		\add_filter( 'home_url', $homeFilter );

		try {
			$repo = new NetworkInviteRepository();
			$invite = $repo->receive( self::ROOT_SAME_HOST_MASTER_URL );
			$pending = $repo->pending();

			$this->assertIsArray( $invite );
			$this->assertCount( 1, $pending );
			$this->assertSame( self::ROOT_SAME_HOST_MASTER_URL, $pending[ 0 ][ 'master_url' ] );
			$this->assertNotNull( $repo->find( $invite[ 'id' ] ) );

			$payload = ( new ActionProcessor() )->processAction( ImportExportNetworkInviteAccept::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
				'form_params' => [
					'invite_id' => $invite[ 'id' ],
					'trust'     => 'Y',
					'confirm'   => 'Y',
				],
			] ) )->payload();
		}
		finally {
			\remove_filter( 'home_url', $homeFilter );
		}

		$this->assertTrue( $payload[ 'success' ], (string)\wp_json_encode( $payload ) );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( self::ROOT_SAME_HOST_MASTER_URL, (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_accept_rejects_stale_invite_after_site_gets_master_url_without_import() :void {
		$this->enableSync();
		$invite = ( new NetworkInviteRepository() )->receive( self::STALE_MASTER_URL );
		$this->requireController()->opts->optSet( 'importexport_masterurl', 'https://existing-master.example.com' )->store();

		$payload = ( new ActionProcessor() )->processAction( ImportExportNetworkInviteAccept::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'invite_id' => $invite[ 'id' ],
				'trust'     => 'Y',
				'confirm'   => 'Y',
			],
		] ) )->payload();

		$this->assertFalse( $payload[ 'success' ] );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
		$this->assertSame( 0, (int)$this->requireController()->opts->optGet( 'importexport_handshake_expires_at' ) );
	}

	public function test_accept_rejects_stale_invite_after_site_gets_active_client_row_without_import_or_clear() :void {
		$this->enableSync();
		$invite = ( new NetworkInviteRepository() )->receive( self::STALE_MASTER_URL );
		( new SiteRepository() )->upsertActive( 'https://93.184.216.74/client-site', SitesDB::SOURCE_MANUAL, '', true );

		$payload = ( new ActionProcessor() )->processAction( ImportExportNetworkInviteAccept::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'invite_id' => $invite[ 'id' ],
				'trust'     => 'Y',
				'confirm'   => 'Y',
			],
		] ) )->payload();

		$this->assertFalse( $payload[ 'success' ] );
		$this->assertArrayHasKey( $invite[ 'id' ], $this->requireController()->opts->optGet( NetworkInviteRepository::OPTION_KEY ) );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
		$this->assertSame( 0, (int)$this->requireController()->opts->optGet( 'importexport_handshake_expires_at' ) );
	}

	public function test_accept_rejects_private_invite_without_import_or_clear() :void {
		$this->enableSync();
		$privateMaster = 'https://10.0.0.25/private-master';
		$id = \hash( 'sha256', $privateMaster );
		$this->requireController()->opts->optSet( NetworkInviteRepository::OPTION_KEY, [
			$id => [
				'id'         => $id,
				'master_url' => $privateMaster,
				'created_at' => 1712620800,
				'updated_at' => 1712620800,
			],
		] )->store();

		$payload = ( new ActionProcessor() )->processAction( ImportExportNetworkInviteAccept::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'invite_id' => $id,
				'trust'     => 'Y',
				'confirm'   => 'Y',
			],
		] ) )->payload();

		$this->assertFalse( $payload[ 'success' ] );
		$this->assertArrayHasKey( $id, $this->requireController()->opts->optGet( NetworkInviteRepository::OPTION_KEY ) );
		$this->assertSame( '', (string)$this->requireController()->opts->optGet( 'importexport_masterurl' ) );
		$this->assertSame( 0, (int)$this->requireController()->opts->optGet( 'importexport_handshake_expires_at' ) );
	}

	public function test_accept_requires_security_admin() :void {
		$this->enableSync();
		$invite = ( new NetworkInviteRepository() )->receive( self::SECADMIN_MASTER_URL );
		$this->setSecurityAdminContext( false );

		$this->expectException( SecurityAdminRequiredException::class );
		( new ActionProcessor() )->processAction( ImportExportNetworkInviteAccept::SLUG, ExternalEntryGuard::ActionDataFromTransport( [
			'form_params' => [
				'invite_id' => $invite[ 'id' ],
				'trust'     => 'Y',
				'confirm'   => 'Y',
			],
		] ) );
	}

	public function test_invite_request_is_denied_from_ajax_transport() :void {
		$this->enableSync();
		$actionData = ActionData::Build( PluginImportExport_NetworkInviteRequest::class );
		$this->applyCurrentShieldAjaxRequest( \array_merge( $actionData, [
			'master_url' => self::AJAX_MASTER_URL,
		] ), false );

		$subject = new ImportExportNetworkInviteCaptureAjaxActionTestDouble();

		$this->assertFalse( ( new \FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard() )->isAdmitted(
			PluginImportExport_NetworkInviteRequest::SLUG,
			\FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard::ENTRY_AJAX
		) );
		$this->assertFalse( $subject->canRunForTest() );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
	}

	public function test_direct_invite_request_transport_is_silent_for_stored_and_rejected_branches() :void {
		$this->enableSync();
		$storedOutput = $this->captureDirectInviteRequestOutput( self::DIRECT_MASTER_URL );

		$this->assertSame( '', $storedOutput );
		$this->assertCount( 1, ( new NetworkInviteRepository() )->pending() );

		$duplicateOutput = $this->captureDirectInviteRequestOutput( self::SECOND_MASTER_URL );
		$this->assertSame( '', $duplicateOutput );
		$this->assertCount( 1, ( new NetworkInviteRepository() )->pending() );

		$this->requireController()->opts->optSet( 'importexport_enable', 'N' )->store();
		$rejectedOutput = $this->captureDirectInviteRequestOutput( 'http://127.0.0.1' );

		$this->assertSame( '', $rejectedOutput );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );

		$this->enableSync();
		$this->requireController()->opts->optSet( NetworkInviteRepository::INVITE_BLOCK_UNTIL_OPTION_KEY, Services::Request()->ts() + \WEEK_IN_SECONDS )->store();
		$cooldownOutput = $this->captureDirectInviteRequestOutput( self::COOLDOWN_MASTER_URL );

		$this->assertSame( '', $cooldownOutput );
		$this->assertSame( [], ( new NetworkInviteRepository() )->pending() );
	}

	public function mockMasterExportResponse( $preempt, array $args, string $url ) {
		if ( !\str_contains( $url, 'importexport_export' ) ) {
			return $preempt;
		}

		$hostileRejection = \strpos( $url, self::HOSTILE_REJECTION_MASTER_URL ) === 0;
		return [
			'headers'  => [],
			'body'     => \strpos( $url, self::REVOKED_ACCEPT_MASTER_URL ) === 0
				? ''
				: \wp_json_encode( $hostileRejection ? [
					'success' => false,
					'code'    => 999,
					'message' => '<script>remote secret</script>',
					'data'    => [],
				] : [
					'success' => true,
					'data'    => [
						'options'  => [],
						'ip_rules' => [],
					],
				] ),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
		];
	}

	private function submitAnonymousInvite( string $masterUrl, string $method = 'POST' ) :array {
		$this->applyCurrentRequestState(
			[
				'REQUEST_METHOD' => $method,
			],
			[],
			[
				'master_url' => $masterUrl,
			]
		);

		$post = [
			'master_url' => $masterUrl,
		];
		return ( new ActionProcessor() )->processAction(
			PluginImportExport_NetworkInviteRequest::SLUG,
			ExternalEntryGuard::ActionDataFromTransport( $post, $post )
		)->payload();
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

	private function captureDirectInviteRequestOutput( string $masterUrl ) :string {
		$actionData = ActionData::Build( PluginImportExport_NetworkInviteRequest::class );
		$this->applyCurrentRequestState(
			[
				'REQUEST_METHOD' => 'POST',
				'REQUEST_URI'    => '/?'.\http_build_query( $actionData ),
			],
			$actionData,
			[
				'master_url' => $masterUrl,
			]
		);
		$this->requireController()->this_req->wp_is_ajax = false;

		$level = \ob_get_level();
		\ob_start();
		try {
			( new ImportExportNetworkInviteCapturePluginActionTestDouble() )->execute();
			return \trim( \ob_get_level() > $level ? (string)\ob_get_clean() : '' );
		}
		finally {
			while ( \ob_get_level() > $level ) {
				\ob_end_clean();
			}
		}
	}

	private function enableSync() :void {
		$this->requireController()->opts->optSet( 'importexport_enable', 'Y' )->store();
	}

	private function clientObservationOptionKey() :string {
		return $this->requireController()->prefix( 'importexport_client_observation', '_' );
	}
}

class ImportExportNetworkInviteCapturePluginActionTestDouble extends CapturePluginAction {
}

class ImportExportNetworkInviteCaptureAjaxActionTestDouble extends CaptureAjaxAction {

	public function canRunForTest() :bool {
		return $this->canRun();
	}
}
