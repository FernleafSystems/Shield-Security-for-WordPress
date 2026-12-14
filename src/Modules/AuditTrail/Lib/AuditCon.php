<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Crons\PluginCronsConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Dependencies\Monolog;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Snapshots\Ops\Record;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Auditors;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\Exceptions\InconsistentDataException;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\Snapshots\Ops;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

class AuditCon {
	use ExecOnce;
	use PluginControllerConsumer;
	use PluginCronsConsumer;

	/**
	 * @var Auditors\Base[]
	 */
	private ?array $auditors = null;

	/**
	 * @var array<string,?Record> each snapshot loaded so far, by slug; null when none is stored
	 */
	private array $latestSnapshots = [];

	private Snapshots\Queues\SnapshotDiscovery $snapshotDiscoveryQueue;

	protected function canRun(): bool {
		return self::con()->db_con->activity_logs->isReady();
	}

	protected function run() {
		if ( self::con()->this_req->wp_is_cron ) {
			$this->setupCronHooks();
		}

		( new AuditLogger() )->setIfCommit( true );

		\array_map( fn( $auditor ) => $auditor->execute(), $this->getAuditors() );

		// Realtime Snapshotting
		if ( self::con()->db_con->activity_snapshots->isReady()
		     && ( self::con()->this_req->wp_is_admin || self::con()->this_req->wp_is_cron ) ) {
			// Changes made through WordPress are logged by their hooks. This finds changes made outside it, such as
			// plugins uploaded by FTP, and AJAX requests leave that to the next admin page load or cron run.
			if ( !self::con()->this_req->wp_is_ajax ) {
				// @phpstan-ignore return.void
				add_action( 'wp_loaded', fn() => \array_map(
					fn( $auditor ) => $auditor->canSnapRealtime() ? $this->runSnapshotDiscovery( $auditor ) : null,
					$this->getAuditors()
				) );
			}

			$this->primeSnapshots();

			$this->getSnapshotDiscoveryQueue();
		}
	}

	public function isLogToDB(): bool {
		$isReady = self::con()->db_con->activity_logs->isReady();
		if ( $isReady ) {
			try {
				( new Monolog() )->assess();
			}
			catch ( \Exception $e ) {
				$isReady = false;
			}
		}
		return $isReady;
	}

	/**
	 * @deprecated 21.3 Use ActivityLogRetentionPolicy::defaultRetentionSeconds()
	 */
	public function getAutoCleanDays(): int {
		return \max( 1, (int)\ceil( ( new ActivityLogRetentionPolicy() )->defaultRetentionSeconds()/\DAY_IN_SECONDS ) );
	}

	/**
	 * @return string[]
	 * @deprecated 21.3 Activity logging now captures canonical event levels automatically.
	 */
	public function getLogLevelsDB(): array {
		return ( new ActivityLogRetentionPolicy() )->canonicalLevels();
	}

	private function primeSnapshots() {
		$primerHook = self::con()->prefix( 'auditcon_prime_snapshots' );

		if ( !wp_next_scheduled( $primerHook ) ) {
			$snapperSlugs = $this->snapshotSlugs();
			$storedSlugs = ( new Ops\Retrieve() )->slugs();

			// Snapshots kept for an area that no longer has one, such as comments before 22.5.3.
			foreach ( \array_diff( $storedSlugs, $snapperSlugs ) as $obsoleteSlug ) {
				( new Ops\Delete() )->delete( $obsoleteSlug );
			}

			if ( !empty( \array_diff( $snapperSlugs, $storedSlugs ) ) ) {
				wp_schedule_single_event( Services::Request()->ts() + 60, $primerHook );
			}
		}

		add_action( $primerHook, function () {
			$this->runAsyncSnapshotDiscovery();
		} );
	}

	/**
	 * @return Auditors\Base[]
	 */
	public function getAuditors(): array {
		if ( empty( $this->auditors ) ) {
			$this->auditors = [];
			foreach ( \array_merge( Constants::AUDITORS, self::con()->caps->canThirdPartyActivityLog() ? Constants::THIRDPARTY_AUDITORS : [] ) as $auditor ) {
				/** @var class-string<Auditors\Base> $auditor */
				$this->auditors[ $auditor::Slug() ] = new $auditor();
			}
		}
		return $this->auditors;
	}

	public function runSnapshotDiscovery( Auditors\Base $auditor ): void {
		$auditor->setIsRunningSnapshotDiscovery( true );
		try {
			$diff = $this->getCurrentDiff( $auditor );
			if ( $diff->has_diffs ) {
				\array_map(
					fn( $method ) => $auditor->{$method->name}( $diff ),
					\array_filter(
						( new \ReflectionClass( $auditor ) )->getMethods(),
						fn( $method ) => \strpos( (string)$method->getDocComment(), '* @snapshotDiff' )
					)
				);
			}
		}
		catch ( \Exception $e ) {
		}
		finally {
			$auditor->setIsRunningSnapshotDiscovery( false );
		}
	}

