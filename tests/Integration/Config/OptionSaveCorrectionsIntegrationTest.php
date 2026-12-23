<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Config;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\OptsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\{
	OptionsCorrections,
	PluginBadgeMode,
	WildCardOptions
};
use FernleafSystems\Wordpress\Plugin\Shield\Enum\EnumDashboardDisplay;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Updates\HandleUpgrade;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\SecurityAdmin\Lib\SecurityAdmin\Restrictions\WpOptions;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\SilentCaptchaComplexity;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\RuntimeTestState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

class OptionSaveCorrectionsIntegrationTest extends ShieldIntegrationTestCase {

	private const PREMIUM_CAPABILITIES = [
		'scan_file_locker',
		'http_headers_csp',
		'user_suspension',
		'user_block_spam_registration',
		'traffic_live_log',
	];

	private const SNAPSHOT_KEYS = [
		'api_namespace_exclusions',
		'importexport_masterurl',
		'rename_wplogin_path',
		'rename_wplogin_redirect',
		'mfa_user_setup_pages',
		'sec_admin_users',
		'trusted_user_roles',
		'auto_idle_roles',
		'email_checks',
		'xcsp_custom',
		'enable_x_content_security_policy',
		'request_whitelist',
		'scan_path_exclusions',
		'file_locker',
		'snapi_data',
		'instant_alert_admin_login',
		'enable_admin_login_email_notification',
		'instant_alert_firewall_block',
		'block_send_email',
		'allow_backupcodes',
		'track_404',
		'display_plugin_badge',
		'dashboard_display',
		'enable_upgrade_admin_notice',
		'enable_logger',
		'enable_live_log',
		'live_log_started_at',
		'silentcaptcha_complexity',
		'frequency_alert',
		'frequency_info',
	];

	private array $originalOptions = [];

