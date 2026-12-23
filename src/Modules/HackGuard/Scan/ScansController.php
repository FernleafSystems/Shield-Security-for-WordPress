<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Crons\PluginCronsConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Crons\StandardCron;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Scans\Ops\Record as ScansRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Exceptions\{
	ScanCreateException,
	ScanExistsException
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\{
	Lib\Utility\CleanOutOldGuardFiles,
	Scan\Queue\QueueMaintenance,
	Scan\Queue\ProcessQueueWpcli,
	Scan\Results\Update
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Malware\NoiseRules;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Processing\{
	FileScanOptimiser,
	MalaiEarlyRecheck,
	ReportToMalai,
	RetrieveMalwareMalaiStatus
};
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;

class ScansController {
	public const HOOK_POST_SCAN = 'post_scan';
	public const HOOK_POST_SCAN_MALAI = 'post_scan_malai';
	public const HOOK_FIRST_SCAN = 'first_scan';
	public const HOOK_SCAN_RESULT_NOTIFICATION_READINESS_OPENED = 'shield/scan_result_notification_readiness_opened';

	use ExecOnce;
	use PluginControllerConsumer;
	use StandardCron;
	use PluginCronsConsumer;

	private array $scanCons = [];

	private ?Results\Counts $scanResultsStatus = null;

	/**
	 * Testing whether the site can connect to itself is an HTTP request that can wait out a timeout, so it's made
	 * at most once a request.
	 * @var string[]|null
	 */
	private ?array $reasonsScansCantExecute = null;

	protected function canRun() :bool {
		return self::con()->db_con->scan_results->isReady() && self::con()->db_con->scan_items->isReady();
	}

	protected function run() {
		foreach ( $this->getAllScanCons() as $scanCon ) {
			$scanCon->execute();
		}
		$this->setCustomCronSchedules();
		$this->setupCron();
		$this->setupCronHooks();
		// A new install's first scan is the scheduled scan, brought forward, so it holds off for the same reasons.
		add_action( self::con()->prefix( self::HOOK_FIRST_SCAN ), [ $this, 'runCron' ] );
		$this->setupScanQueueCompletedHooks();
		$this->handlePostScanCron();
	}

	/**
	 * The scheduled scan first runs overnight, which on a new install can be most of a day away. Until then nothing
	 * has been scanned, whatever the site is shown as. So a new install is scanned within a few minutes instead.
	 */
	public function scheduleFirstScan() :void {
		$hook = self::con()->prefix( self::HOOK_FIRST_SCAN );
		if ( !wp_next_scheduled( $hook ) ) {
			wp_schedule_single_event( Services::Request()->ts() + 2*\MINUTE_IN_SECONDS, $hook );
		}
	}

	/**
	 * Seconds between scheduled scans, as the scan cron's schedule sets them.
	 */
	public function getScheduledScanInterval() :int {
		return \intdiv( \DAY_IN_SECONDS, \max( 1, (int)$this->getCronFrequency() ) );
	}

	protected function setCustomCronSchedules() {
		$freq = (int)$this->getCronFrequency();
		Services::WpCron()->addNewSchedule(
			self::con()->prefix( sprintf( 'per-day-%s', $freq ) ),
			[
				'interval' => $this->getScheduledScanInterval(),
				/* translators: %s: number of scans per day */
				'display'  => sprintf( __( '%s per day', 'wp-simple-firewall' ), $freq )
			]
		);
	}

	public function refreshNoiseRules() :void {
		try {
			if ( $this->AFS()->isEnabledMalwareScanPHP() || $this->AFS()->isScanEnabledWpContent() ) {
				$this->newNoiseRules()->refresh( self::con()->cfg->version() );
			}
		}
		catch ( \Throwable $e ) {
			ErrorLog::write( 'Shield could not refresh malware noise rules. Keeping the cached rules until expiry.' );
		}
	}

	protected function newNoiseRules() :NoiseRules {
		return new NoiseRules( self::con()->prefix( NoiseRules::OPTION ) );
	}

	public function runHourlyCron() {
		// A withdrawal must not depend on the sample reporting service being available.
		if ( is_main_network() ) {
			$this->refreshNoiseRules();
		}
		( new QueueMaintenance() )->run();
		self::con()->comps->scans_queue->getQueueWatchdog()->scheduleIfActive();
		$this->runMalaiReconciliation();
	}

	public function AFS() :Controller\Afs {
		return $this->getScanCon( Controller\Afs::SCAN_SLUG );
	}

	public function APC() :Controller\Apc {
		return $this->getScanCon( Controller\Apc::SCAN_SLUG );
	}

	public function WPV() :Controller\Wpv {
		return $this->getScanCon( Controller\Wpv::SCAN_SLUG );
	}

	/**
	 * @return Controller\Afs[]|Controller\Apc[]|Controller\Wpv[]
	 */
	public function getAllScanCons() :array {
		foreach ( $this->getScans() as $scan ) {
			$this->scanCons[ $scan::SCAN_SLUG ] ??= new $scan();
		}
		return $this->scanCons;
	}

	/**
	 * @return string[]
	 */
	public function getScanSlugs() :array {
		return \array_keys( $this->getAllScanCons() );
	}

	/**
	 * @return class-string<Controller\Base>[]
	 */
	public function getScans() :array {
		return [
			Controller\Afs::class,
			Controller\Apc::class,
			Controller\Wpv::class,
		];
	}

	/**
	 * @return Controller\Afs|Controller\Apc|Controller\Wpv|null
	 */
	public function getScanCon( string $slug ) {
		return $this->getAllScanCons()[ $slug ] ?? null;
	}

	public function getScanResultsCount() :Results\Counts {
		return $this->scanResultsStatus ??= new Results\Counts();
	}

	/**
	 * @deprecated 22.5.0 For code from an earlier version still running during an in-place upgrade: its admin bar asks
	 * for this, and gets the empty cache that keeps nothing.
	 */
	public function getAdminBarScanSummaryCache() :Results\AdminBarScanSummaryCache {
		return new Results\AdminBarScanSummaryCache();
	}

	public function resetScanResultsCountMemoization() :void {
		$this->scanResultsStatus = null;
		foreach ( $this->scanCons as $scanCon ) {
			$scanCon->resetResultsMemoization();
		}
		self::con()->comps->site_query->statusChanged();
	}

	public function isReadyForScanResultNotifications() :bool {
		try {
			if ( ( new Init\ScansStatus() )->hasActiveScans() ) {
				return false;
			}
			return !self::con()->comps->asset_coordinator->hasRetryableAssetWork();
		}
		catch ( \Throwable $e ) {
			ErrorLog::write( 'Shield scan-result notification readiness check failed: '.\substr(
				(string)\preg_replace( '#\s+#', ' ', $e->getMessage() ),
				0,
				300
			) );
			return false;
		}
	}

	private function setupScanQueueCompletedHooks() :void {
		add_action( 'shield/scan_queue_completed', fn() => $this->resetScanResultsCountMemoization() );
	}

	private function handlePostScanCron() {
		$earlyRecheck = new MalaiEarlyRecheck();
		add_action( $earlyRecheck->hook(), [ $earlyRecheck, 'run' ] );
		add_action( self::con()->prefix( self::HOOK_POST_SCAN ), function () {
			$this->runMalaiReconciliation();
			$this->runAutoRepair();
		} );
		add_action( self::con()->prefix( self::HOOK_POST_SCAN_MALAI ), fn() => $this->runMalaiReconciliation() );
	}

	private function runMalaiReconciliation() :void {
		try {
			( new ReportToMalai() )->run();
			( new RetrieveMalwareMalaiStatus() )->reconcileActiveResults();
		}
		finally {
			( new MalaiEarlyRecheck() )->schedule();
		}
	}

	private function runAutoRepair() {
		foreach ( $this->getAllScanCons() as $scanCon ) {
			$scanCon->runCronAutoRepair();
			$scanCon->cleanStalesResults();
		}
	}

	public function runCron() {
		Services::WpGeneral()->getIfAutoUpdatesInstalled() ? $this->resetCron() : $this->cronScan();
	}

	private function cronScan() {
		// A cron run from WP-CLI processes the scans itself, so it doesn't need the site to connect to itself.
		if ( $this->canStartScans( Services::WpGeneral()->isWpCli() ) ) {
			self::con()->opts->optSet( 'is_scan_cron', true )->store();
			$result = $this->startNewScans( $this->getAllScanCons() );
			if ( $result->hasFailures() ) {
				ErrorLog::write( $result->getFailureLogMessage() );
			}
		}
		else {
			/* translators: %s: plugin name */
			ErrorLog::write( sprintf( __( '%s scans cannot execute.', 'wp-simple-firewall' ), self::con()->labels->Name ) );
		}
	}

	/**
	 * @return string[]
	 */
	public function getReasonsScansCantExecute() :array {
		if ( $this->reasonsScansCantExecute === null ) {
			try {
				$this->reasonsScansCantExecute = \array_keys( \array_filter( [
					'reason_not_call_self' => !self::con()->plugin->canSiteLoopback()
				] ) );
			}
			catch ( \Exception $e ) {
				$this->reasonsScansCantExecute = [];
			}
		}
		return $this->reasonsScansCantExecute;
	}

	public function startNewScans( array $scans, bool $resetIgnored = false ) :StartScansResult {
		$normalized = $this->normalizeStartScanSlugs( $scans );
		$result = StartScansResult::fromRequested( $normalized );
		$readyScans = [];
		$staleStartBlockers = null;
		$createdScan = false;
		$resumedScan = false;

		if ( !$this->canStartScans( Services::WpGeneral()->isWpCli() ) ) {
			return $result->addFailures( $normalized, StartScansResult::REASON_SCAN_UNAVAILABLE );
		}

		foreach ( $normalized as $slug ) {
			$scanCon = $this->getScanCon( $slug );
			if ( !$scanCon instanceof Controller\Base ) {
				$result->addFailure( $slug, StartScansResult::REASON_UNKNOWN_SCAN );
				continue;
			}
			try {
				$isReady = $scanCon->isReady();
			}
			catch ( \Exception $e ) {
				$result->addFailure( $slug, StartScansResult::REASON_SCAN_UNAVAILABLE, $e->getMessage() );
				continue;
			}
			if ( !$isReady ) {
				$result->addFailure( $slug, StartScansResult::REASON_SCAN_UNAVAILABLE );
				continue;
			}
			$readyScans[ $slug ] = $scanCon;
		}

		foreach ( $readyScans as $slug => $scanCon ) {
			try {
				$scan = $this->createFullScanRecord( $scanCon );
				$result->addStarted( $scanCon->getSlug(), (int)$scan->id );
				$createdScan = true;
				$this->clearIgnoredForScan( $scanCon, $resetIgnored );
			}
			catch ( ScanExistsException $e ) {
				if ( $staleStartBlockers === null ) {
					$staleStartBlockers = self::con()
						->comps
						->scans_queue
						->getQueueWatchdog()
						->runForStaleStartBlockers( \array_keys( $readyScans ) );
				}

				if ( isset( $staleStartBlockers[ $slug ] ) ) {
					try {
						$scan = $this->createFullScanRecord( $scanCon );
						$result->addStarted( $scanCon->getSlug(), (int)$scan->id );
						$createdScan = true;
						$this->clearIgnoredForScan( $scanCon, $resetIgnored );
					}
					catch ( ScanExistsException $retryException ) {
						unset( $retryException );
						$result->addResumed( $scanCon->getSlug(), (int)$staleStartBlockers[ $slug ] );
						$resumedScan = true;
						$this->clearIgnoredForScan( $scanCon, $resetIgnored );
					}
					catch ( ScanCreateException $retryException ) {
						$result->addFailure( $slug, StartScansResult::REASON_CREATE_FAILED, $retryException->getMessage() );
					}
					catch ( \Exception $retryException ) {
						$result->addFailure( $slug, StartScansResult::REASON_CREATE_FAILED, $retryException->getMessage() );
					}
				}
				else {
					$existingScanID = $e->getExistingScanID();
					if ( $existingScanID > 0 ) {
						$result->addResumed( $scanCon->getSlug(), $existingScanID );
						$resumedScan = true;
					}
					else {
						$result->addFailure( $slug, StartScansResult::REASON_ALREADY_EXISTS, $e->getMessage() );
					}
				}
			}
			catch ( ScanCreateException $e ) {
				$result->addFailure( $slug, StartScansResult::REASON_CREATE_FAILED, $e->getMessage() );
			}
			catch ( \Exception $e ) {
				$result->addFailure( $slug, StartScansResult::REASON_CREATE_FAILED, $e->getMessage() );
			}
		}

		if ( $createdScan || $resumedScan ) {
			$watchdog = self::con()->comps->scans_queue->getQueueWatchdog();
			if ( empty( $staleStartBlockers ) || ( $createdScan && !wp_next_scheduled( $watchdog->hook() ) ) ) {
				$watchdog->scheduleIfActive();
			}
			if ( Services::WpGeneral()->isWpCli() ) {
				( new ProcessQueueWpcli() )->execute();
			}
			elseif ( $createdScan ) {
				self::con()->comps->scans_queue->getQueueBuilder()->dispatch();
			}
		}

		return $result;
	}

	/**
	 * @throws ScanCreateException|ScanExistsException
	 */
	private function createFullScanRecord( Controller\Base $scanCon ) :ScansRecord {
		return ( new Init\CreateNewScan() )->run(
			$scanCon->getSlug(),
			'full',
			'',
			Services::WpGeneral()->isWpCli() ? 'cli' : ( self::con()->opts->optGet( 'is_scan_cron' ) ? 'cron' : 'manual' )
		);
	}

	private function clearIgnoredForScan( Controller\Base $scanCon, bool $resetIgnored ) :void {
		if ( $resetIgnored ) {
			( new Update() )
				->setScanController( $scanCon )
				->clearIgnored();
		}
	}

	public function startAfsAssetScan( string $assetType, string $assetKey, bool $resetIgnored = false ) :bool {
		if ( !$this->canStartScans( Services::WpGeneral()->isWpCli() ) ) {
			return false;
		}

		$assetType = \in_array( $assetType, [ 'core', 'plugin', 'theme' ], true ) ? $assetType : '';
		$assetKey = $assetType === 'core' ? 'core' : trim( $assetKey );
		if ( $assetType === '' || $assetKey === '' ) {
			return false;
		}

		$createdScan = false;
		$resumedScan = false;

		try {
			$scanCon = $this->AFS();
			if ( !$scanCon->isReady() ) {
				return false;
			}
			$scanSlug = $scanCon->getSlug();

			$this->createAfsAssetScanRecord( $scanCon, $assetType, $assetKey );

			$createdScan = true;
		}
		catch ( ScanExistsException $e ) {
			$blockers = self::con()
				->comps
				->scans_queue
				->getQueueWatchdog()
				->runForStaleStartBlockers( [ $scanSlug ], $assetType, $assetKey );

			if ( !isset( $blockers[ $scanSlug ] ) ) {
				return false;
			}

			try {
				$this->createAfsAssetScanRecord( $scanCon, $assetType, $assetKey );

				$createdScan = true;
			}
			catch ( ScanExistsException $retryException ) {
				unset( $retryException );
				$resumedScan = true;
			}
			catch ( \Exception $retryException ) {
				return false;
			}
		}
		catch ( \Exception $e ) {
			return false;
		}

		if ( !$createdScan && !$resumedScan ) {
			return false;
		}

		if ( $resetIgnored ) {
			( new Update() )
				->setScanController( $scanCon )
				->clearIgnoredWithinScope( $assetType, $assetKey );
		}

		$queue = self::con()->comps->scans_queue;
		if ( $createdScan ) {
			$queue->getQueueWatchdog()->scheduleIfActive();
			$queue->getQueueBuilder()->dispatch();
		}

		return true;
	}

	/**
	 * @throws ScanCreateException|ScanExistsException
	 */
	private function createAfsAssetScanRecord( Controller\Afs $scanCon, string $assetType, string $assetKey ) :void {
		( new Init\CreateNewScan() )->run(
			$scanCon->getSlug(),
			$assetType,
			$assetKey,
			'asset_change'
		);
	}

	public function getCanScansExecute() :bool {
		return \count( $this->getReasonsScansCantExecute() ) === 0;
	}

	private function normalizeStartScanSlugs( array $scans ) :array {
		$slugs = [];
		foreach ( $scans as $slugOrCon ) {
			$slug = $slugOrCon instanceof Controller\Base ? $slugOrCon->getSlug() : ( \is_string( $slugOrCon ) ? $slugOrCon : '' );
			$slug = trim( $slug );
			if ( $slug !== '' && !\in_array( $slug, $slugs, true ) ) {
				$slugs[] = $slug;
			}
		}
		return $slugs;
	}

	public function canStartScans( bool $isCli = false ) :bool {
		return $this->getStartBlockedMessage( $isCli ) === '';
	}

	public function getStartBlockedMessage( bool $isCli = false ) :string {
		if ( !$isCli && !$this->getCanScansExecute() ) {
			$reasons = $this->getReasonsScansCantExecute();
			if ( \in_array( 'reason_not_call_self', $reasons, true ) ) {
				return __( "Scans can't start, because this site can't connect to itself.", 'wp-simple-firewall' );
			}
			return __( 'Scans cannot execute right now.', 'wp-simple-firewall' );
		}
		return '';
	}

	public function getFirstRunTimestamp() :int {
		$defaultStart = wp_rand( 1, 7 );

		$startHour = (int)apply_filters( 'shield/scan_cron_start_hour', $defaultStart );
		$startMinute = (int)apply_filters( 'shield/scan_cron_start_minute', wp_rand( 0, 59 ) );
		if ( $startHour < 0 || $startHour > 23 ) {
			$startHour = $defaultStart;
		}
		if ( $startMinute < 1 || $startMinute > 59 ) {
			$startMinute = wp_rand( 1, 59 );
		}

		$now = ( new \DateTimeImmutable( '@'.Services::Request()->ts() ) )->setTimezone( \wp_timezone() );
		$hour = (int)$now->format( 'G' );
		// Today's start time has passed, so start tomorrow. Pick the day before setting the time: on the day clocks go
		// forward, that hour may not exist today.
		$passed = $hour > $startHour || ( $hour === $startHour && (int)$now->format( 'i' ) >= $startMinute );
		return ( $passed ? $now->modify( '+1 day' ) : $now )->setTime( $startHour, $startMinute )->getTimestamp();
	}

	protected function getCronFrequency() {
		return self::con()->opts->optGet( 'scan_frequency' );
	}

	protected function getCronName() :string {
		return self::con()->prefix( 'all-scans' );
	}

	public function runDailyCron() {
		( new FileScanOptimiser() )->cleanStaleHashesOlderThan( Services::Request()->ts() - \WEEK_IN_SECONDS );
		( new CleanOutOldGuardFiles() )->execute();
	}
}
