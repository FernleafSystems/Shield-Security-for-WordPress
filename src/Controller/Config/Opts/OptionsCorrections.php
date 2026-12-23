<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\ProfileRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\OptsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Enum\EnumDashboardDisplay;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\SilentCaptchaComplexity;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Utility\FileLockKeyApplicability;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\SecurityAdmin\Lib\SecurityAdmin\VerifySecurityAdminList;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;
use FernleafSystems\Wordpress\Services\Services;

class OptionsCorrections {

	use PluginControllerConsumer;

	public function run() :void {
		$this->proOptionsNowFree();
		$this->requestLogging();
		$this->alerts();
		$this->comments();
		$this->firewall();
		$this->headers();
		$this->ips();
		$this->login();
		$this->plugin();
		$this->reporting();
		$this->scanners();
		$this->securityAdmin();
		$this->silentCaptcha();
		$this->user();
	}

	/**
	 * @param string $previousVersion the version upgraded from. An earlier version's HandleUpgrade, still running
	 *                                during an in-place upgrade, gives none, and then only version-gated steps are left out.
	 */
	public function runUpgradeMigrations( string $previousVersion = '' ) :void {
		$this->proOptionsNowFree();
		$this->requestLogging();
		$this->alerts();
		$this->actionsQueueKinds( $previousVersion );
		$this->removeIpReputationTimestamp();
		$this->dashboardDisplay();
		$this->pluginBadgeMode();
		$this->reporting();
		$this->silentCaptcha();
		$this->retireScanExclusions( $previousVersion );
	}

	/** From 23.0.0 these logs and cache files can be scanned for malware without unidentified-file alerts. */
	private function retireScanExclusions( string $previousVersion ) :void {
		if ( $previousVersion === '' || \version_compare( $previousVersion, '23.0.0', '>=' ) ) {
			return;
		}

		$con = self::con();
		$opts = $con->opts;
		$key = 'scan_path_exclusions';
		$paths = $opts->optGet( $key );
		$premium = $con->isPremiumActive();
		if ( !$premium ) {
			// optGet() resets the free copy to the new default. The saved Pro list is separate until reactivation.
			$all = $opts->mod_opts_all;
			$paths = $all[ 'values' ][ OptsHandler::TYPE_PRO ][ $key ] ?? [];
		}

		$keep = $this->migratedScanExclusions( $paths );
		if ( $keep !== null ) {
			if ( $premium ) {
				$opts->optSet( $key, $keep );
			}
			else {
				$all[ 'values' ][ OptsHandler::TYPE_PRO ][ $key ] = $keep;
				$opts->mod_opts_all = $all;
				$this->storeMigratedOptions( $all );
			}
		}

		// A saved profile can otherwise put the old exclusions back on every client at the next sync.
		try {
			$migrated = ( new ProfileRepository() )->migrateDefaultProfileOption( $key, $this->migratedScanExclusions(...) );
		}
		catch ( \Throwable $e ) {
			// A profile failure must not prevent the site's own settings from being saved.
			$migrated = false;
		}
		if ( !$migrated ) {
			ErrorLog::write( 'Shield upgrade could not update the scan exclusions in the default sync profile.' );
		}
	}

	/** Null leaves the saved value untouched. An empty list removes the last exclusion. */
	private function migratedScanExclusions( mixed $paths ) :?array {
		$paths = \is_array( $paths ) ? $paths : [];
		$retired = [ 'wp-content/cache/', 'wp-content/wflogs/', '*/sucuri-*.php', 'wp-content/uploads/sucuri/sucuri-*.php' ];
		$keep = \array_filter( $paths, static fn( $path ) :bool => !\in_array( $path, $retired, true ) );
		return $keep === $paths ? null : \array_values( $keep );
	}

	private function removeIpReputationTimestamp() :void {
		$con = self::con();
		$data = $con->opts->optGet( 'snapi_data' );
		if ( isset( $data[ 'last_send_iprep_at' ] ) ) {
			unset( $data[ 'last_send_iprep_at' ], $con->comps->shieldnet->vo );
			$con->opts->optSet( 'snapi_data', $data );
		}
	}

	/**
	 * Configuration issues joined the Actions Queue's to-dos after 22.4.3. A site with the setting saved from then
	 * has it listing the kinds there were, so the new kind is added once; a site can then leave it out as it likes.
	 */
	private function actionsQueueKinds( string $previousVersion ) :void {
		$opts = self::con()->opts;
		$kinds = $opts->optGet( 'maintenance_alert_items' );
		if ( $previousVersion !== '' && \version_compare( $previousVersion, '22.4.3', '<=' )
			 && !\in_array( 'configuration', $kinds, true ) ) {
			$opts->optSet( 'maintenance_alert_items', \array_merge( [ 'configuration' ], $kinds ) );
		}
	}