	public function set_up() {
		parent::set_up();
		$this->enablePremiumCapabilities( self::PREMIUM_CAPABILITIES );
		\delete_site_transient( 'update_plugins' );
		$this->originalOptions = $this->snapshotSelectedOptions( self::SNAPSHOT_KEYS );
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->originalOptions, false );
		$con = static::con();
		if ( $con !== null ) {
			unset( $con->comps->shieldnet->vo );
		}
		\delete_site_transient( 'update_plugins' );
		parent::tear_down();
	}

	public function test_save_applies_core_option_corrections() :void {
		$con = $this->requireController();

		$con->opts
			->optSet( 'api_namespace_exclusions', [ 'woocommerce' ] )
			->optSet( 'importexport_masterurl', 'not a valid url' )
			->optSet( 'rename_wplogin_path', '///My Login-Path!!!///' )
			->optSet( 'rename_wplogin_redirect', 'https://example.com/login/next-step?foo=1' )
			->optSet( 'mfa_user_setup_pages', [] )
			->store();

		$this->assertSame( [ 'woocommerce', 'shield' ], $con->opts->optGet( 'api_namespace_exclusions' ) );
		$this->assertSame( '', $con->opts->optGet( 'importexport_masterurl' ) );
		$this->assertSame( 'MyLogin-Path', $con->opts->optGet( 'rename_wplogin_path' ) );

		$redirect = (string)$con->opts->optGet( 'rename_wplogin_redirect' );
		$this->assertStringStartsWith( '/', $redirect );
		$this->assertStringNotContainsString( '://', $redirect );
		$this->assertSame( [ 'profile' ], $con->opts->optGet( 'mfa_user_setup_pages' ) );
	}

	public function test_request_logger_is_normalised_on_during_store() :void {
		$con = $this->requireController();
		$startedAt = \time() - 60;

		$this->replaceStoredOptionValues( [
			'enable_logger'       => 'N',
			'enable_live_log'     => 'Y',
			'live_log_started_at' => $startedAt,
		] );
		$con->opts->store();

		$this->assertSame( 'Y', $con->opts->optGet( 'enable_logger' ) );
		$this->assertSame( 'Y', $con->opts->optGet( 'enable_live_log' ) );
		$this->assertSame( $startedAt, $con->opts->optGet( 'live_log_started_at' ) );
	}

	public function test_hourly_report_frequencies_migrate_to_daily_during_store() :void {
		$con = $this->requireController();
		$this->replaceStoredOptionValues( [
			'frequency_alert' => 'hourly',
			'frequency_info'  => 'hourly',
		] );

		$con->opts->store();

		$this->assertSame( 'daily', $con->opts->optGet( 'frequency_alert' ) );
		$this->assertSame( 'daily', $con->opts->optGet( 'frequency_info' ) );
	}

	public function test_hourly_report_frequencies_normalise_before_scope_validation() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'frequency_alert', 'weekly' )
			->optSet( 'frequency_info', 'monthly' )
			->store();

		$con->opts
			->optSet( 'frequency_alert', 'hourly' )
			->optSet( 'frequency_info', 'hourly' );

		$this->assertSame( 'daily', $con->opts->optGet( 'frequency_alert' ) );
		$this->assertSame( 'daily', $con->opts->optGet( 'frequency_info' ) );
	}

	public function test_hourly_report_frequencies_migrate_to_daily_during_upgrade() :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;
		$this->replaceStoredOptionValues( [
			'frequency_alert' => 'hourly',
			'frequency_info'  => 'hourly',
		] );

		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '0.0.1' );

		$this->assertSame( 'daily', $con->opts->optGet( 'frequency_alert' ) );
		$this->assertSame( 'daily', $con->opts->optGet( 'frequency_info' ) );
		$con->cfg->previous_version = $previousVersion;
	}

	public function test_valid_report_frequencies_survive_corrections() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'frequency_alert', 'weekly' )
			->optSet( 'frequency_info', 'daily' )
			->store();

		$this->assertSame( 'weekly', $con->opts->optGet( 'frequency_alert' ) );
		$this->assertSame( 'daily', $con->opts->optGet( 'frequency_info' ) );
	}

	public function test_longer_info_report_frequencies_become_weekly() :void {
		$con = $this->requireController();
		foreach ( [ 'biweekly', 'monthly' ] as $legacy ) {
			$con->opts->optSet( 'frequency_info', $legacy )->store();
			$this->assertSame( 'weekly', $con->opts->optGet( 'frequency_info' ), $legacy );
		}
	}

	public function test_request_logger_cannot_be_set_off_directly() :void {
		$con = $this->requireController();

		$con->opts->optSet( 'enable_logger', 'N' );

		$this->assertSame( 'Y', $con->opts->optGet( 'enable_logger' ) );
	}

	public function test_request_logger_is_normalised_on_during_upgrade_hook() :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;
		$startedAt = \time() - 60;

		$this->replaceStoredOptionValues( [
			'enable_logger'       => 'N',
			'enable_live_log'     => 'Y',
			'live_log_started_at' => $startedAt,
		] );

		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '0.0.1' );

		$this->assertSame( 'Y', $con->opts->optGet( 'enable_logger' ) );
		$this->assertSame( 'Y', $con->opts->optGet( 'enable_live_log' ) );
		$this->assertSame( $startedAt, $con->opts->optGet( 'live_log_started_at' ) );

		$con->cfg->previous_version = $previousVersion;
	}

	public function test_security_and_content_corrections_are_applied_during_store() :void {
		$con = $this->requireController();
		$userId = $this->createAdministratorUser( [
			'user_login' => 'secadmin_target',
			'user_email' => 'secadmin-target@example.com',
		] );
		$user = get_user_by( 'id', $userId );

		$con->opts
			->optSet( 'sec_admin_users', [ 'not-an-admin', (string)$user->user_email, '999999' ] )
			->optSet( 'trusted_user_roles', [ 'Administrator', 'editor ', '<script>' ] )
			->optSet( 'auto_idle_roles', [ ' Administrator ', 'bad<>role', 'editor' ] )
			->optSet( 'email_checks', [ 'domain_registered', 'domain_registered' ] )
			->optSet( 'xcsp_custom', [ 'default-src self;', '  img-src https://example.com  ', '' ] )
			->store();

		$this->assertSame( [ 'secadmin_target' ], $con->opts->optGet( 'sec_admin_users' ) );
		$this->assertSame( [ 'administrator', 'editor', 'script' ], $con->opts->optGet( 'trusted_user_roles' ) );
		$this->assertSame( [ 'administrator', 'badrole', 'editor' ], $con->opts->optGet( 'auto_idle_roles' ) );
		$this->assertSame( [ 'domain_registered', 'syntax' ], \array_values( $con->opts->optGet( 'email_checks' ) ) );
		$this->assertSame( [ 'default-src self;', 'img-src https://example.com;' ], $con->opts->optGet( 'xcsp_custom' ) );
	}

	public function test_list_corrections_and_empty_csp_rules_are_applied_during_store() :void {
		$con = $this->requireController();
		RuntimeTestState::primeShieldNetHandshake();

		$con->opts
			->optSet( 'enable_x_content_security_policy', 'Y' )
			->optSet( 'xcsp_custom', [ '', '   ' ] )
			->optSet( 'request_whitelist', [ '/', '/custom-path', home_url( '/' ) ] )
			->optSet( 'file_locker', [ 'wpconfig', 'root_webconfig' ] )
			->store();

		$this->assertSame( 'N', $con->opts->optGet( 'enable_x_content_security_policy' ) );
		$this->assertSame( [], $con->opts->optGet( 'xcsp_custom' ) );

		$requestWhitelist = $con->opts->optGet( 'request_whitelist' );
		$this->assertContains( '/custom-path', $requestWhitelist );
		$this->assertNotContains( '/', $requestWhitelist );

		$fileLocker = $con->opts->optGet( 'file_locker' );
		$this->assertContains( 'wpconfig', $fileLocker );
		if ( !Services::Data()->isWindows() ) {
			$this->assertNotContains( 'root_webconfig', $fileLocker );
		}
	}

	#[\PHPUnit\Framework\Attributes\TestWith( [ true ] )]
	#[\PHPUnit\Framework\Attributes\TestWith( [ false ] )]
	public function test_upgrade_removes_only_retired_scan_exclusions( bool $premium ) :void {
		$con = $this->requireController();
		if ( !$premium ) {
			$this->disablePremiumCapabilities();
		}
		$key = 'scan_path_exclusions';
		$defaults = $con->opts->optDefault( $key );
		$this->replaceStoredOptionBuckets(
			[ $key => \array_merge( $defaults, [ 'wp-content/cache/', 'wp-content/wflogs/', '*/sucuri-*.php' ] ) ],
			[ $key => [
				'wp-content/cache/',
				'wp-content/cache/custom/',
				'wp-content/wflogs/',
				'wp-content/wflogs/custom.php',
				'*/sucuri-*.php',
				'wp-content/uploads/sucuri/sucuri-*.php',
				'wp-content/uploads/sucuri/sucuri-custom.php',
				'custom/*.php',
			] ]
		);

		$this->assertSame( $premium, $con->isPremiumActive() );
		$previous = $con->cfg->previous_version;
		try {
			$con->cfg->previous_version = '22.7.0';
			( new HandleUpgrade() )->execute();
			do_action( $con->prefix( 'plugin-upgrade' ), '22.7.0' );
		}
		finally {
			$con->cfg->previous_version = $previous;
		}
		$this->assertSame( $defaults, $this->storedOptionsAll()[ 'values' ][ OptsHandler::TYPE_FREE ][ $key ] );
		if ( !$premium ) {
			$this->enablePremiumCapabilities( self::PREMIUM_CAPABILITIES );
		}
		$con->opts = new OptsHandler();
		$this->assertSame( [
			'wp-content/cache/custom/',
			'wp-content/wflogs/custom.php',
			'wp-content/uploads/sucuri/sucuri-custom.php',
			'custom/*.php',
		], $con->opts->optGet( $key ) );
	}

	public function test_upgrade_migrates_the_old_default_and_allows_exclusions_to_be_added_back() :void {
		$con = $this->requireController();
		$key = 'scan_path_exclusions';
		$defaults = $con->opts->optDefault( $key );
		$old = \array_merge( $defaults, [ 'wp-content/cache/', 'wp-content/wflogs/', '*/sucuri-*.php' ] );
		$this->forgetStoredOptionValue( $key );
		$this->replaceStoredOptionBuckets( [ $key => $old ], [] );

		$corrections = new OptionsCorrections();
		$corrections->runUpgradeMigrations( '22.6.0' );
		$this->assertTrue( $con->opts->optChanged( $key ) );
		$con->opts->store();
		$con->opts = new OptsHandler();
		$this->assertSame( $defaults, $con->opts->optGet( $key ) );

		$con->opts->optSet( $key, [ 'wp-content/cache/', 'wp-content/wflogs/', '*/sucuri-*.php' ] )->store();
		$con->opts = new OptsHandler();
		$corrections->runUpgradeMigrations( '22.7.0' );
		$con->opts->store();
		$con->opts = new OptsHandler();
		$this->assertSame( [], $con->opts->optGet( $key ) );

		$con->opts->optSet( $key, $old )->store();
		$con->opts = new OptsHandler();
		$corrections->runUpgradeMigrations();
		$corrections->runUpgradeMigrations( '23.0.0' );
		$this->assertFalse( $con->opts->optChanged( $key ) );
		$this->assertSame( $old, $con->opts->optGet( $key ) );
	}

	public function test_scan_path_exclusions_discard_malformed_members_at_option_correction() :void {
		$con = $this->requireController();

		$con->opts
			->optSet( 'scan_path_exclusions', [
				'  WP-CONTENT/CACHE/*  ',
				'wp-content/custom[dir]/*.php',
				12,
				false,
				null,
				[],
				'',
			] )
			->store();

		$this->assertSame( [
			'wp-content/cache/*',
			'wp-content/custom[dir]/*.php',
		], $con->opts->optGet( 'scan_path_exclusions' ) );

		$wildcards = new WildCardOptions();
		$literalWildcard = $wildcards->buildFullRegexValue(
			'wp-content/custom[dir]/*.php',
			WildCardOptions::FILE_PATH_REL
		);
		$this->assertSame( 1, \preg_match(
			$literalWildcard,
			\wp_normalize_path( \path_join( ABSPATH, 'wp-content/custom[dir]/example.php' ) )
		) );
		$this->assertSame( 0, \preg_match(
			$literalWildcard,
			\wp_normalize_path( \path_join( ABSPATH, 'wp-content/customXdir/example.php' ) )
		) );

		$subtreeWildcard = $wildcards->buildFullRegexValue(
			'wp-content/cache/*',
			WildCardOptions::FILE_PATH_REL
		);
		$this->assertSame( 1, \preg_match(
			$subtreeWildcard,
			\wp_normalize_path( \path_join( ABSPATH, 'wp-content/cache/nested/item.dat' ) )
		) );
		$this->assertSame( 0, \preg_match(
			$subtreeWildcard,
			\wp_normalize_path( \path_join( ABSPATH, 'wp-content/cache-copy/item.dat' ) )
		) );
	}

	public function test_malformed_multiple_select_save_is_rejected_as_a_whole() :void {
		$con = $this->requireController();
		$this->replaceStoredOptionValues( [
			'file_locker' => [ 'wpconfig', 'root_index' ],
		] );

		$con->opts->optSet( 'file_locker', [ 'theme_functions', [ 'root_index' ] ] )->store();

		$this->assertSame( [ 'wpconfig', 'root_index' ], $con->opts->optGet( 'file_locker' ) );
	}

	public function test_valid_master_url_survives_store() :void {
		$con = $this->requireController();
		$url = 'https://master.example.com';

		$con->opts->optSet( 'importexport_masterurl', $url )->store();

		$this->assertSame( $url, $con->opts->optGet( 'importexport_masterurl' ) );
	}

	public function test_legacy_admin_login_notification_migrates_during_store() :void {
		$con = $this->requireController();

		$con->opts
			->optSet( 'instant_alert_admin_login', 'disabled' )
			->optSet( 'enable_admin_login_email_notification', 'Admin-Notify@example.com, invalid-value' )
			->store();

		$this->assertSame( 'email', $con->opts->optGet( 'instant_alert_admin_login' ) );
		$this->assertSame( '', $con->opts->optGet( 'enable_admin_login_email_notification' ) );
	}

	public function test_legacy_admin_login_notification_without_valid_email_does_not_migrate_during_store() :void {
		$con = $this->requireController();

		$con->opts
			->optSet( 'instant_alert_admin_login', 'disabled' )
			->optSet( 'enable_admin_login_email_notification', 'invalid-value, another-invalid-value' )
			->store();

		$this->assertSame( 'disabled', $con->opts->optGet( 'instant_alert_admin_login' ) );
		$this->assertSame(
			'invalid-value, another-invalid-value',
			$con->opts->optGet( 'enable_admin_login_email_notification' )
		);
	}

	public function test_legacy_admin_login_notification_migrates_during_upgrade_hook() :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;

		$this->replaceStoredOptionValues( [
			'instant_alert_admin_login'             => 'disabled',
			'enable_admin_login_email_notification' => 'legacy-admin@example.com',
		] );

		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '0.0.1' );

		$this->assertSame( 'email', $con->opts->optGet( 'instant_alert_admin_login' ) );
		$this->assertSame( '', $con->opts->optGet( 'enable_admin_login_email_notification' ) );

		$con->cfg->previous_version = $previousVersion;
	}

	public function test_legacy_admin_login_notification_without_valid_email_does_not_migrate_during_upgrade_hook() :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;

		$this->replaceStoredOptionValues( [
			'instant_alert_admin_login'             => 'disabled',
			'enable_admin_login_email_notification' => 'invalid-value',
		] );

		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '0.0.1' );

		$this->assertSame( 'disabled', $con->opts->optGet( 'instant_alert_admin_login' ) );
		$this->assertSame( 'invalid-value', $con->opts->optGet( 'enable_admin_login_email_notification' ) );

		$con->cfg->previous_version = $previousVersion;
	}

	public function test_legacy_firewall_block_email_migrates_during_store() :void {
		$con = $this->requireController();

		$con->opts
			->optSet( 'instant_alert_firewall_block', 'disabled' )
			->optSet( 'block_send_email', 'Y' )
			->store();

		$this->assertSame( 'email', $con->opts->optGet( 'instant_alert_firewall_block' ) );
		$this->assertSame( 'N', $con->opts->optGet( 'block_send_email' ) );
	}

	public function test_legacy_firewall_block_email_disabled_state_does_not_migrate_during_store() :void {
		$con = $this->requireController();

		$con->opts
			->optSet( 'instant_alert_firewall_block', 'disabled' )
			->optSet( 'block_send_email', 'N' )
			->store();

		$this->assertSame( 'disabled', $con->opts->optGet( 'instant_alert_firewall_block' ) );
		$this->assertSame( 'N', $con->opts->optGet( 'block_send_email' ) );
	}

	public function test_legacy_firewall_block_email_migrates_during_upgrade_hook() :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;

		$this->replaceStoredOptionValues( [
			'instant_alert_firewall_block' => 'disabled',
			'block_send_email'             => 'Y',
		] );

		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '0.0.1' );

		$this->assertSame( 'email', $con->opts->optGet( 'instant_alert_firewall_block' ) );
		$this->assertSame( 'N', $con->opts->optGet( 'block_send_email' ) );

		$con->cfg->previous_version = $previousVersion;
	}

	public function test_legacy_firewall_block_email_disabled_state_does_not_migrate_during_upgrade_hook() :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;

		$this->replaceStoredOptionValues( [
			'instant_alert_firewall_block' => 'disabled',
			'block_send_email'             => 'N',
		] );

		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '0.0.1' );

		$this->assertSame( 'disabled', $con->opts->optGet( 'instant_alert_firewall_block' ) );
		$this->assertSame( 'N', $con->opts->optGet( 'block_send_email' ) );

		$con->cfg->previous_version = $previousVersion;
	}

	public function test_legacy_hidden_plugin_notices_migrate_to_dashboard_display_during_store() :void {
		$con = $this->requireController();
		$this->replaceStoredOptionValues( [
			'dashboard_display'           => [ EnumDashboardDisplay::NOTICES, EnumDashboardDisplay::ADMIN_BAR, EnumDashboardDisplay::DASHBOARD_WIDGET ],
			'enable_upgrade_admin_notice' => 'N',
		] );

		$con->opts->store();

		$this->assertSame( [ EnumDashboardDisplay::ADMIN_BAR, EnumDashboardDisplay::DASHBOARD_WIDGET ], $con->opts->optGet( 'dashboard_display' ) );
		$this->assertSame( 'Y', $con->opts->optGet( 'enable_upgrade_admin_notice' ) );
		$this->assertFalse( $con->comps->opts_lookup->showsInDashboard( EnumDashboardDisplay::NOTICES ) );
		$this->assertTrue( $con->comps->opts_lookup->showsInDashboard( EnumDashboardDisplay::ADMIN_BAR ) );
		$this->assertTrue( $con->comps->opts_lookup->showsInDashboard( EnumDashboardDisplay::DASHBOARD_WIDGET ) );
	}

	public function test_legacy_hidden_plugin_notices_migrate_to_dashboard_display_during_upgrade_hook() :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;

		$this->replaceStoredOptionValues( [
			'dashboard_display'           => [ EnumDashboardDisplay::NOTICES, EnumDashboardDisplay::ADMIN_BAR, EnumDashboardDisplay::DASHBOARD_WIDGET ],
			'enable_upgrade_admin_notice' => 'N',
		] );

		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '0.0.1' );

		$this->assertSame( [ EnumDashboardDisplay::ADMIN_BAR, EnumDashboardDisplay::DASHBOARD_WIDGET ], $con->opts->optGet( 'dashboard_display' ) );
		$this->assertSame( 'Y', $con->opts->optGet( 'enable_upgrade_admin_notice' ) );

		$con->cfg->previous_version = $previousVersion;
	}

	public static function providerLegacyPluginNotices() :array {
		return [
			'notices shown'  => [ 'Y' ],
			'notices hidden' => [ 'N' ],
		];
	}

	/**
	 * Releases before 22.4 never stored a dashboard display choice.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'providerLegacyPluginNotices' )]
	public function test_upgrade_from_a_site_without_a_dashboard_display_choice_keeps_the_top_level_menu( string $legacyNotices ) :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;

		$this->replaceStoredOptionValues( [ 'enable_upgrade_admin_notice' => $legacyNotices ] );
		$this->forgetStoredOptionValue( 'dashboard_display' );

		$con->cfg->previous_version = '22.3.4';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '22.3.4' );

		$lookup = $con->comps->opts_lookup;
		$this->assertTrue( $lookup->showsInDashboard( EnumDashboardDisplay::ADMIN_MENU ) );
		$this->assertTrue( $lookup->showsInDashboard( EnumDashboardDisplay::ADMIN_BAR ) );
		$this->assertTrue( $lookup->showsInDashboard( EnumDashboardDisplay::DASHBOARD_WIDGET ) );
		$this->assertSame( $legacyNotices === 'Y', $lookup->showsInDashboard( EnumDashboardDisplay::NOTICES ) );

		$con->cfg->previous_version = $previousVersion;
	}

	public function test_dashboard_display_choice_is_untouched_when_legacy_plugin_notices_were_shown() :void {
		$con = $this->requireController();
		$this->replaceStoredOptionValues( [
			'dashboard_display'           => [ EnumDashboardDisplay::NOTICES, EnumDashboardDisplay::DASHBOARD_WIDGET ],
			'enable_upgrade_admin_notice' => 'Y',
		] );

		$con->opts->store();

		$this->assertSame( [ EnumDashboardDisplay::NOTICES, EnumDashboardDisplay::DASHBOARD_WIDGET ], $con->opts->optGet( 'dashboard_display' ) );
		$this->assertSame( 'Y', $con->opts->optGet( 'enable_upgrade_admin_notice' ) );
	}

	/**
	 * Mid-update, the outgoing release's config is still loaded and has no dashboard display option.
	 */
	public function test_legacy_plugin_notices_wait_for_a_config_with_dashboard_display() :void {
		$con = $this->requireController();
		$current = $con->cfg->configuration;
		$this->replaceStoredOptionValues( [ 'enable_upgrade_admin_notice' => 'N' ] );

		$outgoing = $con->cfg->configuration;
		$options = $outgoing->options;
		unset( $options[ 'dashboard_display' ] );
		$outgoing->options = $options;
		$con->cfg->configuration = $outgoing;
		try {
			$con->opts = new OptsHandler();
			$con->opts->store();
		}
		finally {
			$con->cfg->configuration = $current;
		}

		$con->opts = new OptsHandler();
		$this->assertSame( 'N', $con->opts->optGet( 'enable_upgrade_admin_notice' ) );
	}

	public function test_legacy_backup_codes_pro_option_migrates_to_free_during_store() :void {
		$con = $this->requireController();

		$this->replaceStoredOptionBuckets(
			[ 'allow_backupcodes' => 'N' ],
			[ 'allow_backupcodes' => 'Y' ]
		);

		$con->opts->store();
		$stored = $this->storedOptionsAll();

		$this->assertSame( 'Y', $con->opts->optGet( 'allow_backupcodes' ) );
		$this->assertSame( 'Y', $stored[ 'values' ][ OptsHandler::TYPE_FREE ][ 'allow_backupcodes' ] ?? null );
		$this->assertArrayNotHasKey(
			'allow_backupcodes',
			$stored[ 'values' ][ OptsHandler::TYPE_PRO ] ?? []
		);
	}

	public function test_legacy_bot_signal_pro_option_migrates_to_free_during_store_without_pro() :void {
		$con = $this->requireController();
		$this->disablePremiumCapabilities();

		$this->replaceStoredOptionBuckets(
			[ 'track_404' => 'log' ],
			[ 'track_404' => 'block' ]
		);

		$con->opts->store();
		$stored = $this->storedOptionsAll();

		$this->assertSame( 'block', $con->opts->optGet( 'track_404' ) );
		$this->assertSame( 'block', $stored[ 'values' ][ OptsHandler::TYPE_FREE ][ 'track_404' ] ?? null );
		$this->assertArrayNotHasKey(
			'track_404',
			$stored[ 'values' ][ OptsHandler::TYPE_PRO ] ?? []
		);
	}

	public function test_legacy_backup_codes_pro_option_migrates_to_free_during_upgrade_hook() :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;

		$this->replaceStoredOptionBuckets(
			[ 'allow_backupcodes' => 'N' ],
			[ 'allow_backupcodes' => 'Y' ]
		);

		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '0.0.1' );
		$stored = $this->storedOptionsAll();

		$this->assertSame( 'Y', $con->opts->optGet( 'allow_backupcodes' ) );
		$this->assertSame( 'Y', $stored[ 'values' ][ OptsHandler::TYPE_FREE ][ 'allow_backupcodes' ] ?? null );
		$this->assertArrayNotHasKey(
			'allow_backupcodes',
			$stored[ 'values' ][ OptsHandler::TYPE_PRO ] ?? []
		);

		$con->cfg->previous_version = $previousVersion;
	}

	public function test_legacy_pro_option_migration_is_stored_when_options_are_restricted() :void {
		$con = $this->requireController();
		$restriction = [ new WpOptions(), 'blockOptionsSaves' ];
		$denyPluginAdmin = static fn() :bool => false;

		$this->replaceStoredOptionBuckets(
			[ 'allow_backupcodes' => 'N' ],
			[ 'allow_backupcodes' => 'N' ]
		);

		try {
			// The scheduled upgrade runs these in cron, where no one is a plugin admin.
			\add_filter( $con->prefix( 'is_plugin_admin' ), $denyPluginAdmin, 1000 );
			\add_filter( 'pre_update_option', $restriction, 1, 3 );

			( new OptionsCorrections() )->runUpgradeMigrations( '0.0.1' );
			$stored = $this->storedOptionsAll();

			$this->assertSame( 'N', $stored[ 'values' ][ OptsHandler::TYPE_FREE ][ 'allow_backupcodes' ] ?? null );
			$this->assertArrayNotHasKey(
				'allow_backupcodes',
				$stored[ 'values' ][ OptsHandler::TYPE_PRO ] ?? []
			);
		}
		finally {
			\remove_filter( 'pre_update_option', $restriction, 1 );
			\remove_filter( $con->prefix( 'is_plugin_admin' ), $denyPluginAdmin, 1000 );
		}
	}

	public function test_legacy_plugin_badge_enabled_migrates_to_light_during_store() :void {
		$con = $this->requireController();
		$this->replaceStoredOptionValues( [
			'display_plugin_badge' => 'Y',
		] );

		$con->opts->store();

		$this->assertSame( PluginBadgeMode::LIGHT, $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertTrue( $con->comps->opts_lookup->enabledPluginBadge() );
	}

	public function test_legacy_plugin_badge_disabled_migrates_to_disabled_during_store() :void {
		$con = $this->requireController();
		$this->replaceStoredOptionValues( [
			'display_plugin_badge' => 'N',
		] );

		$con->opts->store();

		$this->assertSame( PluginBadgeMode::DISABLED, $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertFalse( $con->comps->opts_lookup->enabledPluginBadge() );
	}

	public function test_plugin_badge_dark_mode_survives_store_corrections() :void {
		$con = $this->requireController();
		$this->replaceStoredOptionValues( [
			'display_plugin_badge' => PluginBadgeMode::DARK,
		] );

		$con->opts->store();

		$this->assertSame( PluginBadgeMode::DARK, $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertTrue( $con->comps->opts_lookup->enabledPluginBadge() );
	}

	public function test_plugin_badge_unknown_values_normalise_to_disabled() :void {
		$con = $this->requireController();
		$this->replaceStoredOptionValues( [
			'display_plugin_badge' => 'unknown-mode',
		] );

		$con->opts->store();

		$this->assertSame( PluginBadgeMode::DISABLED, $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertFalse( $con->comps->opts_lookup->enabledPluginBadge() );

		$con->opts->optSet( 'display_plugin_badge', PluginBadgeMode::LIGHT )->store();
		$con->opts->optSet( 'display_plugin_badge', 'not-a-mode' )->store();

		$this->assertSame( PluginBadgeMode::DISABLED, $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertFalse( $con->comps->opts_lookup->enabledPluginBadge() );
	}

	public function test_plugin_badge_legacy_values_normalise_on_direct_option_set() :void {
		$con = $this->requireController();

		$con->opts->optSet( 'display_plugin_badge', 'Y' )->store();
		$this->assertSame( PluginBadgeMode::LIGHT, $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertTrue( $con->comps->opts_lookup->enabledPluginBadge() );

		$con->opts->optSet( 'display_plugin_badge', 'n' )->store();
		$this->assertSame( PluginBadgeMode::DISABLED, $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertFalse( $con->comps->opts_lookup->enabledPluginBadge() );
	}

	public function test_silentcaptcha_legacy_complexity_migrates_to_low_during_store() :void {
		$con = $this->requireController();
		$this->replaceStoredOptionValues( [
			'silentcaptcha_complexity' => 'legacy',
		] );

		$con->opts->store();

		$this->assertSame( SilentCaptchaComplexity::LOW, $con->opts->optGet( 'silentcaptcha_complexity' ) );
	}

	public function test_silentcaptcha_legacy_complexity_migrates_to_low_during_upgrade_hook() :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;
		$this->replaceStoredOptionValues( [
			'silentcaptcha_complexity' => 'legacy',
		] );

		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '0.0.1' );

		$this->assertSame( SilentCaptchaComplexity::LOW, $con->opts->optGet( 'silentcaptcha_complexity' ) );

		$con->cfg->previous_version = $previousVersion;
	}

	public function test_legacy_plugin_badge_enabled_migrates_to_light_during_upgrade_hook() :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;

		$this->replaceStoredOptionValues( [
			'display_plugin_badge' => 'Y',
		] );

		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '0.0.1' );

		$this->assertSame( PluginBadgeMode::LIGHT, $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertTrue( $con->comps->opts_lookup->enabledPluginBadge() );

		$con->cfg->previous_version = $previousVersion;
	}

	public function test_legacy_plugin_badge_disabled_migrates_to_disabled_during_upgrade_hook() :void {
		$con = $this->requireController();
		$previousVersion = $con->cfg->previous_version;

		$this->replaceStoredOptionValues( [
			'display_plugin_badge' => 'N',
		] );

		$con->cfg->previous_version = '0.0.1';
		( new HandleUpgrade() )->execute();
		do_action( $con->prefix( 'plugin-upgrade' ), '0.0.1' );

		$this->assertSame( PluginBadgeMode::DISABLED, $con->opts->optGet( 'display_plugin_badge' ) );
		$this->assertFalse( $con->comps->opts_lookup->enabledPluginBadge() );

		$con->cfg->previous_version = $previousVersion;
	}

	/**
	 * @param array<string,mixed> $values
	 */
	private function replaceStoredOptionValues( array $values ) :void {
		$this->replaceStoredOptionBuckets( $values, $values );
	}

	/**
	 * @param array<string,mixed> $freeValues
	 * @param array<string,mixed> $proValues
	 */
	private function replaceStoredOptionBuckets( array $freeValues, array $proValues ) :void {
		$con = $this->requireController();
		$all = Services::WpGeneral()->getOption( $this->optsAllOptionName() );
		if ( !\is_array( $all ) ) {
			$all = [
				'version'       => $con->cfg->version(),
				'values'        => [
					OptsHandler::TYPE_FREE => [],
					OptsHandler::TYPE_PRO  => [],
				],
				'xfer_excluded' => [],
			];
		}
		$all[ 'values' ][ OptsHandler::TYPE_FREE ] = \is_array( $all[ 'values' ][ OptsHandler::TYPE_FREE ] ?? null )
			? $all[ 'values' ][ OptsHandler::TYPE_FREE ]
			: [];
		$all[ 'values' ][ OptsHandler::TYPE_PRO ] = \is_array( $all[ 'values' ][ OptsHandler::TYPE_PRO ] ?? null )
			? $all[ 'values' ][ OptsHandler::TYPE_PRO ]
			: [];

		foreach ( $freeValues as $key => $value ) {
			$all[ 'values' ][ OptsHandler::TYPE_FREE ][ $key ] = $value;
		}
		foreach ( $proValues as $key => $value ) {
			$all[ 'values' ][ OptsHandler::TYPE_PRO ][ $key ] = $value;
		}

		Services::WpGeneral()->updateOption( $this->optsAllOptionName(), $all );
		$con->opts = new OptsHandler();
	}

	private function forgetStoredOptionValue( string $key ) :void {
		$all = $this->storedOptionsAll();
		unset( $all[ 'values' ][ OptsHandler::TYPE_FREE ][ $key ], $all[ 'values' ][ OptsHandler::TYPE_PRO ][ $key ] );
		Services::WpGeneral()->updateOption( $this->optsAllOptionName(), $all );
		$this->requireController()->opts = new OptsHandler();
	}

	private function storedOptionsAll() :array {
		$stored = Services::WpGeneral()->getOption( $this->optsAllOptionName() );
		return \is_array( $stored ) ? $stored : [];
	}

	private function optsAllOptionName() :string {
		return $this->requireController()->prefix( 'opts_all', '_' );
	}

}
