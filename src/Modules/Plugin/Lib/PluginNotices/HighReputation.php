<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\PluginNotices;

/**
 * @deprecated 22.5.0 No longer a notice. Kept, empty, for code from an earlier version still running during an
 * in-place upgrade, which checks every notice it knows on each admin page load: it never has anything to say.
 */
class HighReputation extends Base {

	public function check() :?array {
		return null;
	}
}