	/**
	 * @deprecated 21.3
	 */
	protected function removeDeprecated() {
	}

	/**
	 * @deprecated 21.3
	 */
	protected function removeModuleEnablers() {
	}

	private function requestLogging() :void {
		$opts = self::con()->opts;

		if ( !$opts->optIs( 'enable_logger', 'Y' ) ) {
			$opts->optSet( 'enable_logger', 'Y' );
		}
	}

	private function alerts() :void {
		$opts = self::con()->opts;

		if ( $this->hasLegacyAdminLoginNotificationEmail() ) {
			$opts->optSet( 'instant_alert_admin_login', 'email' )
				 ->optSet( 'enable_admin_login_email_notification', '' );
		}

		if ( $this->hasLegacyFirewallBlockEmailAlertEnabled() ) {
			$opts->optSet( 'instant_alert_firewall_block', 'email' )
				 ->optSet( 'block_send_email', 'N' );
		}
	}

	private function comments() :void {
		$opts = self::con()->opts;
		if ( $opts->optChanged( 'trusted_user_roles' ) ) {
			$opts->optSet( 'trusted_user_roles',
				\array_unique( \array_filter( \array_map(
					fn( $role ) => sanitize_key( \strtolower( $role ) ),
					$opts->optGet( 'trusted_user_roles' )
				) ) )
			);
		}
	}

	private function firewall() :void {
		$opts = self::con()->opts;

		$exclusions = $opts->optGet( 'api_namespace_exclusions' );
		if ( !\in_array( 'shield', $exclusions, true ) ) {
			$exclusions[] = 'shield';
			$opts->optSet( 'api_namespace_exclusions', $exclusions );
		}
	}

	private function headers() :void {
		$opts = self::con()->opts;

		if ( $opts->optChanged( 'xcsp_custom' ) ) {
			$opts->optSet( 'xcsp_custom', \array_unique( \array_filter( \array_map(
				function ( $rule ) {
					$rule = \trim( \preg_replace( '#;|\s{2,}#', '', \html_entity_decode( $rule, \ENT_QUOTES ) ) );
					if ( !empty( $rule ) ) {
						$rule .= ';';
					}
					return $rule;
				},
				$opts->optGet( 'xcsp_custom' )
			) ) ) );
		}

		if ( empty( $opts->optGet( 'xcsp_custom' ) ) ) {
			$opts->optSet( 'enable_x_content_security_policy', 'N' );
		}
	}

	private function ips() :void {
		$opts = self::con()->opts;

		if ( !\defined( \strtoupper( $opts->optGet( 'auto_expire' ).'_IN_SECONDS' ) ) ) {
			$opts->optReset( 'auto_expire' );
		}

		if ( $opts->optChanged( 'request_whitelist' ) ) {
			$WP = Services::WpGeneral();
			$opts->optSet( 'request_whitelist',
				( new WildCardOptions() )->clean(
					$opts->optGet( 'request_whitelist' ),
					\array_unique( \array_map(
						fn( $url ) => (string)wp_parse_url( $url, \PHP_URL_PATH ),
						[
							'/',
							$WP->getHomeUrl(),
							$WP->getWpUrl(),
							$WP->getAdminUrl( 'admin.php' ),
						]
					) ),
					WildCardOptions::URL_PATH
				)
			);
		}
	}

	private function login() :void {
		$opts = self::con()->opts;

		$opts->optSet( 'two_factor_auth_user_roles', self::con()->comps->opts_lookup->getLoginGuardEmailAuth2FaRoles() );

		$redirect = \preg_replace( '#[^\da-z_\-/.]#i', '', (string)$opts->optGet( 'rename_wplogin_redirect' ) );
		if ( !empty( $redirect ) ) {
			$redirect = \preg_replace( '#^http(s)?//.*/#iU', '', $redirect );
			if ( !empty( $redirect ) ) {
				$redirect = '/'.\ltrim( $redirect, '/' );
			}
		}
		$opts->optSet( 'rename_wplogin_redirect', $redirect );

		if ( empty( $opts->optGet( 'mfa_user_setup_pages' ) ) ) {
			$opts->optSet( 'mfa_user_setup_pages', [ 'profile' ] );
		}

		if ( $opts->optChanged( 'rename_wplogin_path' ) ) {
			$path = $opts->optGet( 'rename_wplogin_path' );
			if ( !empty( $path ) ) {
				$path = \preg_replace( '#[^\da-zA-Z-]#', '', \trim( $path, '/' ) );
				$opts->optSet( 'rename_wplogin_path', $path );
			}
		}
	}

