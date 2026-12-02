<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ActionsQueueGroupsBuilder,
	BuildsActionsQueueLandingData
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Admin\AdminBarMenu;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\NavMenuBuilder;

/**
 * After something in the Actions Queue changes (an item ignored, a result fixed, a protection turned on), the
 * queue refreshes in place: the landing's lanes, its summary, and the counts in the sidebar and the admin bar. With
 * results open, the open group comes too, so its heading follows.
 */
class ActionsQueueRefresh extends BaseAction {

	use BuildsActionsQueueLandingData;

	public const SLUG = 'actions_queue_refresh';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		// The queue is where things are put right, so what it shows next is worked out afresh.
		self::con()->comps->site_query->requireFreshStatus();
		$payload = [
			'landing_refresh' => $this->buildLandingRefresh(),
		];

		$fields = $this->fields();
		$groupKey = \trim( $fields->string( 'group', '' ) );
		if ( $groupKey !== '' ) {
			$payload[ 'selected_group' ] = ( new ActionsQueueGroupsBuilder() )->buildGroup(
				$fields->string( 'bucket' ),
				$groupKey,
				$this->getAttentionQuery(),
				$this->getAssessmentRowsByZone()
			)[ 'selection' ];
		}

		$this->response()->setPayload( $payload )->setPayloadSuccess( true );
	}

	/**
	 * @return array{
	 *   has_drilldown_content:bool,
	 *   root_step_json:string,
	 *   buckets_html:string,
	 *   nav_status:string,
	 *   nav_icon_class:string,
	 *   nav_badges_html:string,
	 *   admin_bar_counters_html:string,
	 *   admin_bar_scan_counts:array<string,string>
	 * }
	 */
	private function buildLandingRefresh() :array {
		$hasDrilldownContent = $this->hasDrilldownContent();
		$navState = ( new NavMenuBuilder() )->buildActionsQueueNavState();
		$adminBar = new AdminBarMenu();
		return [
			'has_drilldown_content' => $hasDrilldownContent,
			'root_step_json'        => $this->buildActionsQueueOperatorRootStepJson(),
			'buckets_html'          => $hasDrilldownContent ? $this->renderBucketsLayer() : '',
			'nav_status'            => $navState[ 'status' ],
			'nav_icon_class'        => $navState[ 'icon_class' ],
			'nav_badges_html'       => self::con()->comps->render
				->setTemplate( '/wpadmin/components/page/mode_badges.twig' )
				->setData( [ 'badges' => $navState[ 'badges' ] ] )
				->render(),
			'admin_bar_counters_html' => $adminBar->attentionCounterMarkup(),
			'admin_bar_scan_counts'   => $adminBar->scanCounterLabels(),
		];
	}

	protected function getRequiredDataKeys() :array {
		return [
			'bucket',
		];
	}
}
