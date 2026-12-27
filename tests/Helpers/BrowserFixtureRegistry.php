<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Scans\ScansProgress;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\ActionsQueueFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\CentralFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\DashboardDefaultsFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\DashboardActivityFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\FirewallRulesFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\ImportExportFileFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\ImportExportNetworkFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\IpAnalysisActivityMetaFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\IpDetectBackgroundFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\IpRulesTableFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\LicenseClearFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\LiveTrafficToggleFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\LoginGuardCoreFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\MainwpSitesFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\UnlicensedFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\MfaProfileFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\NotBotAltchaFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\PluginDisabledFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\PublicBlockRecoveryFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\ReportEmailHoldFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\SecurityAdminFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\SecurityHeadersFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\SetupGuideStateFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\UserUiStateFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\UserTimelineFixtureBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\CustomRulesTerminalFinalizationFixtureBuilder;

class BrowserFixtureRegistry {

	private const OPTION_PREFIX = 'shield_browser_fixture_';

	/**
	 * @param list<string> $args
	 * @return array<string,mixed>
	 */
	public static function run( string $fixture, string $action, array $args = [] ) :array {
		switch ( $fixture ) {
			case '__all__':
				return self::runAllFixtures( $action );
			case 'actions-queue':
				return self::runActionsQueueFixture( $action, $args );
			case 'central':
				return ( new CentralFixtureBuilder() )->run( $action );
			case 'scan-progress':
				return self::renderScanProgress( $action, $args );
			case 'dashboard-activity':
				return self::runDashboardActivityFixture( $action );
			case 'dashboard-defaults':
				return self::runDashboardDefaultsFixture( $action );
			case 'firewall-rules':
				return self::runFirewallRulesFixture( $action );
			case 'import-export-file':
				return self::runImportExportFileFixture( $action );
			case 'import-export-network':
				return self::runImportExportNetworkFixture( $action, $args );
			case 'ip-analysis-activity-meta':
				return self::runIpAnalysisActivityMetaFixture( $action );
			case 'ip-detect-background':
				return self::runIpDetectBackgroundFixture( $action );
			case 'ip-rules-table':
				return self::runIpRulesTableFixture( $action );
			case 'license-clear':
				return self::runLicenseClearFixture( $action );
			case 'live-traffic-toggle':
				return self::runLiveTrafficToggleFixture( $action );
			case 'login-guard-core':
				return self::runLoginGuardCoreFixture( $action, $args );
			case 'mainwp-sites':
				return self::runMainwpSitesFixture( $action );
			case 'mfa-profile':
				return self::runMfaProfileFixture( $action );
			case 'notbot-altcha':
				return self::runNotBotAltchaFixture( $action, $args );
			case 'plugin-disabled':
				return self::runPluginDisabledFixture( $action );
			case 'public-block-recovery':
				return self::runPublicBlockRecoveryFixture( $action, $args );
			case 'report-email-hold':
				return self::runReportEmailHoldFixture( $action );
			case 'security-admin':
				return self::runSecurityAdminFixture( $action, $args );
			case 'security-headers':
				return self::runSecurityHeadersFixture( $action );
			case 'setup-guide-state':
				return self::runSetupGuideStateFixture( $action, $args );
			case 'custom-rules-terminal-finalization':
				return self::runCustomRulesTerminalFinalizationFixture( $action, $args );
			case 'unlicensed':
				return self::runUnlicensedFixture( $action );
			case 'user-ui-state':
				return self::runUserUiStateFixture( $action );
			case 'user-timeline':
				return self::runUserTimelineFixture( $action );
			default:
				throw new \RuntimeException( 'Unknown browser fixture: '.$fixture );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runAllFixtures( string $action ) :array {
		if ( $action !== 'cleanup' ) {
			throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}

		self::runActionsQueueFixture( 'cleanup', [] );
		( new CentralFixtureBuilder() )->run( 'cleanup' );
		self::runDashboardActivityFixture( 'cleanup' );
		self::runDashboardDefaultsFixture( 'cleanup' );
		self::runFirewallRulesFixture( 'cleanup' );
		self::runImportExportFileFixture( 'cleanup' );
		self::runImportExportNetworkFixture( 'cleanup' );
		self::runIpAnalysisActivityMetaFixture( 'cleanup' );
		self::runIpDetectBackgroundFixture( 'cleanup' );
		self::runIpRulesTableFixture( 'cleanup' );
		self::runLicenseClearFixture( 'cleanup' );
		self::runLiveTrafficToggleFixture( 'cleanup' );
		self::runLoginGuardCoreFixture( 'cleanup', [] );
		self::runMainwpSitesFixture( 'cleanup' );
		self::runMfaProfileFixture( 'cleanup' );
		self::runNotBotAltchaFixture( 'cleanup', [] );
		self::runPluginDisabledFixture( 'cleanup' );
		self::runPublicBlockRecoveryFixture( 'cleanup', [] );
		self::runReportEmailHoldFixture( 'cleanup' );
		self::runSecurityAdminFixture( 'cleanup', [] );
		self::runSecurityHeadersFixture( 'cleanup' );
		self::runSetupGuideStateFixture( 'cleanup', [] );
		self::runCustomRulesTerminalFinalizationFixture( 'cleanup', [] );
		self::runUnlicensedFixture( 'cleanup' );
		self::runUserTimelineFixture( 'cleanup' );
		return [ 'cleaned' => true ];
	}

	private static function runUserTimelineFixture( string $action ) :array {
		if ( !\in_array( $action, [ 'seed', 'cleanup' ], true ) ) {
			throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
		$builder = new UserTimelineFixtureBuilder();
		$option = self::fixtureOptionKey( 'user-timeline' );
		$state = \get_option( $option, [] );
		if ( !empty( $state ) ) {
			$builder->cleanup( $state );
			\delete_option( $option );
		}
		if ( $action === 'cleanup' ) {
			return [ 'cleaned' => true ];
		}
		$result = $builder->seed();
		\update_option( $option, $result[ 'state' ], false );
		return $result[ 'contract' ];
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runUserUiStateFixture( string $action ) :array {
		if ( $action !== 'reset' ) {
			throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}

		return ( new UserUiStateFixtureBuilder() )->reset();
	}

	/** @param list<string> $args */
	private static function renderScanProgress( string $action, array $args ) :array {
		$state = self::requireScenario( $args );
		if ( $action !== 'render' || !\in_array( $state, [ ScansProgress::STATE_RUNNING, ScansProgress::STATE_COMPLETED, ScansProgress::STATE_FAILED ], true ) ) {
			throw new \RuntimeException( 'Unknown scan progress render scenario.' );
		}
		RuntimeTestState::loginAsSecurityAdmin();
		return [
			'progress_state' => $state,
			'progress_html'  => RuntimeTestState::controller()->action_router->render( ScansProgress::SLUG, [
				'state'           => $state,
				'scan_rows'       => $state === ScansProgress::STATE_RUNNING ? self::scanProgressFixtureRows() : [],
				'scan_slugs'      => [ 'afs', 'wpv', 'apc' ],
				'failure_message' => $state === ScansProgress::STATE_FAILED ? 'Browser fixture failure' : '',
				'warnings'        => [],
			] ),
		];
	}

	/**
	 * One scan running part way through a plugin, the others waiting their turn.
	 * @return list<array<string,mixed>>
	 */
	private static function scanProgressFixtureRows() :array {
		$row = fn( int $id, string $scan, string $name, string $status, int $progress, string $scopeType = 'full', string $scopeKey = '' ) :array => [
			'id' => $id,
			'scan' => $scan,
			'name' => $name,
			'scope_type' => $scopeType,
			'scope_key' => $scopeKey,
			'raw_status' => $status === 'running' ? 'running' : 'built',
			'display_status' => $status,
			'is_current' => $status === 'running',
			'is_stale' => false,
			'can_attempt_recovery' => false,
			'progress' => $progress,
			'total_items' => 100,
			'unfinished' => 100 - $progress,
		];
		return [
			$row( 31, 'afs', 'WordPress Filesystem Scan', 'running', 42, 'plugin', 'akismet' ),
			$row( 32, 'wpv', 'Vulnerabilities', 'waiting', 0 ),
			$row( 33, 'apc', 'Abandoned Plugins', 'waiting', 0 ),
		];
	}

	/** @param list<string> $args */
	private static function runCustomRulesTerminalFinalizationFixture( string $action, array $args ) :array {
		$builder = new CustomRulesTerminalFinalizationFixtureBuilder();
		$key = self::fixtureOptionKey( 'custom-rules-terminal-finalization' );
		$state = \get_option( $key, [] );
		$state = \is_array( $state ) ? $state : [];
		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $key );
				return [ 'cleaned' => true ];
			case 'seed':
				$scenario = self::requireScenario( $args );
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $key );
				}
				$result = $builder->seed( $scenario, \trim( $args[ 1 ] ?? '' ) );
				\update_option( $key, $result[ 'state' ], false );
				return $result[ 'contract' ];
			case 'activate':
				$result = $builder->activate( $state, \trim( $args[ 0 ] ?? '' ) );
				\update_option( $key, $result[ 'state' ], false );
				return $result[ 'contract' ];
			case 'inspect':
				$scenario = self::requireScenario( $args );
				if ( ( $state[ 'scenario' ] ?? '' ) !== $scenario ) {
					throw new \RuntimeException( 'Fixture scenario does not match stored state.' );
				}
				return $builder->inspect( $state, \trim( $args[ 1 ] ?? '' ) );
			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runLicenseClearFixture( string $action ) :array {
		$builder = new LicenseClearFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'license-clear' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect( $state );

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runReportEmailHoldFixture( string $action ) :array {
		$builder = new ReportEmailHoldFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'report-email-hold' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect( $state );

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	private static function runPluginDisabledFixture( string $action ) :array {
		$builder = new PluginDisabledFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'plugin-disabled' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect();

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	private static function runFirewallRulesFixture( string $action ) :array {
		$builder = new FirewallRulesFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'firewall-rules' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
				}
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect( $state );

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	private static function runLiveTrafficToggleFixture( string $action ) :array {
		$builder = new LiveTrafficToggleFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'live-traffic-toggle' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect( $state );

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @param list<string> $args
	 * @return array<string,mixed>
	 */
	private static function runActionsQueueFixture( string $action, array $args ) :array {
		$builder = new ActionsQueueFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'actions-queue' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$leftoverPaths = $builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true, 'leftover_paths' => $leftoverPaths ];

			case 'inspect':
				$scenario = self::requireScenario( $args );
				return $builder->inspect( $scenario );

			case 'seed':
				$scenario = self::requireScenario( $args );
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed( $scenario );
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runDashboardDefaultsFixture( string $action ) :array {
		$builder = new DashboardDefaultsFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'dashboard-defaults' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect( $state );

			case 'reset-defaults':
				return $builder->resetDefaults( $state );

			case 'prepare-actions-all-clear':
				return $builder->prepareActionsAllClear( $state );

			case 'prepare-maintenance-warning':
				return $builder->prepareMaintenanceWarning( $state );

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runImportExportFileFixture( string $action ) :array {
		$builder = new ImportExportFileFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'import-export-file' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @param list<string> $args
	 * @return array<string,mixed>
	 */
	private static function runImportExportNetworkFixture( string $action, array $args = [] ) :array {
		$builder = new ImportExportNetworkFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'import-export-network' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed( $args );
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @param list<string> $args
	 * @return array<string,mixed>
	 */
	private static function runLoginGuardCoreFixture( string $action, array $args ) :array {
		$builder = new LoginGuardCoreFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'login-guard-core' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect( $state );

			case 'seed':
				$scenario = self::requireScenario( $args );
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed( $scenario );
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runIpAnalysisActivityMetaFixture( string $action ) :array {
		$builder = new IpAnalysisActivityMetaFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'ip-analysis-activity-meta' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect( $state );

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runIpDetectBackgroundFixture( string $action ) :array {
		$builder = new IpDetectBackgroundFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'ip-detect-background' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runIpRulesTableFixture( string $action ) :array {
		$builder = new IpRulesTableFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'ip-rules-table' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect( $state );

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runMainwpSitesFixture( string $action ) :array {
		$builder = new MainwpSitesFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'mainwp-sites' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runUnlicensedFixture( string $action ) :array {
		$builder = new UnlicensedFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'unlicensed' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runMfaProfileFixture( string $action ) :array {
		$builder = new MfaProfileFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'mfa-profile' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect( $state );

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runNotBotAltchaFixture( string $action, array $args ) :array {
		$builder = new NotBotAltchaFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'notbot-altcha' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'add-ip':
				\update_option( $optionKey, $builder->addIp( $state, (string)( $args[ 0 ] ?? '' ) ), false );
				return [ 'updated' => true ];
			case 'mode':
				RuntimeTestState::restoreOptions( [ 'silentcaptcha_cookie_free' => ( $args[ 0 ] ?? '' ) === 'cookie_free' ? 'Y' : 'N' ] );
				return [ 'updated' => true ];
			case 'timing':
				\update_option( 'shield_browser_notbot_timing', \json_decode( $args[ 0 ] ?? 'null', true ), false );
				return [ 'updated' => true ];
			case 'cleanup':
				\delete_option( 'shield_browser_notbot_timing' );
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect( $state, (string)( $args[ 0 ] ?? '' ) );

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed( \trim( $args[ 0 ] ?? '' ) );
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @param list<string> $args
	 * @return array<string,mixed>
	 */
	private static function runPublicBlockRecoveryFixture( string $action, array $args ) :array {
		$builder = new PublicBlockRecoveryFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'public-block-recovery' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'seed':
				$scenario = self::requireScenario( $args );
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed( $scenario );
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @param list<string> $args
	 * @return array<string,mixed>
	 */
	private static function runSecurityAdminFixture( string $action, array $args ) :array {
		$builder = new SecurityAdminFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'security-admin' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'inspect':
				return $builder->inspect( $state );

			case 'seed':
				$scenario = self::requireScenario( $args );
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed( $scenario );
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runDashboardActivityFixture( string $action ) :array {
		$builder = new DashboardActivityFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'dashboard-activity' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function runSecurityHeadersFixture( string $action ) :array {
		$builder = new SecurityHeadersFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'security-headers' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'seed':
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed();
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @param list<string> $args
	 * @return array<string,mixed>
	 */
	private static function runSetupGuideStateFixture( string $action, array $args ) :array {
		$builder = new SetupGuideStateFixtureBuilder();
		$optionKey = self::fixtureOptionKey( 'setup-guide-state' );
		$state = \get_option( $optionKey, [] );
		$state = \is_array( $state ) ? $state : [];

		switch ( $action ) {
			case 'cleanup':
				$builder->cleanup( $state );
				\delete_option( $optionKey );
				return [ 'cleaned' => true ];

			case 'seed':
				$scenario = self::requireScenario( $args );
				if ( $state !== [] ) {
					$builder->cleanup( $state );
					\delete_option( $optionKey );
				}

				$result = $builder->seed( $scenario );
				\update_option( $optionKey, $result[ 'state' ], false );
				return $result[ 'contract' ];

			default:
				throw new \RuntimeException( 'Unknown browser fixture action: '.$action );
		}
	}

	/**
	 * @param list<string> $args
	 */
	private static function requireScenario( array $args ) :string {
		$scenario = \trim( $args[ 0 ] ?? '' );
		if ( $scenario === '' ) {
			throw new \RuntimeException( 'Missing fixture scenario.' );
		}

		return $scenario;
	}

	private static function fixtureOptionKey( string $fixture ) :string {
		$key = \preg_replace( '/[^a-z0-9_]/', '_', \strtolower( $fixture ) );
		return self::OPTION_PREFIX.( \is_string( $key ) ? $key : 'fixture' );
	}
}
