<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Scans\Results;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ScansResultsViewBuilder;
use FernleafSystems\Wordpress\Services\Services;

class Wordpress extends Base {

	public const SLUG = 'scanresults_wordpress';
	public const TEMPLATE = '/wpadmin_pages/insights/scans/results/scan_results_rail_pane.twig';

	protected function getRenderTemplate() :string {
		return $this->isActionsQueueDisplayContext()
			? '/wpadmin_pages/insights/scans/results/scan_results_access_detail.twig'
			: parent::getRenderTemplate();
	}

	protected function getRenderData() :array {
		if ( $this->isActionsQueueDisplayContext() ) {
			return $this->buildScansResultsViewBuilder()->buildActionsQueueDirectTablePane(
				( $this->action_data[ 'scan_area' ] ?? '' ) === 'wpcontent' ? 'wpcontent' : 'wordpress',
				$this->getActionsQueueExplicitResultsDisplayOptions()
			);
		}

		$pane = $this->buildScansResultsViewBuilder()->buildRailPaneData( 'wordpress' );

		return Services::DataManipulation()->mergeArraysRecursive( parent::getRenderData(), [
			'strings' => [
				// Root findings also appear here, so name core files only when scanned.
				'no_issues' => self::con()->comps->scans->AFS()->isScanEnabledWpCore()
					? __( "Previous scans didn't detect any modified or missing WordPress core files.", 'wp-simple-firewall' )
					: __( "Previous scans didn't find anything that needs review.", 'wp-simple-firewall' ),
			],
			'vars'    => [
				'count_items' => $pane[ 'count_items' ],
			],
			'tab'     => $pane,
			'content' => [],
		] );
	}

	protected function buildScansResultsViewBuilder() :ScansResultsViewBuilder {
		return new ScansResultsViewBuilder();
	}
}
