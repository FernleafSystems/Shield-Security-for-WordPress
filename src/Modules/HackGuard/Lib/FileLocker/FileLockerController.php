<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\InstantAlerts\Handlers\AlertHandlerFileLocker;
use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Crons\PluginCronsConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\FileLocker\Ops as FileLockerDB;
use FernleafSystems\Wordpress\Services\Utilities\PasswordGenerator;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Exceptions\{
	NoCipherAvailableException,
	NoFileLockPathsExistException,
	UnsupportedFileLockType
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Utility\{
	FileLockerState,
	NormalizeAbsPath
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;

/**
 * @phpstan-import-type State from FileLockerState as FileLockerStateData
 */
class FileLockerController {
	use ExecOnce;
	use PluginControllerConsumer;
	use PluginCronsConsumer;

	public const ANALYSIS_COOLDOWN = 60;
	public const CRON_DELAY = 60;

	/**
	 * Holds when the last analysis started. It's written as often as once a minute, so it's kept apart from Shield's
	 * settings: each settings save also rebuilds the rules and marks the site's status as changed.
	 */
	public const ANALYSIS_STARTED_AT_OPTION = 'filelocker_analysis_started_at';

	private ?array $locks = null;

	public function isEnabled(): bool {
		return ( \count( $this->getFilesToLock() ) > 0 )
		       && self::con()->db_con->file_locker->isReady()
		       && self::con()->comps->shieldnet->canHandshake();
	}

	protected function canRun(): bool {
		return $this->isEnabled();
	}

	protected function run() {
		add_action( 'wp_loaded', function () {

			if ( !self::con()->this_req->wp_is_cron && $this->shouldRunAnalysisNow() ) {
				\update_option( $this->analysisStartedAtKey(), Services::Request()->ts(), true );
				$this->runAnalysis();
				( new AlertHandlerFileLocker() )->captureOutstandingAlerts();
			}

			if ( wp_next_scheduled( $this->getCronHook() ) ) {
				add_action( $this->getCronHook(), fn() => $this->runLocksCreation() );
			}
		}, 1000 );

		$this->setupCronHooks();
	}

	/**
	 * @param 'original'|'current' $type
	 */
	public function createFileDownloadLink( FileLockerDB\Record $lock, string $type ) :string {
		return self::con()->plugin_urls->fileDownload( 'filelocker', [
			'type' => $type,
			'rid'  => $lock->id,
			'rand' => PasswordGenerator::Gen( 6, false, true, false ),
		] );
	}

	/**
	 * @return list<string>
	 */
	public function getFilesToLock(): array {
		$allowed = \array_column(
			self::con()->opts->optDef( 'file_locker' )[ 'value_options' ] ?? [],
			'value_key'
		);
		$selected = [];
		$stored = self::con()->opts->optGet( 'file_locker' );
		foreach ( \is_array( $stored ) ? $stored : [] as $fileKey ) {
			if ( \is_string( $fileKey ) && \in_array( $fileKey, $allowed, true ) && !\in_array( $fileKey, $selected, true ) ) {
				$selected[] = $fileKey;
			}
		}
		return $selected;
	}

	/**
	 * @return FileLockerDB\Record[]
	 */
	public function getLocks(): array {
		return $this->locks ??= ( new Ops\LoadFileLocks() )->loadLocks();
	}

	/**
	 * Every change to the locks comes through here, and the site's status counts locked files that changed.
	 */
	public function clearLocks(): void {
		$this->locks = null;
		self::con()->comps->site_query->statusChanged();
	}

	public function reconcileForConfigurationChange(): void {
		$dbh = self::con()->db_con->file_locker;
		$dbh->invalidateTableReadiness();
		self::con()->db_con->loadDbH( $dbh->getTableSchema()->slug, true );
		$this->clearLocks();
		( new Ops\CleanLockRecords() )->run();
	}

	public function reassessLocksNow(): void {
		// User-triggered file actions must refresh persisted lock status immediately.
		$this->clearLocks();
		( new Ops\AssessLocks() )->run();
		$this->clearLocks();
	}

	/**
	 * @throws \Exception
	 */
	public function handleFileDownloadRequest( int $lockID, string $type ): array {
		$lock = $this->getFileLock( $lockID );

		// Note: Download what's on the disk if nothing is changed.
		if ( $type == 'current' ) {
			$content = Services::WpFs()->getFileContent( $lock->path );
		}
		elseif ( $type == 'original' ) {
			$content = ( new Ops\ReadOriginalFileContent() )->run( $lock );
		}
		else {
			throw new \Exception( __( 'Invalid file locker type download', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: FileDownload::exec() puts it in the action response payload; never printed as HTML.
		}

		if ( empty( $content ) ) {
			throw new \Exception( __( 'File contents are empty.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: FileDownload::exec() puts it in the action response payload; never printed as HTML.
		}

		return [
			'name'    => \strtoupper( $type ).'-'.\basename( $lock->path ),
			'content' => $content,
		];
	}

	public function purge() {
		self::con()->db_con->file_locker->tableDelete();
	}

	/**
	 * @throws \Exception
	 */
	public function getFileLock( int $ID ): FileLockerDB\Record {
		$lock = $this->getLocks()[ $ID ] ?? null;
		if ( empty( $lock ) ) {
			throw new \Exception( __( 'Not a valid lock file record.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: FileDownload puts it in its response payload and ScansFileLockerDiff passes it on as an AJAX ActionException; ScansFileLockerAction ignores it.
		}
		return $lock;
	}

	private function runAnalysis() {
		$abspathChanged = !( new NormalizeAbsPath() )->areSame( $this->getState()[ 'abspath' ], ABSPATH );

		if ( $abspathChanged || !Services::Encrypt()->isSupportedOpenSslDataEncryption() ) {
			self::con()->opts->optSet( 'file_locker', [] );
			$this->setState( [] );
			$this->purge();
		}
		else {
			// 1. Look for any changes in config: has a lock type been removed?
			( new Ops\CleanLockRecords() )->run();

			// 2. Assess existing locks for file modifications.
			( new Ops\AssessLocks() )->run();

			// 3. Create any outstanding locks.
			$this->scheduleLocksCreationIfNeeded();
		}
	}

	public function scheduleLocksCreationIfNeeded() :void {
		if ( is_main_network()
			 && !wp_next_scheduled( $this->getCronHook() )
			 && !Services::WpGeneral()->isCron()
			 && !empty( ( new Ops\GetFileLocksToCreate() )->run() )
		) {
			wp_schedule_single_event( Services::Request()->ts() + self::CRON_DELAY, $this->getCronHook() );
		}
	}

	private function getCronHook(): string {
		return self::con()->prefix( 'create_file_locks' );
	}

	private function shouldRunAnalysisNow(): bool {
		return Services::Request()->ts() - (int)\get_option( $this->analysisStartedAtKey(), 0 )
		       >= self::ANALYSIS_COOLDOWN;
	}

	private function analysisStartedAtKey(): string {
		return self::con()->prefix( self::ANALYSIS_STARTED_AT_OPTION );
	}

	protected function createLocksForType( string $type ) :void {
		if ( !$this->canEncrypt() ) {
			throw new NoCipherAvailableException();
		}

		( new Ops\CreateFileLocks( ( new Ops\BuildFileFromFileKey() )->build( $type ) ) )
			->create();
	}

	/**
	 * There's at least 60 seconds between each attempt to create a file lock.
	 * This ensures our API isn't bombarded by sites that, for some reason, fail to store the lock in the DB.
	 */
	private function runLocksCreation() {
		$now = Services::Request()->ts();
		$filesToLock = ( new Ops\GetFileLocksToCreate() )->run();

		$state = $this->getState();
		if ( !empty( $filesToLock )
		     && $now - $state[ 'last_locks_created_at' ] >= self::CRON_DELAY
		     && $now - $state[ 'last_locks_created_failed_at' ] >= self::CRON_DELAY
		) {
			foreach ( $filesToLock as $type ) {
				try {
					$this->createLocksForType( $type );
					$state[ 'last_locks_created_at' ] = $now;
					$state[ 'last_error' ] = '';
				}
				catch ( NoFileLockPathsExistException|UnsupportedFileLockType $e ) {
					// Remove selections that cannot produce a file lock on this site.
					self::con()->opts->optSet( 'file_locker', \array_diff( $this->getFilesToLock(), [ $type ] ) );
					ErrorLog::write( $e->getMessage() );
				}
				catch ( \Exception $e ) {
					$state[ 'last_error' ] = $e->getMessage();
					$state[ 'last_locks_created_failed_at' ] = $now;
					ErrorLog::write( $e->getMessage() );
					break;
				}
			}

			$state[ 'abspath' ] = ABSPATH;
			$this->setState( $state );
		}
	}

	/**
	 * @return FileLockerStateData
	 */
	public function getState(): array {
		return ( new FileLockerState() )->build( self::con()->opts->optGet( 'filelocker_state' ) );
	}

	protected function setState( array $state ) {
		self::con()->opts->optSet(
			'filelocker_state',
			( new FileLockerState() )->prepareForStorage( $state )
		)->store();
	}

	/**
	 * Ensure this is run on a cron, so that we're not running cipher tests on every page load.
	 */
	public function canEncrypt( bool $forceCheck = false ): bool {
		$state = $this->getState();

		if ( $forceCheck || Services::Request()->carbon()->subDay()->timestamp > $state[ 'cipher_last_checked_at' ] ) {

			$state[ 'cipher_last_checked_at' ] = Services::Request()->ts();
			$this->setState( $state );

			$state[ 'cipher' ] = ( new Ops\GetAvailableCiphers() )->firstFull();
			$this->setState( $state );
		}

		return !empty( $state[ 'cipher' ] );
	}

	/**
	 * Whether the last cipher check found none, without checking again, so it's safe to ask while rendering a
	 * page. Before any check has run there's nothing to report.
	 */
	public function lastCipherCheckFoundNone(): bool {
		$state = $this->getState();
		return $state[ 'cipher_last_checked_at' ] > 0 && empty( $state[ 'cipher' ] );
	}

	public function runDailyCron() {
		( new Ops\UpgradeLocks() )->run();
	}
}
