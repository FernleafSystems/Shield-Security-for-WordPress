<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\SecurityAdminNotRequired;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\NavMenuBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcutMenu;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\ProUpsellDataBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SetupGuideDataBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\PluginNotices\Handler;

class PageAdminPlugin extends BaseRender {

	use SecurityAdminNotRequired;

	public const SLUG = 'page_admin_plugin';
	public const TEMPLATE = '/wpadmin_pages/insights/index.twig';

	protected function getRenderData() :array {
		$con = self::con();
		$route = ( new PageAdminPluginRouteResolver() )->resolve( $this->action_data, $con->isPluginAdmin() );
		$nav = $route[ 'nav' ];
		$subNav = $route[ 'subnav' ];
		$delegateAction = $route[ 'delegate_action' ];
		$delegateActionData = $route[ 'delegate_payload' ];

		return [
			'classes' => [
			],
			'content' => [
				'rendered_page_body' => self::con()->action_router->render(
					$delegateAction::SLUG,
					$delegateActionData
				),
			],
			'flags'   => [
			],
			'imgs'    => [
				'logo_banner' => $con->labels->url_img_pagebanner,
				'logo_small'  => $con->labels->url_img_logo_small,
			],
			'strings' => \array_merge(
				$this->buildAdminShellStrings( $nav, $subNav ),
				[
					'top_page_warnings' => $this->buildTopPageWarnings(),
					'dismiss_notice'    => __( 'Dismiss', 'wp-simple-firewall' ),
				]
			),
			'vars'    => [
				'active_module_settings' => $subNav,
				'nav_sidebar'            => ( new NavMenuBuilder() )->build(),
				'sidebar_shortcuts'      => $nav === PluginNavs::NAV_RESTRICTED ? [] : ( new SidebarShortcutMenu() )->build( $nav, $subNav ),
				'pro_upsell'             => ( new ProUpsellDataBuilder() )->build(),
				'setup_guide'            => ( new SetupGuideDataBuilder() )->build(),
			],
		];
	}

	private function buildAdminShellStrings( string $nav, string $subNav ) :array {
		$pluginName = self::con()->labels->Name;

		return [
			'admin_shell_title'            => sprintf(
				/* translators: %1$s: name of the current page, %2$s: plugin name */
				__( '%1$s - %2$s', 'wp-simple-firewall' ),
				$this->resolveRouteLabel( $nav, $subNav ),
				$pluginName
			),
			/* translators: %s: plugin name */
			'admin_shell_main_label'       => sprintf( __( '%s admin content', 'wp-simple-firewall' ), $pluginName ),
			/* translators: %s: plugin name */
			'admin_shell_sidebar_label'    => sprintf( __( '%s admin sidebar', 'wp-simple-firewall' ), $pluginName ),
			/* translators: %s: plugin name */
			'admin_shell_navigation_label' => sprintf( __( '%s admin navigation', 'wp-simple-firewall' ), $pluginName ),
		];
	}

	private function resolveRouteLabel( string $nav, string $subNav ) :string {
		if ( $nav === PluginNavs::NAV_REPORTS ) {
			$workspace = $this->getTextInputFromActionData( 'workspace' );
			if ( isset( PluginNavs::reportsWorkspaceDefinitions()[ $workspace ] ) ) {
				return PluginNavs::reportsWorkspaceDefinitions()[ $workspace ][ 'page_title' ];
			}
		}
		$navHierarchy = PluginNavs::GetNavHierarchy();
		$navLabel = \trim( (string)( $navHierarchy[ $nav ][ 'name' ] ?? '' ) );
		$routeLabel = \trim( (string)( $navHierarchy[ $nav ][ 'sub_navs' ][ $subNav ][ 'label' ] ?? '' ) );

		return empty( $routeLabel ) ? $navLabel : $routeLabel;
	}

	protected function buildTopPageWarnings() :array {
		return \array_filter(
			( new Handler() )->build(),
			function ( array $issue ) {
				return \in_array( 'shield_admin_top_page', $issue[ 'locations' ] );
			}
		);
	}
}
