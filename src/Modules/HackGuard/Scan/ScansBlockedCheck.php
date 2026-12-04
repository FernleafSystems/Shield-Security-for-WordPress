<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\Scans\Ops\Record as ScanRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Whether scans have stopped because the site can't connect to itself.
 *
 * It goes by what has happened, not by how scans are started: a site whose cron runs from WP-CLI scans without
 * connecting to itself, and its scans keep finishing. So scans count as blocked only once one is overdue, and
 * only then is the site's connection to itself tested.
 */
class ScansBlockedCheck {

	use PluginControllerConsumer;

	/**
	 * How long a new install has for its first scan to finish. That scan is due a few minutes after install.
	 */
	public const FIRST_SCAN_ALLOWANCE = \HOUR_IN_SECONDS;

	/**
	 * How late a scheduled scan can finish, on top of the interval between scans, before it's overdue.
	 */
	public const LATE_SCAN_ALLOWANCE = \HOUR_IN_SECONDS;

	/**
	 * The connection test makes an HTTP request, which can wait out a timeout, so its result is kept a while.
	 */
	private const CONNECTION_TEST_TTL = \HOUR_IN_SECONDS;

	/**
	 * The transient (prefixed with '_') that keeps the connection test's result.
	 */
	public const LOOPBACK_TRANSIENT = 'site_loopback';

	public function isBlocked() :bool {
		return $this->isOverdue() && !$this->canSiteConnectToItself();
	}

	private function isOverdue() :bool {
		$lastFinishedAt = $this->lastFinishedAt();
		if ( $lastFinishedAt > 0 ) {
			$since = $lastFinishedAt;
			$allowance = self::con()->comps->scans->getScheduledScanInterval() + self::LATE_SCAN_ALLOWANCE;
		}
		else {
			$since = self::con()->comps->opts_lookup->getInstalledAt();
			$allowance = self::FIRST_SCAN_ALLOWANCE;
		}
		return $since > 0 && Services::Request()->ts() - $since > $allowance;
	}

	/**
	 * Asks the scans controller, which tests the connection at most once a request, so a page that has already
	 * asked (Run Scans does) doesn't test it again.
	 */
	private function canSiteConnectToItself() :bool {
		$key = self::con()->prefix( self::LOOPBACK_TRANSIENT, '_' );
		$cached = \get_transient( $key );
		if ( !\in_array( $cached, [ 'Y', 'N' ], true ) ) {
			$reasons = self::con()->comps->scans->getReasonsScansCantExecute();
			$cached = \in_array( 'reason_not_call_self', $reasons, true ) ? 'N' : 'Y';
			\set_transient( $key, $cached, self::CONNECTION_TEST_TTL );
		}
		return $cached === 'Y';
	}

	/**
	 * When the most recent full scan finished, of any kind; 0 when none has.
	 */
	private function lastFinishedAt() :int {
		try {
			$record = self::con()
				->db_con
				->scans
				->getQuerySelector()
				->filterByStatus( 'completed' )
				->addWhereEquals( 'scope_type', 'full' )
				->filterByFinished()
				->setOrderBy( 'finished_at', 'DESC', true )
				->first();
			return $record instanceof ScanRecord ? (int)$record->finished_at : 0;
		}
		catch ( \Exception $e ) {
			return 0;
		}
	}
}