	/**
	 * @throws \Exception
	 */
	private function getCurrentDiff( Auditors\Base $auditor ): Snapshots\DiffVO {
		$diff = new Snapshots\DiffVO();
		$diff->slug = $auditor::Slug();

		try {
			$current = ( new Ops\Build() )->run( $diff->slug );
			$latest = $this->getSnapshot( $diff->slug );
			$diff = ( new Ops\Diff( Ops\Convert::RecordToSnap( $latest ), $current ) )->run();
			$store = $diff->has_diffs;
		}
		catch ( InconsistentDataException $ide ) {
			$store = false;
		}
		catch ( \Exception $e ) {
			$store = true;
		}
		finally {
			if ( !empty( $store ) ) {
				$this->updateStoredSnapshot( $auditor, $current ?? null );
			}
		}

		return $diff;
	}

	/**
	 * @throws \Exception
	 */
	public function getSnapshot( string $slug ): Record {
		if ( !\array_key_exists( $slug, $this->latestSnapshots ) ) {
			$this->latestSnapshots[ $slug ] = ( new Ops\Retrieve() )->bySlug( $slug );
		}
		if ( $this->latestSnapshots[ $slug ] === null ) {
			/* translators: %s: snapshot slug */
			throw new \Exception( sprintf( __( 'Snapshot could not be loaded for %s', 'wp-simple-firewall' ), $slug ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: every caller (AuditCon, Debug Collate) catches it and carries on; never shown.
		}
		return $this->latestSnapshots[ $slug ];
	}

	/**
	 * @throws \Exception
	 */
	public function updateStoredSnapshot( Auditors\Base $auditor, ?Snapshots\SnapshotVO $current = null ) {
		$con = self::con();
		if ( !$con->plugin_deleting && $con->db_con->activity_snapshots->isReady() ) {
			$slug = $auditor::Slug();
			if ( empty( $current ) ) {
				$current = ( new Ops\Build() )->run( $slug );
			}
			else {
				try {
					do_action( 'shield/pre_snapshot_update', $auditor, $current, Ops\Convert::RecordToSnap( $this->getSnapshot( $slug ) ) );
				}
				catch ( \Exception $e ) {
				}
			}

			unset( $this->latestSnapshots[ $slug ] );
			( new Ops\Delete() )->delete( $slug );
			( new Ops\Store() )->store( $current );
		}
	}

	/**
	 * @param mixed $item - type depends on the zone, e.g. \WP_User, \WP_Comment
	 */
	public function updateItemOnSnapshot( Auditors\Base $auditor, $item ): void {
		try {
			// Clone: we don't to update our locally stored snapshot record. Instead, force it to be reloaded from DB as required.
			$latest = clone $this->getSnapshot( $auditor::Slug() );
			$latest->data = $auditor->getSnapper()->updateItemOnSnapshot( $latest->data, $item );
			$this->updateStoredSnapshot( $auditor, Ops\Convert::RecordToSnap( $latest ) );
		}
		catch ( \Exception $e ) {
		}
	}

	/**
	 * @param mixed $item - type depends on the zone, e.g. \WP_User, \WP_Comment
	 */
	public function removeItemFromSnapshot( Auditors\Base $auditor, $item ): void {
		try {
			// Clone: we don't to update our locally stored snapshot record. Instead, force it to be reloaded from DB as required.
			$latest = clone $this->getSnapshot( $auditor::Slug() );
			$latest->data = $auditor->getSnapper()->deleteItemOnSnapshot( $latest->data, $item );
			$this->updateStoredSnapshot( $auditor, Ops\Convert::RecordToSnap( $latest ) );
		}
		catch ( \Exception $e ) {
		}
	}

	public function runDailyCron() {
		$this->runAsyncSnapshotDiscovery();
	}

	/**
	 * @return list<string>
	 */
	private function snapshotSlugs() :array {
		$slugs = [];
		foreach ( $this->getAuditors() as $auditor ) {
			try {
				if ( $auditor->getSnapper() ) {
					$slugs[] = $auditor::Slug();
				}
			}
			catch ( \Exception $e ) {
				// Some auditors only record events and have no snapshot.
			}
		}
		return $slugs;
	}

	private function runAsyncSnapshotDiscovery() :void {
		$q = $this->getSnapshotDiscoveryQueue();
		$added = false;
		foreach ( $this->snapshotSlugs() as $slug ) {
			try {
				$this->getSnapshot( $slug );
			}
			catch ( \Exception $e ) {
				$q->push_to_queue( $slug );
				$added = true;
			}
		}
		if ( $added ) {
			$q->save();
		}
		// A saved batch may still need a wakeup after an interrupted dispatch.
		if ( $added || $q->is_queued() ) {
			$q->dispatch();
		}
	}

	public function flags(): AuditFlags {
		return ( new AuditFlags() )->applyFromArray(
			apply_filters( 'shield/auditing_flags', [
				'users_audit_snapshot_admins_only' => Services::WpUsers()->count() > 10000,
			] )
		);
	}

	private function getSnapshotDiscoveryQueue(): Snapshots\Queues\SnapshotDiscovery {
		return $this->snapshotDiscoveryQueue ??= new Snapshots\Queues\SnapshotDiscovery(
			'snapshot_discovery', self::con()->prefix() );
	}
}