	private function plugin() :void {
		$opts = self::con()->opts;

		$this->dashboardDisplay();
		$this->pluginBadgeMode();

		$url = Services::Data()->validateSimpleHttpUrl( $opts->optGet( 'importexport_masterurl' ) );
		$opts->optSet( 'importexport_masterurl', $url === false ? '' : $url );
	}

	private function scanners() :void {
		$opts = self::con()->opts;

		if ( $opts->optChanged( 'file_locker' ) ) {
			$lockFiles = $opts->optGet( 'file_locker' );
			if ( \is_array( $lockFiles ) && !empty( $lockFiles ) ) {
				$lockFiles = FileLockKeyApplicability::fromCurrentEnvironment()->removeServerUnsupportedKeys( $lockFiles );
			}
			$opts->optSet( 'file_locker', $lockFiles );
		}

		if ( $opts->optChanged( 'scan_path_exclusions' ) ) {
			$opts->optSet( 'scan_path_exclusions',
				( new WildCardOptions() )->clean(
					$opts->optGet( 'scan_path_exclusions' ),
					\array_map( 'trailingslashit', [
						ABSPATH,
						path_join( ABSPATH, 'wp-admin' ),
						path_join( ABSPATH, 'wp-includes' ),
						untrailingslashit( WP_CONTENT_DIR ),
						path_join( WP_CONTENT_DIR, 'plugins' ),
						path_join( WP_CONTENT_DIR, 'themes' ),
					] ),
					WildCardOptions::FILE_PATH_REL
				)
			);
		}
	}

	/**
	 * During an in-place update the outgoing release's ReportFrequency can still be loaded, without normaliseInfo().
	 * Longer info periods then wait for a request running this release.
	 */
	private function reporting() :void {
		$opts = self::con()->opts;
		// @phpstan-ignore function.alreadyNarrowedType
		$canNormaliseInfo = \method_exists( ReportFrequency::class, 'normaliseInfo' );
		foreach ( [ 'frequency_alert', 'frequency_info' ] as $key ) {
			$current = $opts->optGet( $key );
			$normalised = $key === 'frequency_info' && $canNormaliseInfo
				? ReportFrequency::normaliseInfo( $current )
				: ReportFrequency::normaliseLegacy( $current );
			if ( $normalised !== $current ) {
				$opts->optSet( $key, $normalised );
			}
		}
	}

	private function silentCaptcha() :void {
		$opts = self::con()->opts;
		$current = $opts->optGet( 'silentcaptcha_complexity' );
		$normalised = SilentCaptchaComplexity::normalise( $current );
		if ( $current !== $normalised ) {
			$opts->optSet( 'silentcaptcha_complexity', $normalised );
		}
	}

	private function securityAdmin() :void {
		$opts = self::con()->opts;

		$p = $opts->optGet( 'admin_access_restrict_plugins' );
		if ( $opts->optChanged( 'admin_access_restrict_plugins' ) && \in_array( 'activate_plugins', $p, true ) ) {
			$opts->optSet( 'admin_access_restrict_plugins',
				\array_unique( \array_merge( $p, [
					'install_plugins',
					'update_plugins',
					'delete_plugins'
				] ) )
			);
		}

		$t = $opts->optGet( 'admin_access_restrict_themes' );
		if ( $opts->optChanged( 'admin_access_restrict_themes' )
			 && \in_array( 'switch_themes', $t, true ) && \in_array( 'edit_theme_options', $t, true ) ) {
			$opts->optSet( 'admin_access_restrict_themes',
				\array_unique( \array_merge( $t, [
					'install_themes',
					'update_themes',
					'delete_themes'
				] ) )
			);
		}

		$posts = $opts->optGet( 'admin_access_restrict_posts' );
		if ( $opts->optChanged( 'admin_access_restrict_posts' ) && \in_array( 'edit', $posts, true ) ) {
			$opts->optSet( 'admin_access_restrict_posts',
				\array_unique( \array_merge( $posts, [ 'publish', 'delete' ] ) )
			);
		}

		if ( $opts->optChanged( 'sec_admin_users' ) ) {
			$opts->optSet( 'sec_admin_users',
				( new VerifySecurityAdminList() )->run( $opts->optGet( 'sec_admin_users' ) )
			);
		}
	}

