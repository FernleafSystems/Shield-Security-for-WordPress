<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	CloakedPluginsQueueIssueProvider,
	ScansVulnerabilitiesBuilder
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * How many items someone has ignored, for the Actions Queue card to say what it leaves out when a group has nothing
 * waiting. To-dos are the ignored counts of the kept maintenance states; security issues are the ignored abandoned
 * plugins and themes, and the cloaked plugins ignored by a user. It reads those sources itself: the queue page counts
 * the ignored rows of each lane separately (ActionsQueueLandingSectionsBuilder::countIgnored()).
 */
class ActionsQueueIgnoredCounter {

	use PluginControllerConsumer;

	public function toDos() :int {
		return (int)\array_sum( \array_column( $this->buildMaintenanceStates(), 'ignored_count' ) );
	}

	/**
	 * Abandoned plugins and themes, and cloaked plugins: the findings that are ignored in the queue itself.
	 */
	public function securityIssues() :int {
		$count = 0;
		if ( self::con()->comps->scans->APC()->isEnabled() ) {
			// Only the ignored ones are read, not every vulnerable and abandoned asset.
			$count += \count( $this->buildVulnerabilitiesBuilder()->buildIgnoredAbandonedItems() );
		}
		if ( self::con()->caps->canDetectCloakedPlugins() ) {
			$count += $this->buildCloakedPluginsProvider()->ignoredByUserCount();
		}
		return $count;
	}

	/**
	 * @return array<string,array{ignored_count:int}>
	 */
	protected function buildMaintenanceStates() :array {
		return self::con()->comps->site_query->maintenanceStates();
	}

	protected function buildVulnerabilitiesBuilder() :ScansVulnerabilitiesBuilder {
		return new ScansVulnerabilitiesBuilder();
	}

	protected function buildCloakedPluginsProvider() :CloakedPluginsQueueIssueProvider {
		return new CloakedPluginsQueueIssueProvider();
	}
}
