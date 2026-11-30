<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\MaintenanceIssueStateProvider;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\{
	BuildAttentionItems,
	BuildLatestCompletedScanTimestamps,
	BuildOverview,
	BuildRecentActivity,
	BuildScanFindings,
	BuildScanRuntime,
	SiteQueryCache
};

/**
 * @phpstan-import-type AttentionQuery from BuildAttentionItems
 * @phpstan-import-type MaintenanceIssueState from MaintenanceIssueStateProvider
 * @phpstan-import-type OverviewQuery from BuildOverview
 * @phpstan-import-type RecentActivityQuery from BuildRecentActivity
 * @phpstan-import-type ScanFindingsQuery from BuildScanFindings
 * @phpstan-import-type ScanRuntime from BuildScanRuntime
 */
class SiteQueryCon {

	use PluginControllerConsumer;

	/**
	 * @var array<string,mixed>
	 */
	private array $memoized = [];

	private ?SiteQueryCache $cache = null;

	/**
	 * Saving changed settings can change what needs attention, so what this request has worked out is worked out
	 * again. Before this is first used there's nothing to forget.
	 */
	public function __construct() {
		add_action( self::con()->prefix( 'after_pre_options_store' ), function ( $changed ) :void {
			if ( $changed ) {
				$this->clearMemoized();
			}
		} );
	}

	/**
	 * Results kept between requests. Clearing the memoized queries leaves it alone: each entry knows when
	 * its own input has changed.
	 */
	public function cache() :SiteQueryCache {
		return $this->cache ??= new SiteQueryCache();
	}

	/**
	 * @return AttentionQuery
	 */
	public function attention() :array {
		return $this->memoized[ 'attention' ] ??= $this->buildAttentionItems()->build();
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
	 * The to-do list, built once per request for everything on the page that reads it: the status counts, the
	 * Actions Queue's lanes and tiles, and the count of ignored to-dos. Each build assesses every to-do afresh.
	 * @return array<string,MaintenanceIssueState>
	 */
	public function maintenanceStates() :array {
		return $this->memoized[ 'maintenanceStates' ] ??= ( new MaintenanceIssueStateProvider() )->buildStates();
	}

	public function clearMemoized() :void {
		$this->memoized = [];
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