	private function user() :void {
		$opts = self::con()->opts;
		$optsLookup = self::con()->comps->opts_lookup;

		if ( $optsLookup->getSessionIdleInterval() > $optsLookup->getSessionMax() ) {
			$opts->optSet( 'session_idle_timeout_interval', $opts->optGet( 'session_timeout_interval' )*24 );
		}

		if ( $opts->optChanged( 'auto_idle_roles' ) ) {
			$opts->optSet( 'auto_idle_roles',
				\array_unique( \array_filter( \array_map(
					function ( $role ) {
						return \preg_replace( '#[^\s\da-z_-]#i', '', \trim( \strtolower( $role ) ) );
					},
					$opts->optGet( 'auto_idle_roles' )
				) ) )
			);
		}

		if ( $opts->optChanged( 'email_checks' ) ) {
			$opts->optSet( 'email_checks', \array_unique( \array_merge( $opts->optGet( 'email_checks' ), [ 'syntax' ] ) ) );
		}
	}

	/**
	 * Legacy option allowed multiple emails. Migration only cares whether any valid email exists.
	 */
	private function hasLegacyAdminLoginNotificationEmail() :bool {
		return !empty( \array_filter(
			\array_map(
				static fn( string $email ) :string => \trim( \strtolower( $email ) ),
				\explode( ',', (string)self::con()->opts->optGet( 'enable_admin_login_email_notification' ) )
			),
			static fn( string $email ) :bool => Services::Data()->validEmail( $email )
		) );
	}

	private function hasLegacyFirewallBlockEmailAlertEnabled() :bool {
		return self::con()->opts->optIs( 'block_send_email', 'Y' );
	}

	/**
	 * A setting that was Pro-only keeps the value chosen on Pro in the Pro set, and the free set holds its default.
	 * Once everyone has the setting, that value moves to the free set: it applies whatever the license, and it can't
	 * come back over a value chosen later.
	 */
	private function proOptionsNowFree() :void {
		$opts = self::con()->opts;
		$all = $opts->mod_opts_all;
		$values = \is_array( $all[ 'values' ] ?? null ) ? $all[ 'values' ] : [];
		$free = \is_array( $values[ OptsHandler::TYPE_FREE ] ?? null ) ? $values[ OptsHandler::TYPE_FREE ] : [];
		$pro = \is_array( $values[ OptsHandler::TYPE_PRO ] ?? null ) ? $values[ OptsHandler::TYPE_PRO ] : [];

		$moved = \array_intersect_key( $pro, \array_flip( [
			'allow_backupcodes',
			'track_404',
			'track_fakewebcrawler',
			'track_invalidscript',
			'track_linkcheese',
			'track_logininvalid',
		] ) );
		if ( empty( $moved ) ) {
			return;
		}

		$all[ 'values' ][ OptsHandler::TYPE_FREE ] = \array_merge( $free, $moved );
		$all[ 'values' ][ OptsHandler::TYPE_PRO ] = \array_diff_key( $pro, $moved );
		$opts->mod_opts_all = $all;
		foreach ( $moved as $key => $value ) {
			$opts->optSet( $key, $value );
		}
		$this->storeMigratedOptions( $all );
	}

	private function storeMigratedOptions( array $all ) :void {
		$con = self::con();
		// Shield's own write, so Security Admin's options restriction must let it through.
		$hook = $con->prefix( 'bypass_is_plugin_admin' );
		add_filter( $hook, '__return_true' );
		try {
			Services::WpGeneral()->updateOption( $con->prefix( 'opts_all', '_' ), $all );
		}
		finally {
			remove_filter( $hook, '__return_true' );
		}
	}

	/**
	 * The legacy "In-Plugin Notices" switch only ever hid non-essential notices. Once carried over it's put back to its
	 * default so this never runs twice.
	 *
	 * During an in-place update the outgoing release's config can still be loaded, and it has no dashboard display
	 * option. The carry-over then waits for a request running this release.
	 */
	private function dashboardDisplay() :void {
		$opts = self::con()->opts;

		if ( $opts->optExists( 'dashboard_display' ) && $opts->optIs( 'enable_upgrade_admin_notice', 'N' ) ) {
			$opts->optSet( 'dashboard_display', \array_values( \array_diff( $opts->optGet( 'dashboard_display' ), [ EnumDashboardDisplay::NOTICES ] ) ) )
				 ->optSet( 'enable_upgrade_admin_notice', 'Y' );
		}
	}

	private function pluginBadgeMode() :void {
		$opts = self::con()->opts;
		$current = $opts->optGet( 'display_plugin_badge' );
		$normalised = PluginBadgeMode::normalise( $current );

		if ( $current !== $normalised ) {
			$opts->optSet( 'display_plugin_badge', $normalised );
		}
	}
}
