<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\SecurityAdminNotRequired;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildAttentionItems;

/**
 * Shield's widget on the WordPress Dashboard. With Security Admin access, or with no PIN set, it's Shield's
 * dashboard's own Launchpad card. Without that access it's only a pointer: whether anything is waiting for the
 * Security Admin, with no counts, names or warning colours, as people without the PIN can't see or act on them.
 *
 * @phpstan-import-type AttentionQuery from BuildAttentionItems
 * @phpstan-import-type ActionsQueueCardData from ActionsQueueCardDataBuilder
 * @phpstan-type WpDashboardWidgetPointer array{title:string,summary:string,href:string,link_label:string}
 * @phpstan-type WpDashboardWidgetData array{
 *   vars:array{
 *     card:?ActionsQueueCardData,
 *     pointer:?WpDashboardWidgetPointer
 *   }
 * }
 */
class WpDashboardSummary extends \FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\BaseRender {

	use SecurityAdminNotRequired;

	public const SLUG = 'render_dashboard_widget';
	public const TEMPLATE = '/wpadmin/components/widget/dashboard_actions_queue.twig';

	/**
	 * @return WpDashboardWidgetData
	 */
	protected function getRenderData() :array {
		$attentionQuery = $this->buildAttentionQuery();
		$isRestricted = $this->isSecurityAdminRestricted();

		return [
			'vars' => [
				'card'    => $isRestricted ? null : $this->buildActionsQueueCardData( $attentionQuery ),
				'pointer' => $isRestricted ? $this->buildPointer( !$attentionQuery[ 'summary' ][ 'is_all_clear' ] ) : null,
			],
		];
	}

	/**
	 * @return WpDashboardWidgetPointer
	 */
	private function buildPointer( bool $hasItems ) :array {
		return [
			'title'      => $hasItems
				? __( 'Items for the Security Admin', 'wp-simple-firewall' )
				: __( 'Nothing waiting', 'wp-simple-firewall' ),
			'summary'    => $hasItems
				? __( 'Shield has items for its Security Admin to review. Only someone with the Security Admin PIN can see them.', 'wp-simple-firewall' )
				: __( 'Nothing is waiting for the Security Admin.', 'wp-simple-firewall' ),
			'href'       => self::con()->plugin_urls->adminHome(),
			'link_label' => __( 'Open Shield', 'wp-simple-firewall' ),
		];
	}

	/**
	 * @param AttentionQuery $attentionQuery
	 * @return ActionsQueueCardData
	 */
	protected function buildActionsQueueCardData( array $attentionQuery ) :array {
		return ( new ActionsQueueCardDataBuilder() )->build( $attentionQuery );
	}

	/**
	 * @return AttentionQuery
	 */
	protected function buildAttentionQuery() :array {
		return self::con()->comps->site_query->attention();
	}

	private function isSecurityAdminRestricted() :bool {
		$con = self::con();
		return $con->comps->sec_admin->isEnabledSecAdmin()
			   && !$con->this_req->is_security_admin;
	}
}
