<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\InstallationID;
use FernleafSystems\Wordpress\Plugin\Shield\Crons\PluginCronsConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportSites\Ops\{
	Handler as ImportExportSitesDB,
	Record as ImportExportSiteRecord
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\ObservationStore;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\ProfileRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\QueueScheduler;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\QueueProcessor;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SyncSiteUrlValidator;
use FernleafSystems\Wordpress\Services\Services;

class ImportExportController {
	use ExecOnce;
	use PluginControllerConsumer;
	use PluginCronsConsumer;

	public const SYNC_STATE_UNAVAILABLE = 'unavailable';
	public const SYNC_STATE_DISABLED = 'disabled';
	public const SYNC_STATE_ENABLED = 'enabled';
	private ?QueueProcessor $queueProcessor = null;
	private ?QueueScheduler $queueScheduler = null;

	protected function canRun(): bool {
		$scheduler = $this->queueScheduler();
		return $this->isSyncAvailable()
			   || $scheduler->hasScheduledEvent()
			   || self::con()->opts->optIs( 'importexport_enable', 'Y' );
	}

	protected function run() {
		$this->queueProcessor();
		$scheduler = $this->queueScheduler();
		if ( $this->isSyncAvailable() || $scheduler->hasScheduledEvent() ) {
			$scheduler->setup();
		}
		// Checked by options first, so a site that has finished the import doesn't load the sites table on every request.
		if ( ( new SiteRepository() )->hasLegacyImportWork() ) {
			$this->ensureSitesRegistryImported();
		}
		if ( self::con()->cfg->rebuilt ) {
			( new NetworkInviteRepository() )->shortenLegacyCooldown();
			$this->scheduleQueueSoonIfSyncEnabled();
		}
		if ( $this->isSyncEnabled() ) {
			$this->setupHooks();
		}
		$this->setupCronHooks();
	}

	public function runHourlyCron() :void {
		( new NetworkInviteRepository() )->clearExpired();
	}

	private function setupHooks() {
		( new NotifyWhitelist() )->execute();

		add_action( 'shield/plugin_activated', fn() => $this->importFromFlag() );

		if ( !empty( $this->getImportExportMasterImportUrl() ) ) {
			// For auto update sync notifications:
			add_action(
				self::con()->prefix( Actions\PluginImportExport_UpdateNotified::SLUG ),
				fn() => ( new Import() )->autoImportFromMaster()
			);
		}
	}

	public function isSyncAvailable() :bool {
		try {
			return self::con()->caps->canImportExportSync();
		}
		catch ( \Throwable $e ) {
			return false;
		}
	}

	public function isSyncEnabled() :bool {
		return $this->isSyncAvailable() && self::con()->opts->optIs( 'importexport_enable', 'Y' );
	}

	public function sharesSidebarShortcuts() :bool {
		return $this->isSyncEnabled() && ( new ProfileRepository() )->defaultProfileSharesShortcuts();
	}

	public function networkSyncState() :string {
		if ( !$this->isSyncAvailable() ) {
			return self::SYNC_STATE_UNAVAILABLE;
		}
		return self::con()->opts->optIs( 'importexport_enable', 'Y' ) ? self::SYNC_STATE_ENABLED : self::SYNC_STATE_DISABLED;
	}

	public function ensureSitesRegistryImported( bool $includeOldQueueState = true ) :void {
		try {
			( new SiteRepository() )->ensureLegacyImported( $includeOldQueueState );
		}
		catch ( \Throwable $e ) {
		}
	}

	public function scheduleQueueSoonIfSyncEnabled( int $delay = 30 ) :void {
		if ( $this->isSyncAvailable() ) {
			$this->queueScheduler()->scheduleSoon( $delay );
		}
	}

	public function refreshRegistryAndScheduleQueueIfEnabled( bool $includeOldQueueState = true ) :void {
		$this->ensureSitesRegistryImported( $includeOldQueueState );
		$this->scheduleQueueSoonIfSyncEnabled();
	}

	public function enableAutomaticImportExport() :void {
		$this->assertSyncAvailable();
		self::con()->opts->optSet( 'importexport_enable', 'Y' )->store();
		$this->refreshRegistryAndScheduleQueueIfEnabled();
	}

	public function setAutomaticImportExportEnabled( bool $enabled ) :void {
		if ( $enabled ) {
			$this->enableAutomaticImportExport();
		}
		else {
			$this->assertSyncAvailable();
			self::con()->opts->optSet( 'importexport_enable', 'N' )->store();
			$this->queueScheduler()->clear();
		}
	}

	public function disconnectMasterSite() :void {
		$this->assertSyncAvailable();
		self::con()->opts->optSet( 'importexport_masterurl', '' )->store();
		( new ObservationStore() )->deleteClientImport();
	}

	public function queueSitesForSync( array $ids ) :int {
		$this->assertSyncEnabled();

		$repo = new SiteRepository();
		$count = $repo->queueSiteIds( $ids );
		if ( $count > 0 ) {
			$this->scheduleQueueSoonIfSyncEnabled();
		}
		return $count;
	}

	public function deleteSitesById( array $ids ) :int {
		$this->assertSyncEnabled();

		return ( new SiteRepository() )->deleteByIds( $ids );
	}

	public function repairSitesById( array $ids ) :int {
		$this->assertSyncEnabled();

		$count = ( new SiteRepository() )->repairConnectionsByIds( $ids );
		if ( $count > 0 ) {
			$this->scheduleQueueSoonIfSyncEnabled();
		}
		return $count;
	}

	/**
	 * @return array{queued_count:int,skipped_count:int,failed_count:int}
	 */
	public function restartSiteInvitationsByIds( array $ids ) :array {
		$this->assertSyncEnabled();

		$result = ( new SiteRepository() )->restartInvitationsByIds( $ids );
		if ( $result[ 'queued_count' ] > 0 ) {
			$this->scheduleQueueSoonIfSyncEnabled();
		}
		return $result;
	}

	public function queueAllActiveSitesForSync( int $delay = 0 ) :int {
		$this->assertSyncEnabled();

		$this->ensureSitesRegistryImported();
		$count = ( new SiteRepository() )->queueAllActive( $delay );
		if ( $count > 0 ) {
			$this->scheduleQueueSoonIfSyncEnabled( $delay ?: 30 );
		}
		return $count;
	}

	/**
	 * @return array{
	 *     authorised_urls:string[],
	 *     already_authorised_urls:string[],
	 *     authorised_count:int,
	 *     already_authorised_count:int,
	 *     total_count:int
	 * }
	 */
	public function authoriseUrlsForSyncSites( array $rawUrls, bool $sendInvites = true ) :array {
		$this->assertSyncEnabled();
		$this->ensureSitesRegistryImported();

		$repo = new SiteRepository();
		$validator = new SyncSiteUrlValidator();
		$validUrls = [];
		$invalidLines = [];
		foreach ( \array_values( $rawUrls ) as $index => $rawUrl ) {
			$rawUrl = \trim( (string)$rawUrl );
			if ( $rawUrl === '' ) {
				continue;
			}

			try {
				$url = $validator->validateTrustedSyncUrl( $rawUrl );
			}
			catch ( \Throwable $e ) {
				$invalidLines[] = $index + 1;
				continue;
			}

			$validUrls[] = $url;
		}

		$validUrls = \array_values( \array_unique( $validUrls ) );
		if ( !empty( $invalidLines ) ) {
			throw new \RuntimeException( sprintf(
				/* translators: %s: line numbers containing invalid client addresses */
				_n(
					'Check line %s. Enter a public HTTP or HTTPS site address.',
					'Check lines %s. Enter one public HTTP or HTTPS site address per line.',
					\count( $invalidLines ),
					'wp-simple-firewall'
				),
				\implode( ', ', $invalidLines )
			) );
		}
		if ( empty( $validUrls ) ) {
			throw new \RuntimeException( __( 'Please provide at least one valid URL.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: AJAX actions return it as JSON text, background callers swallow it.
		}

		$authorisedUrls = [];
		$alreadyAuthorisedUrls = [];
		foreach ( $validUrls as $url ) {
			$existing = $repo->findByUrlOrAlias( $url );
			if ( $existing instanceof ImportExportSiteRecord ) {
				( new ProfileRepository() )->resolveProfileRefForSite( $existing );
				$alreadyAuthorisedUrls[] = $url;
				continue;
			}

			if ( !$repo->upsertPendingClientSite( $url, ImportExportSitesDB::SOURCE_MANUAL, $sendInvites ) ) {
				throw new \RuntimeException( __( 'The site URL could not be authorised.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: AJAX actions return it as JSON text, background callers swallow it.
			}
			$authorisedUrls[] = $url;
		}

		if ( !empty( $authorisedUrls ) ) {
			( new NetworkInviteRepository() )->clearAll();
			if ( $sendInvites ) {
				$this->scheduleQueueSoonIfSyncEnabled();
			}
		}

		return [
			'authorised_urls'          => $authorisedUrls,
			'already_authorised_urls'  => $alreadyAuthorisedUrls,
			'authorised_count'         => \count( $authorisedUrls ),
			'already_authorised_count' => \count( $alreadyAuthorisedUrls ),
			'total_count'              => \count( $validUrls ),
		];
	}

	public function getImportExportMasterImportUrl(): string {
		return self::con()->opts->optGet( 'importexport_masterurl' );
	}

	public function addSyncSiteExportUrl( string $url, string $importID = '' ) :?ImportExportSiteRecord {
		$row = ( new SiteRepository() )->upsertActive( $url, ImportExportSitesDB::SOURCE_EXPORT, $importID, true );
		if ( $row instanceof ImportExportSiteRecord ) {
			( new NetworkInviteRepository() )->clearAll();
		}
		return $row;
	}

	public function removeSyncSiteExportUrl( string $url ) :void {
		( new SiteRepository() )->softDeleteUrl( $url );
	}

	public function getImportExportSecretKey( bool $forDisplay = false ) :string {
		$opts = self::con()->opts;
		$ID = $opts->optGet( 'importexport_secretkey' );
		$now = Services::Request()->ts();
		$expiresAt = (int)$opts->optGet( 'importexport_secretkey_expires_at' );
		// Only renew early when handing the key to an administrator, never when verifying a request.
		if ( empty( $ID ) || $now > $expiresAt || ( $forDisplay && $expiresAt <= $now + 5 * \MINUTE_IN_SECONDS ) ) {
			$ID = \hash( 'sha1', ( new InstallationID() )->id().wp_rand( 0, \PHP_INT_MAX ) );
			$opts->optSet( 'importexport_secretkey', $ID )
			     ->optSet( 'importexport_secretkey_expires_at', $now + \DAY_IN_SECONDS );
		}
		return $ID;
	}

	public function verifySecretKey( string $secret ): bool {
		$stored = $this->getImportExportSecretKey();
		return $secret !== '' && $stored !== '' && \hash_equals( $stored, $secret );
	}

	private function importFromFlag() {
		try {
			( new Import() )->fromFile( self::con()->paths->forFlag( 'import.json' ) );
		}
		catch ( \Exception $e ) {
		}
	}

	/**
	 * The master has asked this site to pull its settings now. A ping can only make the site pull from its own master,
	 * so nothing in it needs checking, and a ping that arrives while a pull is waiting to run joins it.
	 */
	public function runOptionsUpdateNotified() :bool {
		$con = self::con();
		$masterUrl = $this->getImportExportMasterImportUrl();
		if ( !$this->isSyncEnabled() || empty( $masterUrl ) ) {
			return false;
		}

		$cronHook = $con->prefix( Actions\PluginImportExport_UpdateNotified::SLUG );
		$now = Services::Request()->ts();
		$nextScheduled = wp_next_scheduled( $cronHook );
		if ( $nextScheduled !== false && (int)$nextScheduled <= $now ) {
			$this->spawnCron( $now );
			return true;
		}
		if ( $nextScheduled !== false ) {
			wp_clear_scheduled_hook( $cronHook );
		}
		if ( !wp_schedule_single_event( $now, $cronHook ) ) {
			return false;
		}

		$con->comps->events->fireEvent( 'import_notify_received', [
			'audit_params' => [
				'master_site' => $masterUrl,
			],
		] );

		$this->spawnCron( $now );
		return true;
	}

	public function runDailyCron() {
		if ( $this->isSyncEnabled() ) {
			( new Import() )->autoImportFromMaster();
		}
	}

	private function queueScheduler() :QueueScheduler {
		if ( !$this->queueScheduler instanceof QueueScheduler ) {
			$this->queueScheduler = new QueueScheduler(
				fn() :bool => $this->isSyncEnabled(),
				fn() => $this->queueProcessor()->runFromCron()
			);
		}
		return $this->queueScheduler;
	}

	private function queueProcessor() :QueueProcessor {
		if ( !$this->queueProcessor instanceof QueueProcessor ) {
			$this->queueProcessor = new QueueProcessor( fn() :bool => $this->isSyncEnabled() );
		}
		return $this->queueProcessor;
	}

	private function spawnCron( int $timestamp ) :void {
		if ( \function_exists( 'spawn_cron' ) ) {
			\spawn_cron( $timestamp );
		}
	}

	private function assertSyncAvailable() :void {
		if ( !$this->isSyncAvailable() ) {
			throw new \RuntimeException( __( 'Import/export sync is not available on this plan.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: AJAX actions return it as JSON text, background callers swallow it.
		}
	}

	private function assertSyncEnabled() :void {
		$this->assertSyncAvailable();
		if ( !self::con()->opts->optIs( 'importexport_enable', 'Y' ) ) {
			throw new \RuntimeException( __( 'Import and export is not enabled.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: AJAX actions return it as JSON text, background callers swallow it.
		}
	}
}
