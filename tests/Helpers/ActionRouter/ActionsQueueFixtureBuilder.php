<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\CloakedPlugins\{
	CloakedPluginFinding,
	CloakedPluginState,
	CloakReason,
	PluginType
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\{
	RuntimeTestState,
	TestDataFactory
};

/**
 * @phpstan-type FixtureState array{
 *   scenario:string,
 *   options_snapshot:array<string,mixed>,
 *   scan_ids:list<int>,
 *   scan_result_ids:list<int>,
 *   result_item_ids:list<int>,
 *   meta_ids:list<int>,
 *   file_lock_ids:list<int>,
 *   malware_ids:list<int>,
 *   raw_option_stores:array<string,mixed>|null,
 *   cloaked_plugin_paths:list<string>,
 *   core_fixture_paths:list<string>
 * }
 * @phpstan-type ScenarioContract array{
 *   scenario:string,
 *   bucket_key:string,
 *   group_key:string,
 *   group_section:'active'|'healthy',
 *   detail_shell:string,
 *   panel_target:string,
 *   is_lazy_panel:bool,
 *   is_interactive:bool,
 *   context?:array<string,mixed>
 * }
 * @phpstan-type ScenarioDefinition array{
 *   scenario:string,
 *   target_group_key:string,
 *   expected_detail_shell:string,
 *   expected_lazy_panel:bool,
 *   expected_interactivity:bool,
 *   require_scan_results_table:bool,
 *   require_populated_scan_results_table:bool,
 *   context?:array<string,mixed>
 * }
 */
class ActionsQueueFixtureBuilder {

	private const FILE_LOCKER_API_MOCK_OPTION = 'shield_browser_fixture_filelocker_api';

	private const OPTION_KEYS = [
		'enable_core_file_integrity_scan',
		'enable_wpvuln_scan',
		'enabled_scan_apc',
		'file_scan_areas',
		'file_locker',
		'last_known_cache_basedirs',
		'preferred_temp_dir',
		'snapi_data',
		'filelocker_state',
		'license_data',
		'license_activated_at',
		'license_deactivated_at',
		'ignored_maintenance_items',
		'maintenance_alert_items',
		'transgression_limit',
		'enable_password_policies',
	];

	private const REQUIRED_DB_KEYS = [
		'scans',
		'scan_results',
		'scan_result_items',
		'scan_result_item_meta',
	];

	/** @var ActionsQueueRuntimeProbe|null */
	private $runtimeProbe;

	public function __construct( ?ActionsQueueRuntimeProbe $runtimeProbe = null ) {
		$this->runtimeProbe = $runtimeProbe;
	}

	/**
	 * @return array{contract:ScenarioContract,state:FixtureState}
	 */
	public function seed( string $scenario ) :array {
		RuntimeTestState::loginAsSecurityAdmin();
		RuntimeTestState::ensureDb( self::REQUIRED_DB_KEYS );

		$state = $this->newFixtureState( $scenario );

		try {
			$this->resetRuntimeState();
			$definition = $this->seedScenario( $scenario, $state );
			RuntimeTestState::resetScanResultCountMemoization();

			return [
				'contract' => $this->verifyScenario( $definition ),
				'state'    => $state,
			];
		}
		catch ( \Throwable $throwable ) {
			$this->cleanup( $state );
			throw $throwable;
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	public function inspect( string $scenario ) :array {
		RuntimeTestState::loginAsSecurityAdmin();
		RuntimeTestState::ensureDb( self::REQUIRED_DB_KEYS );

		$state = $this->newFixtureState( $scenario );

		try {
			$this->resetRuntimeState();
			$definition = $this->seedScenario( $scenario, $state );
			RuntimeTestState::resetScanResultCountMemoization();

			$diagnostics = $this->runtimeProbe()->inspect();
			$groupContext = $this->runtimeProbe()->locateGroupContext( $definition[ 'target_group_key' ] );
			$group = $groupContext === null ? [] : $this->runtimeProbe()->inspectGroup( $groupContext );

			return [
				'scenario'      => $scenario,
				'definition'    => $definition,
				'group_context' => $groupContext,
				'group'         => $group,
				'detail'        => $groupContext === null || empty( $group[ 'is_interactive' ] )
					? []
					: $this->runtimeProbe()->inspectDetail( $groupContext ),
				'diagnostics'   => $diagnostics,
			];
		}
		finally {
			$this->cleanup( $state );
		}
	}

	/**
	 * Undoes everything a seed did, as far as it can.
	 * @phpstan-param FixtureState $state
	 * @return list<string> the files and directories it created that couldn't be removed
	 */
	public function cleanup( array $state ) :array {
		RuntimeTestState::ensureDb( self::REQUIRED_DB_KEYS );
		$con = RuntimeTestState::controller();

		if ( !empty( $state[ 'file_lock_ids' ] ) ) {
			RuntimeTestState::requireDbHandler( 'file_locker', true );
		}
		if ( !empty( $state[ 'malware_ids' ] ) ) {
			RuntimeTestState::requireDbHandler( 'malware', true );
		}

		foreach ( [
			[ 'malware', $state[ 'malware_ids' ] ?? [] ],
			[ 'file_locker', $state[ 'file_lock_ids' ] ?? [] ],
			[ 'scan_result_item_meta', $state[ 'meta_ids' ] ?? [] ],
			[ 'scan_results', $state[ 'scan_result_ids' ] ?? [] ],
			[ 'scan_result_items', $state[ 'result_item_ids' ] ?? [] ],
			[ 'scans', $state[ 'scan_ids' ] ?? [] ],
		] as [ $dbKey, $ids ] ) {
			foreach ( \is_array( $ids ) ? $ids : [] as $id ) {
				$id = (int)$id;
				if ( $id > 0 ) {
					$con->db_con->{$dbKey}
						->getQueryDeleter()
						->deleteById( $id );
				}
			}
		}

		RuntimeTestState::clearFileLocks();
		RuntimeTestState::resetScanResultCountMemoization();
		\delete_option( self::FILE_LOCKER_API_MOCK_OPTION );
		\delete_option( $this->fileLockerAnalysisStartedAtKey() );
		RuntimeTestState::restoreOptions(
			\is_array( $state[ 'options_snapshot' ] ?? null ) ? $state[ 'options_snapshot' ] : []
		);
		$leftoverPaths = \array_merge(
			$this->removeCloakedPluginFixtureFiles( $state ),
			$this->removeFixturePaths( \is_array( $state[ 'core_fixture_paths' ] ?? null ) ? $state[ 'core_fixture_paths' ] : [] )
		);
		if ( \is_array( $state[ 'raw_option_stores' ] ?? null ) ) {
			( new RawOptionStoreSnapshot() )->restore( $state[ 'raw_option_stores' ], 'Actions Queue cloaked fixture' );
		}
		$this->resetCloakedPluginFindingsCache();

		\delete_site_transient( 'update_plugins' );
		\wp_set_current_user( 0 );
		RuntimeTestState::controller()->this_req->is_security_admin = false;

		return $leftoverPaths;
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedWpContentFolders( array &$state ) :array {
		RuntimeTestState::applyPremiumCapabilities( [ 'scan_files_everywhere' ] );
		$options = [ 'enable_core_file_integrity_scan' => 'Y', 'file_scan_areas' => [ 'wp', 'wpcontent' ] ];
		foreach ( $options as $key => $value ) {
			RuntimeTestState::controller()->opts->optSet( $key, $value );
		}
		RuntimeTestState::controller()->opts->store();
		RuntimeTestState::forcePersistOptions( $options );
		$id = TestDataFactory::insertCompletedScan( 'afs' );
		$this->trackId( $state, 'scan_ids', $id );
		$dir = \trailingslashit( WP_CONTENT_DIR ).'shield-folders-'.\wp_generate_uuid4();
		if ( !\mkdir( $dir ) ) {
			throw new \RuntimeException( 'Could not create the WP Content fixture.' );
		}
		$state[ 'core_fixture_paths' ][] = $dir;
		foreach ( [ $dir.'/one.js', $dir.'/two.js', $dir.'/three.php', $dir.'.php' ] as $path ) {
			if ( \file_put_contents( $path, "fixture\n" ) === false ) {
				throw new \RuntimeException( 'Could not write the WP Content fixture.' );
			}
			$state[ 'core_fixture_paths' ][] = $path;
			$this->trackScanResult( $state, TestDataFactory::insertAfsFileScanResultTracked(
				$id, $path, [ 'is_in_wpcontent' => 1, 'is_unidentified' => 1 ]
			) );
		}
		return [
			'scenario'                             => 'wp_content_folders',
			'target_group_key'                     => 'wpcontent',
			'expected_interactivity'               => true,
			'expected_detail_shell'                => 'direct_table',
			'expected_lazy_panel'                  => false,
			'require_scan_results_table'           => true,
			'require_populated_scan_results_table' => true,
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedScenario( string $scenario, array &$state ) :array {
		switch ( $scenario ) {
			case 'wp_content_folders':
				return $this->seedWpContentFolders( $state );
			case 'direct_table':
				return $this->seedDirectTable( $state );
			case 'unavailable_file_direct_table':
				return $this->seedDirectTable( $state, true );
			case 'malai_lookup_contexts':
				return $this->seedMalaiLookupContexts( $state );
			case 'malware_direct_table':
				return $this->seedMalwareDirectTable( $state );
			case 'predicted_clean_only':
				return $this->seedMalwareDirectTable( $state, true );
			case 'malware_assessments':
				return $this->seedMalwareAssessments( $state );
			case 'ignored_plugin_direct_table':
				return $this->seedIgnoredPluginDirectTable( $state );
			case 'ignored_wordpress_direct_table':
				return $this->seedIgnoredWordpressDirectTable( $state );
			case 'ignored_theme_direct_table':
				return $this->seedIgnoredThemeDirectTable( $state );
			case 'ignored_malware_direct_table':
				return $this->seedIgnoredMalwareDirectTable( $state );
			case 'file_locker_lazy':
				return $this->seedFileLockerLazy( $state );
			case 'empty_cloaked_plugins':
				return $this->seedEmptyCloakedPlugins( $state );
			case 'ignored_cloaked_plugins':
				return $this->seedIgnoredCloakedPlugins( $state );
			case 'abandoned_plugins':
				return $this->seedAbandonedPlugins( $state );
			case 'inactive_plugins':
				return $this->seedInactivePlugins( $state );
			case 'scan_counts':
				return $this->seedScanCounts( $state );
			case 'configuration':
				return $this->seedConfiguration();
			case 'scan_enablement':
				$definition = $this->seedProUpsell();
				RuntimeTestState::applyPremiumCapabilities( [ 'scan_file_areas', 'scan_malware_local', 'scan_pluginsthemes_local', 'scan_vulnerabilities', 'scan_file_locker' ] );
				RuntimeTestState::controller()->cache_dir_handler->buildSubDir( 'browser-fixture' );
				$definition[ 'scenario' ] = 'scan_enablement';
				$definition[ 'context' ] = [];
				return $definition;
			case 'pro_upsell':
				return $this->seedProUpsell();
			default:
				throw new \RuntimeException( 'Unknown Actions Queue fixture scenario: '.$scenario );
		}
	}

	/**
	 * @return ScenarioDefinition
	 */
	private function seedProUpsell() :array {
		RuntimeTestState::disablePremiumCapabilities();
		RuntimeTestState::controller()->opts
			->optSet( 'enable_core_file_integrity_scan', 'N' )
			->optSet( 'enable_wpvuln_scan', 'N' )
			->optSet( 'enabled_scan_apc', 'N' )
			->optSet( 'file_scan_areas', [] )
			->optSet( 'file_locker', [] )
			->store();
		RuntimeTestState::forcePersistOptions( [
			'enable_core_file_integrity_scan' => 'N',
			'enable_wpvuln_scan'              => 'N',
			'enabled_scan_apc'                => 'N',
			'file_scan_areas'                 => [],
			'file_locker'                     => [],
		] );
		RuntimeTestState::resetScanResultCountMemoization();

		return [
			'scenario'                    => 'pro_upsell',
			'target_group_key'            => 'malware',
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => true,
			'require_scan_results_table'  => false,
			'require_populated_scan_results_table' => false,
			'context'                     => [
				'pro_upsell_group_keys' => [ 'malware', 'vulnerabilities', 'plugins', 'themes', 'file_locker' ],
			],
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedDirectTable( array &$state, bool $unavailableFile = false ) :array {
		RuntimeTestState::applyPremiumCapabilities( [
			'scan_file_areas',
			'scan_pluginsthemes_local',
			'scan_vulnerabilities',
		] );

		RuntimeTestState::controller()->opts
			->optSet( 'enable_core_file_integrity_scan', 'Y' )
			->optSet( 'enable_wpvuln_scan', 'Y' )
			->optSet( 'enabled_scan_apc', 'Y' )
			->optSet( 'preferred_temp_dir', WP_CONTENT_DIR )
			->optSet( 'file_scan_areas', [ 'wp', 'plugins', 'themes' ] )
			->store();
		RuntimeTestState::forcePersistOptions( [
			'enable_core_file_integrity_scan' => 'Y',
			'enable_wpvuln_scan'              => 'Y',
			'enabled_scan_apc'                => 'Y',
			'preferred_temp_dir'              => WP_CONTENT_DIR,
			'file_scan_areas'                 => [ 'wp', 'plugins', 'themes' ],
		] );
		RuntimeTestState::primeCacheSubDir( 'browser-fixtures-actions-queue' );

		$pluginSlug = RuntimeTestState::controller()->base_file;
		$pathFragment = $this->pluginMainPathFragment( $pluginSlug );
		if ( $unavailableFile ) {
			$pathFragment = \dirname( $pathFragment ).'/shield-browser-missing-'.\wp_generate_uuid4().'.php';
			if ( \file_exists( \path_join( ABSPATH, $pathFragment ) ) ) {
				throw new \RuntimeException( 'Unavailable-file fixture path must not exist.' );
			}
		}
		$scanId = TestDataFactory::insertCompletedScan( 'afs' );
		$this->trackId( $state, 'scan_ids', $scanId );
		$this->trackScanResult( $state, TestDataFactory::insertAfsFileScanResultTracked(
			$scanId,
			$pathFragment,
			[
				'is_in_plugin'    => 1,
				'is_unrecognised' => $unavailableFile ? 0 : 1,
				'is_missing'      => $unavailableFile ? 1 : 0,
				'ptg_slug'        => $pluginSlug,
			]
		) );
		$vulnerabilityScanId = TestDataFactory::insertCompletedScan( 'wpv' );
		$this->trackId( $state, 'scan_ids', $vulnerabilityScanId );
		$this->trackScanResult( $state, TestDataFactory::insertScanResultItemTracked( $vulnerabilityScanId, [
			'item_id'       => $pluginSlug,
			'is_vulnerable' => 1,
		] ) );

		return [
			'scenario'                    => $unavailableFile ? 'unavailable_file_direct_table' : 'direct_table',
			'target_group_key'            => 'plugins:'.$pluginSlug,
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => true,
			'require_scan_results_table'  => true,
			'require_populated_scan_results_table' => true,
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedMalaiLookupContexts( array &$state ) :array {
		RuntimeTestState::applyPremiumCapabilities( [
			'scan_file_areas',
			'scan_malware_malai',
			'scan_pluginsthemes_local',
		] );

		RuntimeTestState::controller()->opts
			->optSet( 'enable_core_file_integrity_scan', 'Y' )
			->optSet( 'enabled_scan_apc', 'Y' )
			->optSet( 'preferred_temp_dir', WP_CONTENT_DIR )
			->optSet( 'file_scan_areas', [ 'wp', 'plugins', 'themes' ] )
			->store();
		RuntimeTestState::forcePersistOptions( [
			'enable_core_file_integrity_scan' => 'Y',
			'enabled_scan_apc'                => 'Y',
			'preferred_temp_dir'              => WP_CONTENT_DIR,
			'file_scan_areas'                 => [ 'wp', 'plugins', 'themes' ],
		] );
		RuntimeTestState::primeCacheSubDir( 'browser-fixtures-actions-queue' );

		$pluginSlug = RuntimeTestState::controller()->base_file;
		$themeSlug = (string)\wp_get_theme()->get_stylesheet();
		$themeFile = 'functions.php';
		if ( $themeSlug === '' || !\is_file( \get_theme_root().'/'.$themeSlug.'/'.$themeFile ) ) {
			throw new \RuntimeException( 'Unable to locate an active theme functions.php file for the MAL{ai} fixture.' );
		}

		$scanId = TestDataFactory::insertCompletedScan( 'afs' );
		$this->trackId( $state, 'scan_ids', $scanId );

		$pluginTracked = TestDataFactory::insertAfsFileScanResultTracked(
			$scanId,
			$this->pluginMainPathFragment( $pluginSlug ),
			[
				'is_in_plugin'    => 1,
				'is_unrecognised' => 1,
				'ptg_slug'        => $pluginSlug,
			]
		);
		$this->trackScanResult( $state, $pluginTracked );

		$themeTracked = TestDataFactory::insertAfsFileScanResultTracked(
			$scanId,
			$this->themeFilePathFragment( $themeSlug, $themeFile ),
			[
				'is_in_theme'     => 1,
				'is_unrecognised' => 1,
				'ptg_slug'        => $themeSlug,
			]
		);
		$this->trackScanResult( $state, $themeTracked );

		// An unrecognised core finding is an extra file in a core folder. One of WordPress's own files can't stand in:
		// loading the results settles a finding for an original core file as a clean rescan.
		$corePathFragment = 'wp-includes/shield-browser-unrecognised-'.\wp_generate_uuid4().'.php';
		$corePath = \path_join( ABSPATH, $corePathFragment );
		if ( \file_put_contents( $corePath, "<?php\n" ) === false ) {
			throw new \RuntimeException( 'Unable to create the unrecognised core file for the MAL{ai} fixture.' );
		}
		$state[ 'core_fixture_paths' ][] = $corePath;
		$coreTracked = TestDataFactory::insertAfsFileScanResultTracked( $scanId, $corePathFragment, [
			'is_in_core'      => 1,
			'is_unrecognised' => 1,
		] );
		$this->trackScanResult( $state, $coreTracked );

		return [
			'scenario'                    => 'malai_lookup_contexts',
			'target_group_key'            => 'plugins:'.$pluginSlug,
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => true,
			'require_scan_results_table'  => true,
			'require_populated_scan_results_table' => true,
			'context'                     => [
				'plugin_slug' => $pluginSlug,
				'theme_slug'  => $themeSlug,
				'plugin_rid'  => (int)$pluginTracked[ 'result_item_id' ],
				'theme_rid'   => (int)$themeTracked[ 'result_item_id' ],
				'core_rid'    => (int)$coreTracked[ 'result_item_id' ],
			],
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedIgnoredPluginDirectTable( array &$state ) :array {
		RuntimeTestState::applyPremiumCapabilities( [
			'scan_file_areas',
			'scan_pluginsthemes_local',
		] );

		RuntimeTestState::controller()->opts
			->optSet( 'enable_core_file_integrity_scan', 'Y' )
			->optSet( 'preferred_temp_dir', WP_CONTENT_DIR )
			->optSet( 'file_scan_areas', [ 'wp', 'plugins' ] )
			->store();
		RuntimeTestState::forcePersistOptions( [
			'enable_core_file_integrity_scan' => 'Y',
			'preferred_temp_dir'              => WP_CONTENT_DIR,
			'file_scan_areas'                 => [ 'wp', 'plugins' ],
		] );
		RuntimeTestState::primeCacheSubDir( 'browser-fixtures-actions-queue' );

		$pluginSlug = RuntimeTestState::controller()->base_file;
		$scanId = TestDataFactory::insertCompletedScan( 'afs' );
		$this->trackId( $state, 'scan_ids', $scanId );

		$active = TestDataFactory::insertAfsFileScanResultTracked(
			$scanId,
			$this->pluginMainPathFragment( $pluginSlug ),
			[
				'is_in_plugin' => 1,
				'ptg_slug'     => $pluginSlug,
			]
		);
		$this->trackScanResult( $state, $active );

		foreach ( [ 'ignored-a.php', 'ignored-b.php' ] as $file ) {
			$tracked = TestDataFactory::insertAfsFileScanResultTracked(
				$scanId,
				$this->pluginFilePathFragment( $pluginSlug, $file ),
				[
					'is_in_plugin' => 1,
					'ptg_slug'     => $pluginSlug,
				]
			);
			$this->trackScanResult( $state, $tracked );
			TestDataFactory::markScanResultItemIgnored( (int)$tracked[ 'result_item_id' ] );
		}

		return [
			'scenario'                    => 'ignored_plugin_direct_table',
			'target_group_key'            => 'plugins:'.$pluginSlug,
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => true,
			'require_scan_results_table'  => true,
			'require_populated_scan_results_table' => true,
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedIgnoredWordpressDirectTable( array &$state ) :array {
		RuntimeTestState::applyPremiumCapabilities( [
			'scan_file_areas',
		] );

		RuntimeTestState::controller()->opts
			->optSet( 'enable_core_file_integrity_scan', 'Y' )
			->optSet( 'preferred_temp_dir', WP_CONTENT_DIR )
			->optSet( 'file_scan_areas', [ 'wp' ] )
			->store();
		RuntimeTestState::forcePersistOptions( [
			'enable_core_file_integrity_scan' => 'Y',
			'preferred_temp_dir'              => WP_CONTENT_DIR,
			'file_scan_areas'                 => [ 'wp' ],
		] );
		RuntimeTestState::primeCacheSubDir( 'browser-fixtures-actions-queue' );

		$scanId = TestDataFactory::insertCompletedScan( 'afs' );
		$this->trackId( $state, 'scan_ids', $scanId );

		$active = TestDataFactory::insertAfsFileScanResultTracked( $scanId, 'wp-admin/includes/plugin.php', [
			'is_in_core' => 1,
		] );
		$this->trackScanResult( $state, $active );

		foreach ( [ 'wp-admin/admin.php', 'wp-includes/version.php' ] as $pathFragment ) {
			$tracked = TestDataFactory::insertAfsFileScanResultTracked( $scanId, $pathFragment, [
				'is_in_core' => 1,
			] );
			$this->trackScanResult( $state, $tracked );
			TestDataFactory::markScanResultItemIgnored( (int)$tracked[ 'result_item_id' ] );
		}

		return [
			'scenario'                    => 'ignored_wordpress_direct_table',
			'target_group_key'            => 'wordpress',
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => true,
			'require_scan_results_table'  => true,
			'require_populated_scan_results_table' => true,
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedIgnoredThemeDirectTable( array &$state ) :array {
		RuntimeTestState::applyPremiumCapabilities( [
			'scan_file_areas',
			'scan_pluginsthemes_local',
		] );

		RuntimeTestState::controller()->opts
			->optSet( 'enable_core_file_integrity_scan', 'Y' )
			->optSet( 'preferred_temp_dir', WP_CONTENT_DIR )
			->optSet( 'file_scan_areas', [ 'wp', 'themes' ] )
			->store();
		RuntimeTestState::forcePersistOptions( [
			'enable_core_file_integrity_scan' => 'Y',
			'preferred_temp_dir'              => WP_CONTENT_DIR,
			'file_scan_areas'                 => [ 'wp', 'themes' ],
		] );
		RuntimeTestState::primeCacheSubDir( 'browser-fixtures-actions-queue' );

		$themeSlug = (string)\wp_get_theme()->get_stylesheet();
		if ( $themeSlug === '' ) {
			throw new \RuntimeException( 'Unable to determine the active theme for the Actions Queue fixture.' );
		}

		$scanId = TestDataFactory::insertCompletedScan( 'afs' );
		$this->trackId( $state, 'scan_ids', $scanId );

		$active = TestDataFactory::insertAfsFileScanResultTracked(
			$scanId,
			$this->themeFilePathFragment( $themeSlug, 'index.php' ),
			[
				'is_in_theme' => 1,
				'ptg_slug'    => $themeSlug,
			]
		);
		$this->trackScanResult( $state, $active );

		foreach ( [ 'style.css', 'functions.php' ] as $file ) {
			$tracked = TestDataFactory::insertAfsFileScanResultTracked(
				$scanId,
				$this->themeFilePathFragment( $themeSlug, $file ),
				[
					'is_in_theme' => 1,
					'ptg_slug'    => $themeSlug,
				]
			);
			$this->trackScanResult( $state, $tracked );
			TestDataFactory::markScanResultItemIgnored( (int)$tracked[ 'result_item_id' ] );
		}

		return [
			'scenario'                    => 'ignored_theme_direct_table',
			'target_group_key'            => 'themes:'.$themeSlug,
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => true,
			'require_scan_results_table'  => true,
			'require_populated_scan_results_table' => true,
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedIgnoredMalwareDirectTable( array &$state ) :array {
		RuntimeTestState::applyPremiumCapabilities( [
			'scan_malware_local',
		] );

		RuntimeTestState::controller()->opts
			->optSet( 'enable_core_file_integrity_scan', 'Y' )
			->optSet( 'file_scan_areas', [ 'wp', 'malware_php' ] )
			->store();
		RuntimeTestState::forcePersistOptions( [
			'enable_core_file_integrity_scan' => 'Y',
			'file_scan_areas'                 => [ 'wp', 'malware_php' ],
		] );
		RuntimeTestState::primeCacheSubDir( 'browser-fixtures-actions-queue' );

		$scanId = TestDataFactory::insertCompletedScan( 'afs' );
		$this->trackId( $state, 'scan_ids', $scanId );

		$active = TestDataFactory::insertAfsFileScanResultTracked( $scanId, 'wp-admin/includes/plugin.php', [
			'is_mal' => 1,
		] );
		$this->trackScanResult( $state, $active );

		foreach ( [ 'wp-config.php', 'index.php' ] as $pathFragment ) {
			$tracked = TestDataFactory::insertAfsFileScanResultTracked( $scanId, $pathFragment, [
				'is_mal' => 1,
			] );
			$this->trackScanResult( $state, $tracked );
			TestDataFactory::markScanResultItemIgnored( (int)$tracked[ 'result_item_id' ] );
		}

		return [
			'scenario'                    => 'ignored_malware_direct_table',
			'target_group_key'            => 'malware',
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => true,
			'require_scan_results_table'  => true,
			'require_populated_scan_results_table' => true,
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedMalwareDirectTable( array &$state, bool $predictedOnly = false ) :array {
		RuntimeTestState::applyPremiumCapabilities( [
			'scan_malware_local',
		] );

		RuntimeTestState::controller()->opts
			->optSet( 'enable_core_file_integrity_scan', 'Y' )
			->optSet( 'file_scan_areas', [ 'wp', 'malware_php' ] )
			->store();
		RuntimeTestState::forcePersistOptions( [
			'enable_core_file_integrity_scan' => 'Y',
			'file_scan_areas'                 => [ 'wp', 'malware_php' ],
		] );
		RuntimeTestState::primeCacheSubDir( 'browser-fixtures-actions-queue' );

		$scanId = TestDataFactory::insertCompletedScan( 'afs' );
		$this->trackId( $state, 'scan_ids', $scanId );
		$meta = [ 'is_mal' => 1 ];
		if ( $predictedOnly ) {
			RuntimeTestState::requireDbHandler( 'malware', true );
			$meta[ 'malware_record_id' ] = TestDataFactory::insertMalwareRecord( 'wp-config.php', 'browser-predicted', [
				'malai_status'         => 'predicted_clean',
				'last_malai_status_at' => \time(),
			] );
			$this->trackId( $state, 'malware_ids', $meta[ 'malware_record_id' ] );
		}
		$this->trackScanResult( $state, TestDataFactory::insertAfsFileScanResultTracked( $scanId, 'wp-config.php', $meta ) );

		return [
			'scenario'                    => $predictedOnly ? 'predicted_clean_only' : 'malware_direct_table',
			'target_group_key'            => 'malware',
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => true,
			'require_scan_results_table'  => true,
			'require_populated_scan_results_table' => !$predictedOnly,
		];
	}

	/** @phpstan-param FixtureState $state */
	private function seedMalwareAssessments( array &$state ) :array {
		$definition = $this->seedMalwareDirectTable( $state );
		RuntimeTestState::applyPremiumCapabilities( [ 'scan_malware_local', 'scan_malware_malai' ] );
		$definition[ 'scenario' ] = 'malware_assessments';
		RuntimeTestState::requireDbHandler( 'malware', true );
		$scanId = TestDataFactory::insertCompletedScan( 'afs' );
		$this->trackId( $state, 'scan_ids', $scanId );
		foreach ( [
			[ 'wp-load.php', 'predicted_clean', '' ],
			[ 'wp-settings.php', 'predicted_malware', '' ],
			[ 'wp-blog-header.php', 'unclassified', 'inconclusive' ],
		] as [ $path, $status, $context ] ) {
			$id = TestDataFactory::insertMalwareRecord( $path, 'browser-assessment-'.$status, [
				'malai_status' => $status,
				'malai_status_context' => $context,
				'reported_at' => \time(),
				'last_malai_status_at' => \time(),
			] );
			$this->trackId( $state, 'malware_ids', $id );
			$this->trackScanResult( $state, TestDataFactory::insertAfsFileScanResultTracked( $scanId, $path, [
				'is_mal' => 1,
				'malware_record_id' => $id,
			] ) );
		}
		return $definition;
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedFileLockerLazy( array &$state ) :array {
		RuntimeTestState::applyPremiumCapabilities( [
			'scan_file_locker',
		] );

		RuntimeTestState::controller()->opts
			->optSet( 'file_locker', [ 'wpconfig' ] )
			->store();
		RuntimeTestState::forcePersistOptions( [
			'file_locker' => [ 'wpconfig' ],
		] );
		RuntimeTestState::primeShieldNetHandshake();
		RuntimeTestState::requireDbHandler( 'file_locker', true );

		$file = new \FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\File(
			'wpconfig',
			'wp-config.php'
		);
		$this->primeFileLockerApiMock( $file );
		RuntimeTestState::controller()->comps->file_locker->canEncrypt( true );
		( new \FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Ops\CreateFileLocks( $file ) )
			->create();

		RuntimeTestState::clearFileLocks();
		$locks = RuntimeTestState::controller()->comps->file_locker->getLocks();
		$lock = \reset( $locks );
		if ( !$lock ) {
			throw new \RuntimeException( 'Unable to create a file-locker record for the fixture.' );
		}
		$this->trackId( $state, 'file_lock_ids', (int)$lock->id );
		RuntimeTestState::controller()->db_con->file_locker
			->getQueryUpdater()
			->updateCurrentHash( $lock, \sha1( 'browser-fixture-lock-diff' ) );
		// Keeps the page's File Locker analysis from reassessing the fixture's lock.
		\update_option( $this->fileLockerAnalysisStartedAtKey(), \time() );
		RuntimeTestState::clearFileLocks();

		return [
			'scenario'                    => 'file_locker_lazy',
			'target_group_key'            => 'file_locker',
			'expected_detail_shell'       => 'asset_cards',
			'expected_lazy_panel'         => true,
			'expected_interactivity'      => true,
			'require_scan_results_table'  => false,
			'require_populated_scan_results_table' => false,
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedEmptyCloakedPlugins( array &$state ) :array {
		$this->snapshotAndClearCloakedPluginState( $state );
		$this->seedUnrelatedCriticalVulnerability( $state );

		return [
			'scenario'                    => 'empty_cloaked_plugins',
			'target_group_key'            => 'hidden_plugins',
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => false,
			'require_scan_results_table'  => false,
			'require_populated_scan_results_table' => false,
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedIgnoredCloakedPlugins( array &$state ) :array {
		$this->snapshotAndClearCloakedPluginState( $state );
		$findings = [];
		foreach ( [
			$this->createCloakedPluginFixture( $state ),
			$this->createCloakedPluginFixture( $state, 'shield-browser-cloaked-fixture-two', 'Shield Browser Cloaked Fixture Two' ),
		] as $pluginFile ) {
			$identity = CloakedPluginFinding::IdentityFor( PluginType::Standard, $pluginFile );
			$findings[ $identity ] = [
				'type'          => PluginType::Standard,
				'file'          => $pluginFile,
				'cloak_reasons' => [ CloakReason::AllPlugins ],
				'detected_at'   => 1700000000,
			];
		}
		$this->storeCloakedPluginState( $findings, \array_keys( $findings ) );
		$this->seedUnrelatedCriticalVulnerability( $state );

		return [
			'scenario'                    => 'ignored_cloaked_plugins',
			'target_group_key'            => 'hidden_plugins',
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => false,
			'require_scan_results_table'  => false,
			'require_populated_scan_results_table' => false,
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 */
	private function snapshotAndClearCloakedPluginState( array &$state ) :void {
		$state[ 'raw_option_stores' ] = ( new RawOptionStoreSnapshot() )->snapshot();
		$this->storeCloakedPluginState( [], [] );
	}

	/**
	 * Ignores are saved as a plain list of identities, as sites held them before ignores had a mode, so the queue
	 * fixtures also cover carrying them over.
	 * @param array<string,array<string,mixed>> $findings
	 * @param list<string> $ignoredIdentities
	 */
	private function storeCloakedPluginState( array $findings, array $ignoredIdentities ) :void {
		$options = [
			'global_enable_plugin_features'         => 'Y',
			CloakedPluginState::OPT_KEY              => [],
			CloakedPluginState::IGNORE_OPT_KEY       => $ignoredIdentities,
			CloakedPluginState::IGNORE_MODES_OPT_KEY => [],
			CloakedPluginState::FINDINGS_OPT_KEY     => $findings,
		];
		$opts = RuntimeTestState::controller()->opts;
		foreach ( $options as $key => $value ) {
			$opts->optSet( $key, $value );
		}
		$opts->store();
		RuntimeTestState::forcePersistOptions( $options );
		$this->resetCloakedPluginFindingsCache();
	}

	/**
	 * Configuration is left out, so whatever the test site's settings, the abandoned plugins are all that's critical.
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedAbandonedPlugins( array &$state ) :array {
		$opts = RuntimeTestState::controller()->opts;
		$values = [
			'enabled_scan_apc'        => 'Y',
			'maintenance_alert_items' => \array_values( \array_diff( $opts->optDefault( 'maintenance_alert_items' ), [ 'configuration' ] ) ),
		];
		foreach ( $values as $key => $value ) {
			$opts->optSet( $key, $value );
		}
		$opts->store();
		RuntimeTestState::forcePersistOptions( $values );

		$scanId = TestDataFactory::insertCompletedScan( 'apc' );
		$this->trackId( $state, 'scan_ids', $scanId );
		foreach ( [ $this->createCloakedPluginFixture( $state ), RuntimeTestState::controller()->base_file ] as $pluginFile ) {
			$this->trackScanResult( $state, TestDataFactory::insertScanResultItemTracked( $scanId, [
				'item_id'         => $pluginFile,
				'is_abandoned'    => 1,
				'last_updated_at' => 1500000000,
			] ) );
		}

		return [
			'scenario'                    => 'abandoned_plugins',
			'target_group_key'            => 'abandoned',
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => false,
			'require_scan_results_table'  => false,
			'require_populated_scan_results_table' => false,
		];
	}

	/**
	 * Automatic IP blocking off, which Configure rates Critical, and password policies off, which it rates Important,
	 * with every kind of to-do reported and none of it ignored.
	 * @return ScenarioDefinition
	 */
	private function seedConfiguration() :array {
		$opts = RuntimeTestState::controller()->opts;
		$values = [
			'transgression_limit'       => 0,
			'enable_password_policies'  => 'N',
			'maintenance_alert_items'   => $opts->optDefault( 'maintenance_alert_items' ),
			'ignored_maintenance_items' => [],
		];
		foreach ( $values as $key => $value ) {
			$opts->optSet( $key, $value );
		}
		$opts->store();
		RuntimeTestState::forcePersistOptions( $values );

		return [
			'scenario'                    => 'configuration',
			'target_group_key'            => 'maintenance_configuration',
			'expected_detail_shell'       => 'maintenance',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => false,
			'require_scan_results_table'  => false,
			'require_populated_scan_results_table' => false,
		];
	}

	/**
	 * A plugin that's installed and not active, so Review next always has plugin housekeeping to report, with
	 * every kind of housekeeping reported and none of it ignored. Configuration is left out, so whatever the test
	 * site's settings, the lanes hold only housekeeping.
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedInactivePlugins( array &$state ) :array {
		$this->createCloakedPluginFixture( $state, 'shield-browser-inactive-fixture', 'Shield Browser Inactive Fixture' );

		$opts = RuntimeTestState::controller()->opts;
		$reported = \array_values( \array_diff( $opts->optDefault( 'maintenance_alert_items' ), [ 'configuration' ] ) );
		$opts->optSet( 'maintenance_alert_items', $reported )
			 ->optSet( 'ignored_maintenance_items', [] )
			 ->store();
		RuntimeTestState::forcePersistOptions( [
			'maintenance_alert_items'   => $reported,
			'ignored_maintenance_items' => [],
		] );

		return [
			'scenario'                    => 'inactive_plugins',
			'target_group_key'            => 'wp_plugins_inactive',
			'expected_detail_shell'       => 'maintenance',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => false,
			'require_scan_results_table'  => false,
			'require_populated_scan_results_table' => false,
		];
	}

	/**
	 * Two malware files, and three plugins with changed files: two files in one, one in each of the others. The
	 * queue, its boxes and the admin bar should all count five: each malware file, and each plugin once.
	 * @phpstan-param FixtureState $state
	 * @return ScenarioDefinition
	 */
	private function seedScanCounts( array &$state ) :array {
		RuntimeTestState::applyPremiumCapabilities( [
			'scan_file_areas',
			'scan_malware_local',
			'scan_pluginsthemes_local',
		] );
		$values = [
			'enable_core_file_integrity_scan' => 'Y',
			'file_scan_areas'                 => [ 'wp', 'plugins', 'malware_php' ],
		];
		$opts = RuntimeTestState::controller()->opts;
		foreach ( $values as $key => $value ) {
			$opts->optSet( $key, $value );
		}
		$opts->store();
		RuntimeTestState::forcePersistOptions( $values );
		RuntimeTestState::primeCacheSubDir( 'browser-fixtures-actions-queue' );

		$scanId = TestDataFactory::insertCompletedScan( 'afs' );
		$this->trackId( $state, 'scan_ids', $scanId );

		foreach ( [ 'wp-config.php', 'wp-load.php' ] as $malwarePath ) {
			$this->trackScanResult( $state, TestDataFactory::insertAfsFileScanResultTracked( $scanId, $malwarePath, [
				'is_mal' => 1,
			] ) );
		}

		foreach ( [ 'a' => [ 'one.php', 'two.php' ], 'b' => [ 'one.php' ], 'c' => [ 'one.php' ] ] as $letter => $files ) {
			$slug = 'shield-browser-counts-'.$letter;
			$pluginFile = $this->createCloakedPluginFixture( $state, $slug, 'Shield Browser Counts '.\strtoupper( $letter ) );
			foreach ( $files as $file ) {
				$this->trackScanResult( $state, TestDataFactory::insertAfsFileScanResultTracked(
					$scanId,
					$this->pluginFilePathFragment( $pluginFile, $file ),
					[
						'is_in_plugin' => 1,
						'is_missing'   => 1,
						'ptg_slug'     => $pluginFile,
					]
				) );
			}
		}

		return [
			'scenario'                    => 'scan_counts',
			'target_group_key'            => 'malware',
			'expected_detail_shell'       => 'direct_table',
			'expected_lazy_panel'         => false,
			'expected_interactivity'      => true,
			'require_scan_results_table'  => false,
			'require_populated_scan_results_table' => false,
		];
	}

	/**
	 * @phpstan-param FixtureState $state
	 */
	private function seedUnrelatedCriticalVulnerability( array &$state ) :void {
		RuntimeTestState::applyPremiumCapabilities( [ 'scan_vulnerabilities' ] );
		RuntimeTestState::controller()->opts
			->optSet( 'enable_wpvuln_scan', 'Y' )
			->store();
		RuntimeTestState::forcePersistOptions( [ 'enable_wpvuln_scan' => 'Y' ] );

		$scanId = TestDataFactory::insertCompletedScan( 'wpv' );
		$this->trackId( $state, 'scan_ids', $scanId );
		$this->trackScanResult( $state, TestDataFactory::insertScanResultItemTracked( $scanId, [
			'item_id'       => RuntimeTestState::controller()->base_file,
			'is_vulnerable' => 1,
		] ) );
	}

	/**
	 * @phpstan-param FixtureState $state
	 */
	private function createCloakedPluginFixture(
		array &$state,
		string $slug = 'shield-browser-cloaked-fixture',
		string $name = 'Shield Browser Cloaked Fixture'
	) :string {
		$directory = \wp_normalize_path( WP_PLUGIN_DIR.'/'.$slug );
		$path = $directory.'/'.$slug.'.php';
		if ( !\is_dir( $directory ) && !\wp_mkdir_p( $directory ) ) {
			throw new \RuntimeException( 'Unable to create the Cloaked Plugins fixture directory.' );
		}
		if ( \file_put_contents( $path, "<?php\n/*\nPlugin Name: $name\nVersion: 1.0.0\n*/\nadd_action('init', static function () {});\n" ) === false ) {
			throw new \RuntimeException( 'Unable to create the Cloaked Plugins fixture plugin.' );
		}
		$state[ 'cloaked_plugin_paths' ] = \array_merge( $state[ 'cloaked_plugin_paths' ] ?? [], [ $directory, $path ] );
		$this->cleanPluginsCache();

		return $slug.'/'.$slug.'.php';
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @return list<string> the paths that couldn't be removed
	 */
	private function removeCloakedPluginFixtureFiles( array $state ) :array {
		$leftoverPaths = $this->removeFixturePaths(
			\is_array( $state[ 'cloaked_plugin_paths' ] ?? null ) ? $state[ 'cloaked_plugin_paths' ] : []
		);
		$this->cleanPluginsCache();
		return $leftoverPaths;
	}

	/**
	 * Removes files and directories a fixture created, last created first, so a directory is emptied before it goes.
	 * @param list<string> $paths
	 * @return list<string> the paths that couldn't be removed
	 */
	private function removeFixturePaths( array $paths ) :array {
		$leftoverPaths = [];
		foreach ( \array_reverse( $paths ) as $path ) {
			if ( \is_file( $path ) ) {
				@\unlink( $path );
			}
			elseif ( \is_dir( $path ) ) {
				@\rmdir( $path );
			}
			if ( \file_exists( $path ) ) {
				$leftoverPaths[] = $path;
			}
		}
		return $leftoverPaths;
	}

	private function resetCloakedPluginFindingsCache() :void {
		$currentState = new \ReflectionProperty( RuntimeTestState::controller()->comps->hidden_plugins, 'currentState' );
		$currentState->setAccessible( true );
		$currentState->setValue( RuntimeTestState::controller()->comps->hidden_plugins, null );
	}

	private function cleanPluginsCache() :void {
		if ( !\function_exists( 'wp_clean_plugins_cache' ) && \defined( 'ABSPATH' ) ) {
			$pluginApi = \rtrim( \str_replace( '\\', '/', ABSPATH ), '/' ).'/wp-admin/includes/plugin.php';
			if ( \is_file( $pluginApi ) ) {
				require_once $pluginApi;
			}
		}
		if ( \function_exists( 'wp_clean_plugins_cache' ) ) {
			\wp_clean_plugins_cache( false );
		}
	}

	private function primeFileLockerApiMock( \FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\File $file ) :void {
		$paths = $file->getExistingPossiblePaths();
		$path = \reset( $paths );
		$originalContent = \is_string( $path ) ? \file_get_contents( $path ) : false;
		if ( !\is_string( $originalContent ) || $originalContent === '' ) {
			throw new \RuntimeException( 'Unable to read the FileLocker fixture source file.' );
		}

		$key = \openssl_pkey_new( [
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		] );
		$keyDetails = $key === false ? false : \openssl_pkey_get_details( $key );
		$publicKey = \is_array( $keyDetails ) ? (string)( $keyDetails[ 'key' ] ?? '' ) : '';
		if ( $publicKey === '' ) {
			throw new \RuntimeException( 'Unable to generate the FileLocker fixture public key.' );
		}

		\update_option( self::FILE_LOCKER_API_MOCK_OPTION, [
			'enabled'          => true,
			'ciphers'          => \array_values( \array_filter(
				\openssl_get_cipher_methods(),
				static fn( string $cipher ) :bool => $cipher !== 'null'
			) ),
			'key_id'           => 9001,
			'public_key'       => $publicKey,
			'original_content' => $originalContent,
		], false );
	}

	private function resetRuntimeState() :void {
		\delete_site_transient( 'update_plugins' );
		\delete_option( self::FILE_LOCKER_API_MOCK_OPTION );
		RuntimeTestState::clearFileLocks();
		RuntimeTestState::resetScanResultCountMemoization();
		$this->resetCloakedPluginFindingsCache();
	}

	private function fileLockerAnalysisStartedAtKey() :string {
		return RuntimeTestState::controller()->prefix(
			\FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\FileLockerController::ANALYSIS_STARTED_AT_OPTION
		);
	}

	/**
	 * @return FixtureState
	 */
	private function newFixtureState( string $scenario ) :array {
		return [
			'scenario'         => $scenario,
			'options_snapshot' => RuntimeTestState::snapshotOptions( self::OPTION_KEYS ),
			'scan_ids'         => [],
			'scan_result_ids'  => [],
			'result_item_ids'  => [],
			'meta_ids'         => [],
			'file_lock_ids'        => [],
			'malware_ids'          => [],
			'raw_option_stores'    => null,
			'cloaked_plugin_paths' => [],
			'core_fixture_paths'   => [],
		];
	}

	/**
	 * @param array<string,mixed> $tracked
	 * @phpstan-param FixtureState $state
	 */
	private function trackScanResult( array &$state, array $tracked ) :void {
		$this->trackId( $state, 'scan_result_ids', (int)( $tracked[ 'scan_result_id' ] ?? 0 ) );
		$this->trackId( $state, 'result_item_ids', (int)( $tracked[ 'result_item_id' ] ?? 0 ) );
		foreach ( \is_array( $tracked[ 'meta_ids' ] ?? null ) ? $tracked[ 'meta_ids' ] : [] as $metaId ) {
			$this->trackId( $state, 'meta_ids', (int)$metaId );
		}
	}

	/**
	 * @phpstan-param FixtureState $state
	 * @phpstan-param 'scan_ids'|'scan_result_ids'|'result_item_ids'|'meta_ids'|'file_lock_ids'|'malware_ids' $key
	 */
	private function trackId( array &$state, string $key, int $id ) :void {
		if ( $id > 0 ) {
			$state[ $key ][] = $id;
		}
	}

	/**
	 * @phpstan-param ScenarioDefinition $definition
	 * @return ScenarioContract
	 */
	private function verifyScenario( array $definition ) :array {
		$diagnostics = $this->runtimeProbe()->inspect();
		if ( !$diagnostics[ 'landing_has_shell' ] ) {
			throw new \RuntimeException( $this->buildScenarioFailureMessage(
				$definition[ 'scenario' ],
				'Actions Queue landing render did not expose the drill-down shell.',
				$diagnostics
			) );
		}

		$groupContext = $this->runtimeProbe()->locateGroupContext( $definition[ 'target_group_key' ] );
		if ( $groupContext === null ) {
			throw new \RuntimeException( $this->buildScenarioFailureMessage(
				$definition[ 'scenario' ],
				'Unable to locate Actions Queue group context for '.$definition[ 'target_group_key' ],
				$diagnostics
			) );
		}
		$group = $this->runtimeProbe()->inspectGroup( $groupContext );
		$expectedInteractivity = (bool)( $definition[ 'expected_interactivity' ] ?? true );
		if ( $group[ 'is_interactive' ] !== $expectedInteractivity ) {
			throw new \RuntimeException( $this->buildScenarioFailureMessage(
				$definition[ 'scenario' ],
				\sprintf(
					'Expected is_interactive=%s, got %s.',
					$expectedInteractivity ? 'true' : 'false',
					$group[ 'is_interactive' ] ? 'true' : 'false'
				),
				$diagnostics,
				$groupContext,
				$group
			) );
		}
		if ( !$expectedInteractivity ) {
			if ( $group[ 'detail_render_action' ] !== [] ) {
				throw new \RuntimeException( $this->buildScenarioFailureMessage(
					$definition[ 'scenario' ],
					'Static Actions Queue group retained a detail render action.',
					$diagnostics,
					$groupContext,
					$group
				) );
			}

			return $this->buildScenarioContract( $definition, $groupContext, [
				'detail_shell'  => $group[ 'detail_shell' ],
				'panel_target'  => '',
				'is_lazy_panel' => false,
			], false );
		}

		$detail = $this->runtimeProbe()->inspectDetail( $groupContext );
		if ( $detail[ 'detail_shell' ] !== $definition[ 'expected_detail_shell' ] ) {
			throw new \RuntimeException( $this->buildScenarioFailureMessage(
				$definition[ 'scenario' ],
				\sprintf(
					'Expected detail shell "%s", got "%s".',
					$definition[ 'expected_detail_shell' ],
					$detail[ 'detail_shell' ]
				),
				$diagnostics,
				$groupContext,
				$detail
			) );
		}
		if ( $detail[ 'detail_shell' ] === 'asset_cards' && $detail[ 'panel_target' ] === '' ) {
			throw new \RuntimeException( $this->buildScenarioFailureMessage(
				$definition[ 'scenario' ],
				'Asset-card detail did not expose a mode panel target.',
				$diagnostics,
				$groupContext,
				$detail
			) );
		}
		if ( $detail[ 'is_lazy_panel' ] !== $definition[ 'expected_lazy_panel' ] ) {
			throw new \RuntimeException( $this->buildScenarioFailureMessage(
				$definition[ 'scenario' ],
				\sprintf(
					'Expected lazy-panel=%s, got %s.',
					$definition[ 'expected_lazy_panel' ] ? 'true' : 'false',
					$detail[ 'is_lazy_panel' ] ? 'true' : 'false'
				),
				$diagnostics,
				$groupContext,
				$detail
			) );
		}
		if ( $definition[ 'require_scan_results_table' ] && !$detail[ 'has_scan_results_table' ] ) {
			throw new \RuntimeException( $this->buildScenarioFailureMessage(
				$definition[ 'scenario' ],
				'Detail did not expose the scan results table contract.',
				$diagnostics,
				$groupContext,
				$detail
			) );
		}
		if ( $definition[ 'require_populated_scan_results_table' ]
			 && (int)( $detail[ 'datatable_row_count' ] ?? 0 ) < 1 ) {
			throw new \RuntimeException( $this->buildScenarioFailureMessage(
				$definition[ 'scenario' ],
				'Detail scan results table did not return any rows.',
				$diagnostics,
				$groupContext,
				$detail
			) );
		}

		return $this->buildScenarioContract( $definition, $groupContext, $detail, true );
	}

	/**
	 * @phpstan-param ScenarioDefinition $definition
	 * @phpstan-param array{bucket_key:string,group_key:string,group_section:'active'|'healthy'} $groupContext
	 * @param array{detail_shell:string,panel_target:string,is_lazy_panel:bool} $detail
	 * @return ScenarioContract
	 */
	private function buildScenarioContract( array $definition, array $groupContext, array $detail, bool $isInteractive ) :array {
		$contract = [
			'scenario'       => $definition[ 'scenario' ],
			'bucket_key'     => $groupContext[ 'bucket_key' ],
			'group_key'      => $groupContext[ 'group_key' ],
			'group_section'  => $groupContext[ 'group_section' ],
			'detail_shell'   => $detail[ 'detail_shell' ],
			'panel_target'   => $detail[ 'panel_target' ],
			'is_lazy_panel'  => $detail[ 'is_lazy_panel' ],
			'is_interactive' => $isInteractive,
		];

		if ( \is_array( $definition[ 'context' ] ?? null ) ) {
			$contract[ 'context' ] = $definition[ 'context' ];
		}

		return $contract;
	}

	/**
	 * @param array<string,mixed> $diagnostics
	 * @param array<string,mixed> $groupContext
	 * @param array<string,mixed> $detail
	 */
	private function buildScenarioFailureMessage(
		string $scenario,
		string $summary,
		array $diagnostics,
		array $groupContext = [],
		array $detail = []
	) :string {
		$payload = [
			'scenario'    => $scenario,
			'summary'     => $summary,
			'group'       => $groupContext,
			'detail'      => $detail,
			'diagnostics' => $diagnostics,
		];

		$json = \wp_json_encode( $payload );
		return \is_string( $json )
			? $json
			: $summary;
	}

	private function runtimeProbe() :ActionsQueueRuntimeProbe {
		if ( $this->runtimeProbe === null ) {
			$this->runtimeProbe = new ActionsQueueRuntimeProbe();
		}

		return $this->runtimeProbe;
	}

	private function pluginMainPathFragment( string $pluginSlug ) :string {
		return TestDataFactory::afsFileItemIdFromPath( WP_PLUGIN_DIR.'/'.$pluginSlug );
	}

	private function pluginFilePathFragment( string $pluginSlug, string $file ) :string {
		return TestDataFactory::afsFileItemIdFromPath( WP_PLUGIN_DIR.'/'.\dirname( $pluginSlug ).'/'.$file );
	}

	private function themeFilePathFragment( string $themeSlug, string $file ) :string {
		return TestDataFactory::afsFileItemIdFromPath( \get_theme_root().'/'.$themeSlug.'/'.$file );
	}
}
