<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Constants;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Exceptions\ActionException;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\{
	ActionsQueueScanStateBuilder,
	MaintenanceIssueStateProvider
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PageAdminPluginRouteResolver;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\PageActionsQueueLanding;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\{
	BuildAttentionItems,
	BuildLatestCompletedScanTimestamps,
	BuildOverview,
	BuildRecentActivity,
	BuildScanFindings,
	BuildScanRuntime,
	SiteQueryCache,
	StatusChanges
};
use FernleafSystems\Wordpress\Services\Services;

/**
 * @phpstan-import-type ActionsQueueScanState from ActionsQueueScanStateBuilder
 * @phpstan-import-type AttentionQuery from BuildAttentionItems
 * @phpstan-import-type MaintenanceIssueState from MaintenanceIssueStateProvider
 * @phpstan-import-type OverviewQuery from BuildOverview
 * @phpstan-import-type RecentActivityQuery from BuildRecentActivity
 * @phpstan-import-type ScanFindingsQuery from BuildScanFindings
 * @phpstan-import-type ScanRuntime from BuildScanRuntime
 */
class SiteQueryCon {

	use ExecOnce;
	use PluginControllerConsumer;

	/**
	 * The longest a kept status is used for. Everything Shield or WordPress changes marks the status as changed at
	 * once; this covers only what changes with no signal, such as a file edited outside WordPress, a scan falling
	 * due, or a licence running out.
	 */
	public const STATUS_KEPT_FOR = 2*\MINUTE_IN_SECONDS;

	/**
	 * Scan findings change only when a scan runs or its results are acted on, and both mark the status as changed,
	 * so they're kept longer: the admin bar reads them on every admin page. A whole number of the status's own
	 * periods, so the status is never worked out from scan findings older than its own.
	 */
	public const SCAN_STATE_KEPT_FOR = 5*self::STATUS_KEPT_FOR;

	/**
	 * @var array<string,mixed>
	 */
	private array $memoized = [];

	private ?SiteQueryCache $cache = null;

	private ?StatusChanges $statusChanges = null;

	private bool $freshStatusRequired = false;

	protected function run() {
		$this->statusChanges()->execute();
	}

	/**
	 * Results kept between requests. Clearing the memoized queries leaves it alone: each entry knows when
	 * its own input has changed.
	 */
	public function cache() :SiteQueryCache {
		return $this->cache ??= new SiteQueryCache();
	}

	/**
	 * Kept between requests while nothing it's worked out from has changed.
	 * @return AttentionQuery
	 */
	public function attention() :array {
		return $this->memoized[ 'attention' ] ??= $this->rememberStatus(
			'attention',
			fn() :array => $this->buildAttentionItems()->build()
		);
	}

	/**
	 * How many things need attention, as every counter of them splits it: critical issues, and everything else,
	 * which are to-dos. One source, so that the counters on a page can't disagree.
	 * @return array{critical:int,todo:int}
	 */
	public function attentionCounts() :array {
		$attention = $this->attention();
		$critical = 0;
		foreach ( $attention[ 'items' ] as $item ) {
			if ( $item[ 'severity' ] === 'critical' ) {
				$critical += (int)$item[ 'count' ];
			}
		}
		return [
			'critical' => $critical,
			'todo'     => \max( 0, $attention[ 'summary' ][ 'total' ] - $critical ),
		];
	}

	/**
	 * The scan findings, a row for each kind, counted as every count of them adds them up: the status's critical
	 * issues, the Actions Queue, and the admin bar.
	 * @return ActionsQueueScanState
	 */
	public function scanState() :array {
		return $this->memoized[ 'scanState' ] ??= $this->rememberStatus(
			'scanState',
			fn() :array => $this->buildScanState()->build(),
			self::SCAN_STATE_KEPT_FOR
		);
	}

	/**
	 * @return OverviewQuery
	 */
	public function overview() :array {
		return $this->memoized[ 'overview' ] ??= $this->buildOverview()->build();
	}

	/**
	 * @return array{
	 *   malware:int,
	 *   vulnerabilities:int,
	 *   abandoned:int,
	 *   core_files:int,
	 *   plugin_files:int,
	 *   theme_files:int
	 * }
	 */
	public function latestCompletedScanTimestamps() :array {
		return $this->memoized[ 'latestCompletedScanTimestamps' ] ??= $this->buildLatestCompletedScanTimestamps()->build();
	}

	/**
	 * @return RecentActivityQuery
	 */
	public function recentActivity() :array {
		return $this->memoized[ 'recentActivity' ] ??= $this->buildRecentActivity()->build();
	}

	/**
	 * @param string[] $scanSlugs
	 * @param string[] $statesToInclude
	 * @return ScanFindingsQuery
	 */
	public function scanFindings( array $scanSlugs = [], array $statesToInclude = [] ) :array {
		$cacheKey = 'scanFindings:'.\md5( \serialize( [ $scanSlugs, $statesToInclude ] ) );
		return $this->memoized[ $cacheKey ] ??= $this->buildScanFindings()->build( $scanSlugs, $statesToInclude );
	}

	/**
	 * @return ScanRuntime
	 */
	public function scanRuntime() :array {
		return $this->memoized[ 'scanRuntime' ] ??= $this->buildScanRuntime()->build();
	}

	/**
	 * The to-do list, for everything on the page that reads it: the status counts, the Actions Queue's lanes and
	 * tiles, and the count of ignored to-dos. Kept between requests along with the status, as it's part of it.
	 * @return array<string,MaintenanceIssueState>
	 */
	public function maintenanceStates() :array {
		return $this->memoized[ 'maintenanceStates' ] ??= $this->rememberStatus(
			'maintenanceStates',
			fn() :array => ( new MaintenanceIssueStateProvider() )->buildStates()
		);
	}

	/**
	 * Something the status is worked out from has changed: this request works it out again, and no request uses
	 * a status kept from before.
	 */
	public function statusChanged() :void {
		$this->clearMemoized();
		$this->statusChanges()->mark();
	}

	/**
	 * Where the status is acted on, the whole request works it out afresh, and keeps it for everywhere else.
	 */
	public function requireFreshStatus() :void {
		$this->freshStatusRequired = true;
		$this->clearMemoized();
	}

	public function clearMemoized() :void {
		$this->memoized = [];
	}

	/**
	 * Everything kept between requests, for when the plugin is deleted or reset.
	 */
	public function deleteState() :void {
		$this->clearMemoized();
		$this->cache()->delete();
		$this->statusChanges()->delete();
	}

	/**
	 * @template T
	 * @param callable():T $producer
	 * @return T
	 */
	private function rememberStatus( string $key, callable $producer, int $keptFor = self::STATUS_KEPT_FOR ) {
		$source = fn() :string => $this->statusSource( $keptFor );
		return $this->isFreshStatusRequired()
			? $this->cache()->refresh( $key, $source, $producer )
			: $this->cache()->remember( $key, $source, $producer );
	}

	private function isFreshStatusRequired() :bool {
		return $this->freshStatusRequired = $this->freshStatusRequired || $this->isActionsQueueRequest();
	}

	/**
	 * What a kept status was worked out from: the last change, the time, and what the request it's shown in adds
	 * to it.
	 */
	private function statusSource( int $keptFor ) :string {
		return \implode( '|', \array_merge( [
			$this->statusChanges()->current(),
			(string)\intdiv( $this->statusTime(), $keptFor ),
		], $this->statusRequestContext() ) );
	}

	protected function statusTime() :int {
		return Services::Request()->ts();
	}

	/**
	 * What differs between requests, and changes the status or how it's put. Its words are in the language of
	 * whoever reads it, its links follow how the site is reached, and some Configure ratings follow where the
	 * request's IP address was found. Cron and command-line requests can differ from admin requests in all of these,
	 * and in the PHP they run on, as can the servers of a site that runs on more than one: some checks read PHP's
	 * extensions and OpenSSL version. Whether the licence is active changes the moment it runs out.
	 * @return list<string>
	 */
	protected function statusRequestContext() :array {
		$con = self::con();
		return [
			determine_locale(),
			admin_url(),
			home_url(),
			is_ssl() ? 'ssl' : '',
			(string)get_current_blog_id(),
			$con->cfg->version(),
			\PHP_VERSION,
			\PHP_SAPI,
			\implode( ',', \get_loaded_extensions() ),
			\function_exists( 'curl_version' ) ? (string)( \curl_version()[ 'ssl_version' ] ?? '' ) : '',
			$con->isPremiumActive() ? 'premium' : '',
			Services::Request()->getIpDetector()->getPublicRequestSource(),
		];
	}

	/**
	 * Whether this page is the Actions Queue, by the route the page itself resolves to, so that every address of it
	 * counts: with its sub-page left out, say, or the old addresses of scan results.
	 */
	protected function isActionsQueueRequest() :bool {
		if ( !self::con()->isPluginAdminPageRequest() ) {
			return false;
		}
		try {
			$route = ( new PageAdminPluginRouteResolver() )->resolve( [
				Constants::NAV_ID     => PluginNavs::GetNav(),
				Constants::NAV_SUB_ID => PluginNavs::GetSubNav(),
			], true );
		}
		catch ( ActionException $e ) {
			return false;
		}
		return $route[ 'delegate_action' ] === PageActionsQueueLanding::class;
	}

	protected function statusChanges() :StatusChanges {
		return $this->statusChanges ??= new StatusChanges();
	}

	protected function buildScanState() :ActionsQueueScanStateBuilder {
		return new ActionsQueueScanStateBuilder();
	}

	protected function buildAttentionItems() :BuildAttentionItems {
		return new BuildAttentionItems();
	}

	protected function buildOverview() :BuildOverview {
		return new BuildOverview();
	}

	protected function buildLatestCompletedScanTimestamps() :BuildLatestCompletedScanTimestamps {
		return new BuildLatestCompletedScanTimestamps();
	}

	protected function buildRecentActivity() :BuildRecentActivity {
		return new BuildRecentActivity();
	}

	protected function buildScanFindings() :BuildScanFindings {
		return new BuildScanFindings();
	}

	protected function buildScanRuntime() :BuildScanRuntime {
		return new BuildScanRuntime();
	}
}
