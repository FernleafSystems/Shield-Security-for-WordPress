<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\SiteQueryCache;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQueryCon;

/**
 * The site query as one request sees it, for tests of what it's worked out from: nothing is kept between requests,
 * and nothing marks a change, as neither needs WordPress here.
 */
class UnitTestSiteQueryCon extends SiteQueryCon {

	public function cache() :SiteQueryCache {
		return new class extends SiteQueryCache {

			public function remember( string $key, callable $source, callable $producer ) {
				return $producer();
			}

			public function refresh( string $key, callable $source, callable $producer ) {
				return $producer();
			}
		};
	}

	public function statusChanged() :void {
		$this->clearMemoized();
	}

	protected function isActionsQueueRequest() :bool {
		return false;
	}
}
