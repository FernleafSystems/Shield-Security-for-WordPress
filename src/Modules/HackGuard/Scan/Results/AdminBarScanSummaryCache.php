<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results;

/**
 * @deprecated 22.5.0 The admin bar reads the Actions Queue's scan findings, kept with the site's status
 * (SiteQueryCon::scanState()). Kept, empty, for code from an earlier version still running during an in-place
 * upgrade: it keeps nothing and reports nothing kept, so that code works its counts out as it would without it.
 */
class AdminBarScanSummaryCache {

	public function read() :?array {
		return null;
	}

	public function refresh( Counts $counts ) :?array {
		return null;
	}

	public function readBounded() :?array {
		return null;
	}

	public function storeBounded( array $summary ) :?array {
		return $summary;
	}

	public function invalidate() :void {
	}
}
