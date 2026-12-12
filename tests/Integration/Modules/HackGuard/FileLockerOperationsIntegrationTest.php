<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\HackGuard;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\BuildOptionsForDisplay;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\OptsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\FileLocker\Ops as FileLockerDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\{
	File,
	FileLockerController
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Ops\Accept;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Ops\CleanLockRecords;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Ops\GetPendingFileLockDisplays;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Ops\LoadFileLocks;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Ops\{
	BuildFileFromFileKey,
	GetFileLockCandidateDisplays,
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Utility\FileLockKeyApplicability;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\RuntimeTestState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

class FileLockerOperationsIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionSnapshot = [];
	private array $tempPaths = [];

	public function set_up() {
		parent::set_up();
		$this->optionSnapshot = $this->snapshotSelectedOptions( [ 'file_locker', 'filelocker_state', 'snapi_data' ] );
		$this->enablePremiumCapabilities( [ 'scan_file_locker' ] );
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->optionSnapshot );
		if ( static::con() !== null ) {
			\wp_clear_scheduled_hook( static::con()->prefix( 'create_file_locks' ) );
			static::con()->comps->file_locker->clearLocks();
		}
		foreach ( $this->tempPaths as $path ) {
			if ( \is_string( $path ) && $path !== '' && \file_exists( $path ) ) {
				@\unlink( $path );
			}
		}
		parent::tear_down();
	}

	public function test_clean_lock_records_deletes_rows_for_unselected_lock_types() :void {
		global $wpdb;
		$con = $this->requireController();
		$handler = $this->prepareFileLockerRuntime( [ 'wpconfig' ] );

		TestDataFactory::insertFileLockRecord( 'wpconfig', ABSPATH.'wp-config.php' );
		TestDataFactory::insertFileLockRecord( 'root_index', ABSPATH.'index.php' );
		$con->comps->file_locker->clearLocks();
		$this->assertSame( 2, (int)$wpdb->get_var( "SELECT COUNT(*) FROM {$handler->getTable()}" ) );

		( new CleanLockRecords() )->run();

		$reloadedHandler = $this->requireTransactionScopedDb( 'file_locker' );
		$this->assertSame(
			[ 'wpconfig' ],
			$wpdb->get_col( "SELECT type FROM {$reloadedHandler->getTable()} ORDER BY id ASC" )
		);
	}

	#[\PHPUnit\Framework\Attributes\Group( 'database-transaction-exception' )]
	public function test_purge_deletes_existing_file_lock_rows() :void {
		global $wpdb;
		$con = $this->requireController();
		$table = $con->db_con->file_locker->getTable();
		$this->runWithPersistentDatabaseMutation(
			function () use ( $wpdb, $con, $table ) :void {
				$handler = $this->prepareFileLockerRuntime( [ 'wpconfig' ] );
				TestDataFactory::insertFileLockRecord( 'wpconfig', ABSPATH.'wp-config.php' );
				$this->assertSame( 1, (int)$wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );

				$handler::GetTableReadyCache()->setReady( $handler->getTableSchema() );
				$this->assertTrue( $handler::GetTableReadyCache()->isReady( $handler->getTableSchema() ) );
				$queries = $this->captureFileLockerPurgeQueries(
					static function () use ( $con ) :void {
						$con->comps->file_locker->purge();
					},
					$table
				);
				$this->assertOnlyExactFileLockerTruncates( $queries, $table );

				$this->assertFalse( $handler::GetTableReadyCache()->isReady( $handler->getTableSchema() ) );
				$reloadedHandler = RuntimeTestState::requireDbHandler( 'file_locker', true );
				$this->assertTrue( $reloadedHandler->tableExists() );
				$this->assertSame( 0, (int)$wpdb->get_var( "SELECT COUNT(*) FROM {$reloadedHandler->getTable()}" ) );
			},
			function () use ( $con ) :void {
				$this->recreateCanonicalFileLockerTable();
				$this->restoreSelectedOptions( $this->optionSnapshot );
				$con->db_con->reset();
				$con->comps->file_locker->clearLocks();
			}
		);
	}

	public function test_run_analysis_keeps_file_locker_when_stored_abspath_has_dot_segment() :void {
		$con = $this->requireController();
		$this->requireFileLockerAnalysisRuntime();
		$this->prepareFileLockerRuntime( [ 'wpconfig', 'root_index' ] );

		$state = $con->comps->file_locker->getState();
		$state[ 'abspath' ] = $this->abspathWithDotSegment();
		$con->opts->optSet( 'filelocker_state', $state )->store();

		$this->runFileLockerAnalysis();

		$this->assertSame( [ 'wpconfig', 'root_index' ], $con->opts->optGet( 'file_locker' ) );
	}

	#[\PHPUnit\Framework\Attributes\Group( 'database-transaction-exception' )]
	public function test_run_analysis_clears_file_locker_when_stored_abspath_is_genuinely_different() :void {
		$con = $this->requireController();
		$this->requireFileLockerAnalysisRuntime();
		$missingAbsPath = $this->missingDifferentAbsPath();
		$this->assertFalse( \realpath( $missingAbsPath ) );
		$table = $con->db_con->file_locker->getTable();
		$this->runWithPersistentDatabaseMutation(
			function () use ( $con, $missingAbsPath, $table ) :void {
				$this->prepareFileLockerRuntime( [ 'wpconfig', 'root_index' ] );
				$state = $con->comps->file_locker->getState();
				$state[ 'abspath' ] = $missingAbsPath;
				$con->opts->optSet( 'filelocker_state', $state )->store();

				$queries = $this->captureFileLockerPurgeQueries(
					function () :void {
						$this->runFileLockerAnalysis();
					},
					$table
				);
				$this->assertOnlyExactFileLockerTruncates( $queries, $table );
				$this->assertSame( [], $con->opts->optGet( 'file_locker' ) );
				RuntimeTestState::requireDbHandler( 'file_locker', true );
			},
			function () use ( $con ) :void {
				$this->recreateCanonicalFileLockerTable();
				$this->restoreSelectedOptions( $this->optionSnapshot );
				$con->db_con->reset();
				$con->comps->file_locker->clearLocks();
			}
		);
	}

	public function test_run_analysis_handles_non_string_stored_abspath_without_disabling_file_locker() :void {
		$con = $this->requireController();
		$this->requireFileLockerAnalysisRuntime();
		$this->prepareFileLockerRuntime( [ 'wpconfig', 'root_index' ] );

		$state = $con->comps->file_locker->getState();
		$state[ 'abspath' ] = false;
		$con->opts->optSet( 'filelocker_state', $state )->store();

		$this->runFileLockerAnalysis();

		$this->assertSame( [ 'wpconfig', 'root_index' ], $con->opts->optGet( 'file_locker' ) );
	}

	public function test_reassess_locks_now_clears_stale_problem_state_without_touching_cooldown() :void {
		$con = $this->requireController();
		$handler = $this->prepareFileLockerRuntime( [ 'wpconfig' ] );

		$tempPath = \tempnam( \sys_get_temp_dir(), 'shield-file-locker-' );
		$this->assertIsString( $tempPath );
		$this->tempPaths[] = $tempPath;
		$this->assertTrue( Services::WpFs()->putFileContent( $tempPath, 'original-file-content' ) );

		$record = $handler->getRecord();
		$record->type = 'wpconfig';
		$record->path = $tempPath;
		$record->hash_original = \sha1( 'original-file-content' );
		$record->hash_current = \sha1( 'stale-different-content' );
		$record->public_key_id = 1;
		$record->cipher = 'aes-256-cbc';
		$record->content = 'encrypted-content-wpconfig';
		$record->detected_at = \time() - 60;
		$handler->getQueryInserter()->insert( $record );

		global $wpdb;
		$recordId = (int)$wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
		$this->assertGreaterThan( 0, $recordId );

		\update_option( $this->analysisStartedAtKey(), 123456 );
		$con->comps->file_locker->clearLocks();

		$this->assertCount( 1, ( new LoadFileLocks() )->withProblems() );

		$con->comps->file_locker->reassessLocksNow();

		/** @var object $updated */
		$updated = $handler->getQuerySelector()->byId( $recordId );
		$this->assertSame( 0, (int)$updated->detected_at );
		$this->assertSame( '', (string)$updated->hash_current );
		$this->assertCount( 0, ( new LoadFileLocks() )->withProblems() );
		$this->assertSame( 123456, (int)\get_option( $this->analysisStartedAtKey() ) );
	}

	public function test_get_pending_file_lock_displays_returns_only_outstanding_selected_files() :void {
		$this->prepareFileLockerRuntime( [ 'wpconfig', 'root_index' ] );

		TestDataFactory::insertFileLockRecord( 'wpconfig', ABSPATH.'wp-config.php' );
		static::con()->comps->file_locker->clearLocks();

		$pendingDisplays = ( new GetPendingFileLockDisplays() )->run();

		$this->assertCount( 1, $pendingDisplays );
		$this->assertSame( 'root_index', $pendingDisplays[ 0 ][ 'file_key' ] );
		$this->assertSame( 'index.php', $pendingDisplays[ 0 ][ 'title' ] );
		$this->assertSame( \wp_normalize_path( $pendingDisplays[ 0 ][ 'path' ] ), $pendingDisplays[ 0 ][ 'path' ] );
		$this->assertTrue( Services::WpFs()->isAccessibleFile( $pendingDisplays[ 0 ][ 'path' ] ) );
	}

	public function test_file_lock_candidate_displays_follow_supported_order_and_applicability() :void {
		$displays = ( new GetFileLockCandidateDisplays( new FileLockKeyApplicability(
			false,
			\array_values( \array_diff( BuildFileFromFileKey::SUPPORTED_FILE_KEYS, [ 'theme_functions' ] ) )
		) ) )->run();
		$fileKeys = \array_column( $displays, 'file_key' );

		$this->assertNotEmpty( $fileKeys );
		$this->assertSame(
			\array_values( \array_intersect( BuildFileFromFileKey::SUPPORTED_FILE_KEYS, $fileKeys ) ),
			$fileKeys
		);
		$this->assertNotContains( 'theme_functions', $fileKeys );
		$this->assertNotContains( 'root_webconfig', $fileKeys );
		foreach ( $displays as $display ) {
			$this->assertNotSame( '', $display[ 'title' ] );
			$this->assertSame( \wp_normalize_path( $display[ 'path' ] ), $display[ 'path' ] );
		}
	}

	public function test_configure_and_actions_queue_offer_root_htaccess_only_while_it_exists() :void {
		$this->withRootHtaccess( false, function () :void {
			$this->prepareFileLockerRuntime( [ 'root_index' ] );
			$this->assertNull( ( new GetFileLockCandidateDisplays() )->forFileKey( 'root_htaccess' ) );
			$choice = $this->configureFileLockerChoices()[ 'root_htaccess' ];
			$this->assertFalse( $choice[ 'is_available' ] );
			// It's this site, not the plan, so there's no hover title saying the plan lacks it.
			$this->assertSame( '', $choice[ 'unavailable_title' ] );
		} );

		$this->withRootHtaccess( true, function () :void {
			$this->prepareFileLockerRuntime( [ 'root_index' ] );
			$this->assertNotNull( ( new GetFileLockCandidateDisplays() )->forFileKey( 'root_htaccess' ) );
			$this->assertTrue( $this->configureFileLockerChoices()[ 'root_htaccess' ][ 'is_available' ] );
		} );
	}

	public function test_a_selected_file_that_goes_missing_stays_selected_through_saves() :void {
		$this->withRootHtaccess( false, function () :void {
			$con = $this->requireController();
			// Saving any File Locker change, e.g. enabling another file from the actions queue, mustn't drop it
			// or the locked copy needed to review or restore it.
			$this->prepareFileLockerRuntime( [ 'root_htaccess', 'root_index' ] );
			$lockId = TestDataFactory::insertFileLockRecord( 'root_htaccess', ABSPATH.'.htaccess', 1 );
			$con->comps->file_locker->clearLocks();
			$con->opts->optSet( 'file_locker', [ 'root_htaccess', 'root_index', 'wpconfig' ] )->store();
			$con->comps->file_locker->clearLocks();

			$this->assertContains( 'root_htaccess', $con->comps->file_locker->getFilesToLock() );
			$this->assertSame( $lockId, (int)$con->comps->file_locker->getFileLock( $lockId )->id );
			// It stays tickable in Configure, so saving that form keeps it too.
			$this->assertTrue( $this->configureFileLockerChoices()[ 'root_htaccess' ][ 'is_available' ] );
		} );
	}

	public function test_accepting_a_deleted_file_stops_locking_it() :void {
		$this->withRootHtaccess( false, function () :void {
			$con = $this->requireController();
			$this->prepareFileLockerRuntime( [ 'root_htaccess', 'root_index' ] );
			$lockId = TestDataFactory::insertFileLockRecord( 'root_htaccess', ABSPATH.'.htaccess', 1 );
			$con->comps->file_locker->clearLocks();

			$lock = $con->comps->file_locker->getFileLock( $lockId );
			// Keeping changed contents was not what was confirmed for a file that's gone.
			$this->assertTrue( $this->isRefused( fn() => ( new Accept() )->run( $lock ) ) );
			$this->assertContains( 'root_htaccess', $con->comps->file_locker->getFilesToLock() );

			$this->assertTrue( ( new Accept() )->acceptRemoval( $lock ) );

			$this->assertSame( [ 'root_index' ], $con->comps->file_locker->getFilesToLock() );
			$this->assertSame( [], \array_filter(
				$con->comps->file_locker->getLocks(),
				fn( $lock ) :bool => $lock->type === 'root_htaccess'
			) );
		} );
	}

	public function test_accepting_removal_is_refused_once_the_file_is_back() :void {
		$this->withRootHtaccess( true, function () :void {
			$con = $this->requireController();
			$this->prepareFileLockerRuntime( [ 'root_htaccess', 'root_index' ] );
			$lockId = TestDataFactory::insertFileLockRecord( 'root_htaccess', ABSPATH.'.htaccess', 1 );
			$con->comps->file_locker->clearLocks();

			$lock = $con->comps->file_locker->getFileLock( $lockId );
			$this->assertTrue( $this->isRefused( fn() => ( new Accept() )->acceptRemoval( $lock ) ) );
			$this->assertContains( 'root_htaccess', $con->comps->file_locker->getFilesToLock() );
		} );
	}

	public function test_sync_profile_choices_are_not_limited_by_this_sites_files() :void {
		$this->withRootHtaccess( false, function () :void {
			// .htaccess isn't in the profile and is missing here, yet the profile can still add it for other sites.
			$profileOption = $this->fileLockerDisplayOption(
				( new BuildOptionsForDisplay( [ 'file_locker' ], [] ) )->setValues( [ 'file_locker' => [ 'root_index' ] ] )
			);

			$this->assertTrue( $profileOption[ 'value_options' ][ 'root_htaccess' ][ 'is_available' ] );
		} );
	}

	/**
	 * Whether $action refuses by throwing. Kept apart from assertions, whose own failures are exceptions too.
	 */
	private function isRefused( callable $action ) :bool {
		try {
			$action();
		}
		catch ( \Exception $e ) {
			return true;
		}
		return false;
	}

	/**
	 * @return array<string,array{name:string,is_available:bool,unavailable_title:string}>
	 */
	private function configureFileLockerChoices() :array {
		return $this->fileLockerDisplayOption( new BuildOptionsForDisplay( [ 'file_locker' ], [] ) )[ 'value_options' ];
	}

	private function fileLockerDisplayOption( BuildOptionsForDisplay $builder ) :array {
		foreach ( $builder->standard() as $section ) {
			foreach ( $section[ 'options' ] as $option ) {
				if ( $option[ 'key' ] === 'file_locker' ) {
					return $option;
				}
			}
		}
		$this->fail( 'file_locker option was not built for display.' );
	}

	/**
	 * Runs $test with the root .htaccess present or absent, then puts back whatever was there.
	 */
	private function withRootHtaccess( bool $exists, callable $test ) :void {
		$htaccess = ABSPATH.'.htaccess';
		$original = \is_file( $htaccess ) ? \file_get_contents( $htaccess ) : null;

		try {
			if ( $exists ) {
				\file_put_contents( $htaccess, "# test\n" );
			}
			elseif ( \is_file( $htaccess ) ) {
				\unlink( $htaccess );
			}
			$test();
		}
		finally {
			if ( $original !== null ) {
				\file_put_contents( $htaccess, $original );
			}
			elseif ( \is_file( $htaccess ) ) {
				\unlink( $htaccess );
			}
		}
	}

	public function test_existing_possible_paths_start_with_a_file_found_above_its_directory() :void {
		$parentDir = \wp_normalize_path( \sys_get_temp_dir().'/shield-file-locker-parent-'.\uniqid() );
		$childDir = $parentDir.'/site';
		\wp_mkdir_p( $childDir );
		$parentFile = $parentDir.'/shield-probe.php';
		\file_put_contents( $parentFile, '<?php' );

		try {
			// Searched as wp-config.php is: this directory and the one above it.
			$file = new File( 'wpconfig', 'shield-probe.php', $childDir );
			$file->max_levels = 2;
			$file->max_paths = 1;
			$found = \array_map( '\realpath', $file->getExistingPossiblePaths() );
			$expected = \realpath( $parentFile );
		}
		finally {
			@\unlink( $parentFile );
			@\rmdir( $childDir );
			@\rmdir( $parentDir );
		}

		$this->assertSame( [ $expected ], $found );
	}

	public function test_real_hooks_ignore_malformed_stored_selections_and_process_valid_siblings() :void {
		$this->requireFileLockerAnalysisRuntime();
		$con = $this->requireController();
		$this->prepareFileLockerRuntime( [ 'wpconfig', 'root_index' ] );
		$state = $con->comps->file_locker->getState();
		$state[ 'abspath' ] = ABSPATH;
		$state[ 'last_locks_created_at' ] = 0;
		$state[ 'last_locks_created_failed_at' ] = 0;
		$con->opts->optSet( 'filelocker_state', $state )->store();
		\delete_option( $this->analysisStartedAtKey() );
		$this->replaceStoredFileLockerSelections( [
			'wpconfig',
			1,
			1.5,
			true,
			[ 'root_index' ],
			(object)[ 'key' => 'root_index' ],
			null,
			'',
			'unknown_file',
			'root_index',
			'wpconfig',
		] );
		$hook = $con->prefix( 'create_file_locks' );
		$hookSnapshot = $this->snapshotHooks( [ 'wp_loaded', $hook ] );
		\wp_clear_scheduled_hook( $hook );
		$probe = new FileLockerControllerIntegrationProbe();

		try {
			$probe->execute();
			global $wp_filter;
			$this->assertArrayHasKey( 1000, $wp_filter[ 'wp_loaded' ]->callbacks ?? [] );

			\do_action( 'wp_loaded' );

			$this->assertSame( Services::Request()->ts(), (int)\get_option( $this->analysisStartedAtKey() ) );
			$this->assertNotFalse( \wp_next_scheduled( $hook ) );

			\do_action( $hook );

			$this->assertSame( [ 'wpconfig', 'root_index' ], $probe->getFilesToLock() );
			$this->assertSame( [ 'wpconfig', 'root_index' ], $probe->attemptedTypes );
		}
		finally {
			\wp_clear_scheduled_hook( $hook );
			$this->restoreHooks( $hookSnapshot );
		}
	}

	public function test_page_request_analysis_records_its_start_without_saving_settings() :void {
		$this->requireFileLockerAnalysisRuntime();
		$con = $this->requireController();
		$handler = $this->prepareFileLockerRuntime( [ 'root_index' ] );

		// A lock that matches the file on disk, so the analysis has nothing to change or create.
		$record = $handler->getRecord();
		$record->type = 'root_index';
		$record->path = ABSPATH.'index.php';
		$record->hash_original = (string)\sha1_file( ABSPATH.'index.php' );
		$record->hash_current = '';
		$record->public_key_id = 1;
		$record->cipher = 'aes-256-cbc';
		$record->content = 'encrypted-content-root_index';
		$handler->getQueryInserter()->insert( $record );
		$con->comps->file_locker->clearLocks();
		\delete_option( $this->analysisStartedAtKey() );

		$settingsSaves = 0;
		$countSettingsSave = static function () use ( &$settingsSaves ) :void {
			$settingsSaves++;
		};
		$settingsKey = $con->prefix( 'opts_all', '_' );
		$hookSnapshot = $this->snapshotHooks( [ 'wp_loaded' ] );
		\add_action( 'update_option_'.$settingsKey, $countSettingsSave );
		$probe = new FileLockerControllerIntegrationProbe();

		try {
			$probe->execute();
			\do_action( 'wp_loaded' );

			$this->assertSame( Services::Request()->ts(), (int)\get_option( $this->analysisStartedAtKey() ) );
			$this->assertSame( 0, $settingsSaves );

			// It runs again only once a full minute has passed since it last started.
			$notYet = Services::Request()->ts() - FileLockerController::ANALYSIS_COOLDOWN + 1;
			\update_option( $this->analysisStartedAtKey(), $notYet );
			\do_action( 'wp_loaded' );
			$this->assertSame( $notYet, (int)\get_option( $this->analysisStartedAtKey() ) );

			\update_option( $this->analysisStartedAtKey(), Services::Request()->ts() - FileLockerController::ANALYSIS_COOLDOWN );
			\do_action( 'wp_loaded' );
			$this->assertSame( Services::Request()->ts(), (int)\get_option( $this->analysisStartedAtKey() ) );
		}
		finally {
			\remove_action( 'update_option_'.$settingsKey, $countSettingsSave );
			$this->restoreHooks( $hookSnapshot );
		}
	}

	#[\PHPUnit\Framework\Attributes\Group( 'database-transaction-exception' )]
	public function test_invalid_only_stored_selections_register_no_analysis_or_lock_work() :void {
		$con = $this->requireController();
		$this->runWithPersistentDatabaseMutation(
			function () use ( $con ) :void {
				$this->prepareFileLockerRuntime( [ 'wpconfig' ] );
				$this->replaceStoredFileLockerSelections( [
					1,
					true,
					[ 'wpconfig' ],
					(object)[ 'key' => 'wpconfig' ],
					null,
					'',
					'unknown_file',
				] );
				$hook = $con->prefix( 'create_file_locks' );
				$hookSnapshot = $this->snapshotHooks( [ 'wp_loaded', $hook ] );
				\wp_clear_scheduled_hook( $hook );
				$probe = new FileLockerControllerIntegrationProbe();

				try {
					$probe->execute();
					global $wp_filter;
					$this->assertArrayNotHasKey( 1000, $wp_filter[ 'wp_loaded' ]->callbacks ?? [] );
					$this->assertFalse( \wp_next_scheduled( $hook ) );
					$this->assertSame( [], $probe->getFilesToLock() );
					$this->assertSame( [], $probe->attemptedTypes );
				}
				finally {
					\wp_clear_scheduled_hook( $hook );
					$this->restoreHooks( $hookSnapshot );
				}
			},
			function () use ( $con ) :void {
				$this->recreateCanonicalFileLockerTable();
				$this->restoreSelectedOptions( $this->optionSnapshot );
				$con->db_con->reset();
				$con->comps->file_locker->clearLocks();
			}
		);
	}

	/**
	 * Optional file-locker storage is only ready after the feature is enabled
	 * and ShieldNet-backed runtime prerequisites are in place.
	 */
	private function prepareFileLockerRuntime( array $lockTypes ) :FileLockerDB\Handler {
		$con = $this->requireController();
		RuntimeTestState::primeShieldNetHandshake();
		$con->opts->optSet( 'file_locker', $lockTypes )->store();

		$handler = $this->requireTransactionScopedDb( 'file_locker' );
		$con->comps->file_locker->clearLocks();

		return $handler;
	}

	private function recreateCanonicalFileLockerTable() :void {
		global $wpdb;

		$handler = $this->requireController()->db_con->file_locker;
		$table = $handler->getTable();
		$wpdb->last_error = '';
		if ( $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ) === false || $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Failed to drop the File Locker table: '.$wpdb->last_error );
		}
		$wpdb->last_error = '';
		if ( $wpdb->query( $handler->getTableSchema()->buildCreate() ) === false || $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Failed to recreate the canonical File Locker table: '.$wpdb->last_error );
		}
		Services::WpDb()->clearResultShowTables();
		if ( !Services::WpDb()->tableExists( $table ) || (int)$wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ) !== 0 ) {
			throw new \RuntimeException( 'The canonical empty File Locker table was not restored.' );
		}
	}

	private function requireFileLockerAnalysisRuntime() :void {
		$con = $this->requireController();
		if ( \version_compare( $con->cfg->version(), '19.0.7', '<=' ) ) {
			$this->markTestSkipped( 'File Locker analysis path is disabled for this version.' );
		}

		if ( !Services::Encrypt()->isSupportedOpenSslDataEncryption() ) {
			$this->markTestSkipped( 'OpenSSL data encryption is unavailable.' );
		}
	}

	private function analysisStartedAtKey() :string {
		return $this->requireController()->prefix( FileLockerController::ANALYSIS_STARTED_AT_OPTION );
	}

	private function runFileLockerAnalysis() :void {
		$method = new \ReflectionMethod( $this->requireController()->comps->file_locker, 'runAnalysis' );
		$method->setAccessible( true );
		$method->invoke( $this->requireController()->comps->file_locker );
	}

	/**
	 * Preserve and capture the production fallback which empties the real table
	 * when its initial DROP targets only the WordPress test temporary table.
	 *
	 * @return string[]
	 */
	private function captureFileLockerPurgeQueries( callable $operation, string $table ) :array {
		$queries = [];
		$filter = static function ( string $query ) use ( &$queries, $table ) :string {
			$queries[] = $query;
			$dropPattern = '/^\s*DROP\s+TABLE\s+IF\s+EXISTS\s+`'.\preg_quote( $table, '/' ).'`\s*;?\s*$/i';
			return \preg_match( $dropPattern, $query ) === 1
				? (string)\preg_replace( '/\bDROP\s+TABLE\b/i', 'DROP TEMPORARY TABLE', $query, 1 )
				: $query;
		};

		\add_filter( 'query', $filter, \PHP_INT_MAX );
		try {
			$operation();
		}
		finally {
			\remove_filter( 'query', $filter, \PHP_INT_MAX );
		}

		return $queries;
	}

	/**
	 * @param string[] $queries
	 */
	private function assertOnlyExactFileLockerTruncates( array $queries, string $table ) :void {
		$allTruncates = \array_values( \array_filter(
			$queries,
			static fn( string $query ) :bool => \preg_match( '/^\s*TRUNCATE\s+TABLE\b/i', $query ) === 1
		) );
		$exactTruncates = \array_values( \array_filter(
			$queries,
			static fn( string $query ) :bool => \preg_match(
				'/^\s*TRUNCATE\s+TABLE\s+`'.\preg_quote( $table, '/' ).'`\s*;?\s*$/i',
				$query
			) === 1
		) );
		$this->assertNotEmpty( $exactTruncates, 'The production purge must issue a bounded File Locker truncate.' );
		$this->assertCount(
			\count( $allTruncates ),
			$exactTruncates,
			'The production operation must not truncate any table other than File Locker.'
		);
	}

	private function replaceStoredFileLockerSelections( array $selections ) :void {
		$con = $this->requireController();
		$optionName = $con->prefix( 'opts_all', '_' );
		$all = Services::WpGeneral()->getOption( $optionName );
		$this->assertIsArray( $all );
		$all[ 'values' ][ OptsHandler::TYPE_FREE ][ 'file_locker' ] = $selections;
		$all[ 'values' ][ OptsHandler::TYPE_PRO ][ 'file_locker' ] = $selections;
		Services::WpGeneral()->updateOption( $optionName, $all );
		$con->opts = new OptsHandler();
	}

	private function snapshotHooks( array $hookNames ) :array {
		global $wp_filter;
		$snapshot = [];
		foreach ( $hookNames as $hookName ) {
			$snapshot[ $hookName ] = $wp_filter[ $hookName ] ?? null;
			unset( $wp_filter[ $hookName ] );
		}
		return $snapshot;
	}

	private function restoreHooks( array $snapshot ) :void {
		global $wp_filter;
		foreach ( $snapshot as $hookName => $hook ) {
			if ( $hook === null ) {
				unset( $wp_filter[ $hookName ] );
			}
			else {
				$wp_filter[ $hookName ] = $hook;
			}
		}
	}

	private function abspathWithDotSegment() :string {
		$current = \untrailingslashit( \wp_normalize_path( ABSPATH ) );
		$variant = \trailingslashit( \dirname( $current ).'/./'.\basename( $current ) );

		$currentRealPath = \realpath( ABSPATH );
		$variantRealPath = \realpath( $variant );
		if ( !\is_string( $currentRealPath )
			 || !\is_string( $variantRealPath )
			 || \wp_normalize_path( $currentRealPath ) !== \wp_normalize_path( $variantRealPath )
		) {
			$this->markTestSkipped( 'Test ABSPATH cannot be represented with a matching dot-segment variant.' );
		}

		return $variant;
	}

	private function missingDifferentAbsPath() :string {
		return \trailingslashit( \wp_normalize_path(
			\sys_get_temp_dir().'/shield-missing-abspath-'.\uniqid()
		) );
	}
}

class FileLockerControllerIntegrationProbe extends FileLockerController {

	/**
	 * @var list<string>
	 */
	public array $attemptedTypes = [];

	protected function createLocksForType( string $type ) :void {
		$this->attemptedTypes[] = $type;
	}
}
