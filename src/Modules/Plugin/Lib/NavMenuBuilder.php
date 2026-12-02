<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas\ZoneComponentConfig;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Constants;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\ActionsQueueItemIcons;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Component\Modules\ModuleIntegrations;
use FernleafSystems\Wordpress\Services\Services;

/**
 * @phpstan-type SidebarBadge array{text:string,status:string}
 * @phpstan-type SidebarLicenseItem array{
 *   slug:string,
 *   title:string,
 *   subtitle:string,
 *   img:string,
 *   href:string,
 *   is_action:bool,
 *   classes:list<string>,
 *   id:string,
 *   active:bool,
 *   sub_items:list<array<string,mixed>>,
 *   target:string,
 *   data:array<string,mixed>,
 *   badge:array{}|SidebarBadge
 * }
 * @phpstan-type ActionsSummary array{total_items:int,severity:string,critical_items:int,warning_items:int}
 */
class NavMenuBuilder {

	use PluginControllerConsumer;

	/**
	 * @return array{
	 *   navigation_links:list<array<string,mixed>>,
	 *   task_guide:array{graph_json:string},
	 *   task_guide_item:array<string,mixed>,
	 *   tool_items:list<array<string,mixed>>,
	 *   home_license_item:SidebarLicenseItem|null,
	 *   home_live_monitor_item:array<string,mixed>|null,
	 *   home_connect_title:string,
	 *   home_connect_items:list<array<string,mixed>>
	 * }
	 */
	public function build() :array {
		$mode = $this->resolveCurrentMode();
		$actionsSummary = $this->getActionsQueueSummary();
		$navigationLinks = $this->normalizeItems( $this->buildNavigationLinks( $mode, $actionsSummary ) );
		$taskGuideGraph = ( new TaskGuideDataBuilder() )->buildGraph();
		$taskGuideItem = $this->normalizeItems( [ $this->buildTaskGuideItem() ] )[ 0 ];
		$taskGuideData = [
			'graph_json' => \json_encode( $taskGuideGraph, \JSON_THROW_ON_ERROR ),
		];

		if ( empty( $mode ) ) {
			$connect = $this->buildHomeConnectItems();

			return [
				'navigation_links'   => $navigationLinks,
				'task_guide'        => $taskGuideData,
				'task_guide_item'   => $taskGuideItem,
				'tool_items'         => [],
				'home_license_item'  => $this->normalizeItems( [ $this->buildHomeLicenseItem() ] )[ 0 ],
				'home_live_monitor_item' => $this->inav() === PluginNavs::NAV_DASHBOARD
					? $this->normalizeItems( [ $this->buildLiveMonitorItem() ] )[ 0 ]
					: null,
				'home_connect_title' => $connect[ 'title' ],
				'home_connect_items' => $this->normalizeItems( $connect[ 'items' ] ),
			];
		}

		return [
			'navigation_links'   => $navigationLinks,
			'task_guide'        => $taskGuideData,
			'task_guide_item'   => $taskGuideItem,
			'tool_items'         => $this->normalizeItems( $this->toolsForMode( $mode ) ),
			// On the free plan the way to Pro is on every main page, not only the dashboard.
			'home_license_item'  => self::con()->isPremiumActive() ? null : $this->normalizeItems( [ $this->buildHomeLicenseItem() ] )[ 0 ],
			'home_live_monitor_item' => null,
			'home_connect_title' => '',
			'home_connect_items' => [],
		];
	}

	/**
	 * @param ActionsSummary $actionsSummary
	 * @return list<array<string,mixed>>
	 */
	private function buildNavigationLinks( string $currentMode, array $actionsSummary ) :array {
		$items = [ [
			'id'           => 'dashboard',
			'slug'         => PluginNavs::NAV_DASHBOARD,
			'kind'         => 'dashboard',
			'route'        => [
				'nav'    => PluginNavs::NAV_DASHBOARD,
				'subnav' => PluginNavs::SUBNAV_DASHBOARD_OVERVIEW,
			],
			'title'        => __( 'Dashboard', 'wp-simple-firewall' ),
			'img'          => self::con()->svgs->iconClass( 'house-door' ),
			'href'         => self::con()->plugin_urls->adminHome(),
			'active'       => $this->inav() === PluginNavs::NAV_DASHBOARD
				&& $this->subnav() === PluginNavs::SUBNAV_DASHBOARD_OVERVIEW,
			'divider_after'=> false,
		] ];
		foreach ( PluginNavs::allOperatorModes() as $mode ) {
			$entry = PluginNavs::defaultEntryForMode( $mode );
			$item = [
				'id'           => $mode,
				'slug'         => 'mode-'.$mode,
				'kind'         => 'operator_mode',
				'mode'         => $mode,
				'route'        => [
					'nav'    => $entry[ 'nav' ],
					'subnav' => $entry[ 'subnav' ],
				],
				'title'        => PluginNavs::modeLabel( $mode ),
				'img'          => $this->modeIconClass( $mode ),
				'href'         => self::con()->plugin_urls->adminTopNav( $entry[ 'nav' ], $entry[ 'subnav' ] ),
				'active'       => !empty( $currentMode ) && $currentMode === $mode,
				'classes'      => [ 'mode-item-link' ],
				'divider_after'=> $mode === PluginNavs::MODE_ACTIONS,
			];
			if ( $mode === PluginNavs::MODE_ACTIONS ) {
				$queue = $this->buildActionsQueueState( $actionsSummary );
				$item[ 'data' ] = [
					'queue-status' => $queue[ 'status' ],
				];
				$item[ 'badges' ] = $queue[ 'badges' ];
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * A mode's icon as its sidebar item shows it, for anywhere else that names the mode alongside the sidebar: the
	 * Actions Queue's follows the queue's state.
	 */
	public function modeIconClass( string $mode ) :string {
		return $mode === PluginNavs::MODE_ACTIONS
			? $this->buildActionsQueueNavState()[ 'icon_class' ]
			: self::con()->svgs->iconClass( PluginNavs::modeIcon( $mode ) );
	}

	/**
	 * The Actions Queue item's colour, icon and counts, for the sidebar as it renders and for the queue to
	 * refresh them in place as items are ignored or fixed.
	 * @return array{status:string,icon_class:string,badges:list<array{text:string,status:string,label:string}>}
	 */
	public function buildActionsQueueNavState() :array {
		return $this->buildActionsQueueState( $this->getActionsQueueSummary() );
	}

	/**
	 * The item takes the icon and colour of its most severe item. It has one count per severity, so
	 * critical items aren't overstated by the to-dos beside them. Everything that isn't critical is a to-do:
	 * something to review in time, never called a warning.
	 * @param ActionsSummary $actionsSummary
	 * @return array{status:string,icon_class:string,badges:list<array{text:string,status:string,label:string}>}
	 */
	private function buildActionsQueueState( array $actionsSummary ) :array {
		$status = $actionsSummary[ 'total_items' ] > 0 ? $actionsSummary[ 'severity' ] : 'good';
		return [
			'status'     => $status,
			'icon_class' => ( new ActionsQueueItemIcons() )->iconClassForQueueStatus( $status ),
			'badges' => \array_values( \array_filter( [
				[
					'text'   => (string)$actionsSummary[ 'critical_items' ],
					'status' => 'critical',
					/* translators: %s: number of critical items */
					'label'  => \sprintf( _n( '%s critical item', '%s critical items', $actionsSummary[ 'critical_items' ], 'wp-simple-firewall' ), $actionsSummary[ 'critical_items' ] ),
				],
				[
					'text'   => (string)$actionsSummary[ 'warning_items' ],
					'status' => 'warning',
					/* translators: %s: number of to-do items */
					'label'  => \sprintf( _n( '%s to-do', '%s to-dos', $actionsSummary[ 'warning_items' ], 'wp-simple-firewall' ), $actionsSummary[ 'warning_items' ] ),
				],
			], fn( array $badge ) :bool => $badge[ 'text' ] !== '0' ) ),
		];
	}

	private function buildTaskGuideItem() :array {
		return [
			'id'           => 'task_guide',
			'slug'         => 'task-guide',
			'kind'         => 'task_guide',
			'title'        => __( 'Guide Me', 'wp-simple-firewall' ),
			'img'          => self::con()->svgs->iconClass( 'question-circle' ),
			'href'         => '',
			'is_action'    => true,
			'active'       => false,
			'classes'      => [ 'sidebar-task-guide-link' ],
		];
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private function toolsForMode( string $mode ) :array {
		switch ( $mode ) {
			case PluginNavs::MODE_ACTIONS:
				$items = $this->buildStaticToolItemsForMode( PluginNavs::MODE_ACTIONS );
				break;

			case PluginNavs::MODE_INVESTIGATE:
				$items = $this->buildStaticToolItemsForMode( PluginNavs::MODE_INVESTIGATE );
				break;

			case PluginNavs::MODE_CONFIGURE:
				$items = $this->buildConfigureTools();
				break;

			case PluginNavs::MODE_REPORTS:
			default:
				$items = [];
				break;
		}
		return $items;
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private function buildConfigureTools() :array {
		$toolItemsById = [];
		foreach ( StaticToolDefinitions::forMode( PluginNavs::MODE_CONFIGURE ) as $definition ) {
			$toolItemsById[ $definition[ 'id' ] ] = $this->buildToolItemFromDefinition( $definition );
		}

		// Integrations has a Configure topic of its own, which opens in a side panel.
		$toolItemsById[ 'tool_integrations' ] = [
			'slug'      => PluginNavs::NAV_TOOLS.'-integrations',
			'title'     => __( 'Integrations', 'wp-simple-firewall' ),
			'img'       => self::con()->svgs->iconClass( 'puzzle' ),
			'classes'   => [ 'zone_component_action' ],
			'data'      => [
				'zone_component_action' => ZoneComponentConfig::SLUG,
				'zone_component_slug'   => ModuleIntegrations::Slug(),
				'configure_panel'       => 'integrations:integrations',
			],
			'is_action' => true,
		];

		$toolItemsById[ 'tool_central' ] = $this->buildToolItem(
			PluginNavs::NAV_TOOLS.'-'.PluginNavs::SUBNAV_TOOLS_CENTRAL,
			__( 'Shield Central', 'wp-simple-firewall' ),
			'link-45deg',
			self::con()->plugin_urls->adminTopNav( PluginNavs::NAV_TOOLS, PluginNavs::SUBNAV_TOOLS_CENTRAL ),
			$this->isCurrentRoute( PluginNavs::NAV_TOOLS, PluginNavs::SUBNAV_TOOLS_CENTRAL )
		);

		// The setup guide opens in place when it's on the page, or by its link.
		$toolItemsById[ 'tool_guidedsetup' ][ 'data' ] = [ 'setup-guide-open' => '1' ];

		// Configure sidebar mixes route links and zone offcanvas actions, so final UI order lives here.
		return \array_map(
			function ( string $toolId ) use ( $toolItemsById ) :array {
				if ( !isset( $toolItemsById[ $toolId ] ) ) {
					throw new \LogicException( sprintf( 'Missing configure sidebar tool definition: %s', $toolId ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-contract check on plugin-defined menu items: never shown by Shield (AJAX actions log it and answer generically).
				}
				return $toolItemsById[ $toolId ];
			},
			$this->configureToolOrder()
		);
	}

	/**
	 * @return list<string>
	 */
	private function configureToolOrder() :array {
		return \array_merge(
			[
				'tool_rules_manage',
				'tool_rules_build',
				'tool_lockdown',
				'tool_importexport',
				'tool_whitelabel',
				'tool_loginhide',
				'tool_integrations',
			],
			// Shield Central is listed only where linking is switched on.
			self::con()->comps->central->isEnabled() ? [ 'tool_central' ] : [],
			[
				'tool_guidedsetup',
				'tool_debug',
			]
		);
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private function buildStaticToolItemsForMode( string $mode ) :array {
		return \array_map(
			fn( array $definition ) :array => $this->buildToolItemFromDefinition( $definition ),
			StaticToolDefinitions::forMode( $mode )
		);
	}

	/**
	 * @param array{
	 *   id:string,
	 *   title:string,
	 *   icon:string,
	 *   nav:string,
	 *   subnav:string,
	 *   href?:string
	 * } $definition
	 */
	private function buildToolItemFromDefinition( array $definition ) :array {
		// A tool with a link of its own isn't a page, so it's never the page being shown.
		$hasOwnLink = isset( $definition[ 'href' ] );
		return $this->buildToolItem(
			$definition[ 'nav' ].'-'.$definition[ 'subnav' ],
			$definition[ 'title' ],
			$definition[ 'icon' ],
			$definition[ 'href' ] ?? self::con()->plugin_urls->adminTopNav( $definition[ 'nav' ], $definition[ 'subnav' ] ),
			!$hasOwnLink && $this->isCurrentRoute( $definition[ 'nav' ], $definition[ 'subnav' ] )
		);
	}

	/**
	 * @return array{
	 *   slug:string,
	 *   title:string,
	 *   subtitle:string,
	 *   img:string,
	 *   href:string,
	 *   active:bool,
	 *   classes:list<string>,
	 *   badge:array{}|SidebarBadge
	 * }
	 */
	private function buildHomeLicenseItem() :array {
		$con = self::con();
		$isPro = $con->isPremiumActive();

		return [
			'slug'    => PluginNavs::NAV_LICENSE,
			// On the free plan this is the way to Pro, so it says so plainly and stands out.
			'title'   => $isPro ? __( 'Shield Pro License', 'wp-simple-firewall' ) : __( 'Upgrade to Shield Pro', 'wp-simple-firewall' ),
			'subtitle'=> $isPro ? __( 'Supercharged Security', 'wp-simple-firewall' ) : __( 'See everything Pro adds', 'wp-simple-firewall' ),
			'img'     => $con->svgs->iconClass( 'award' ),
			'href'    => $con->plugin_urls->licenseCheck(),
			'active'  => $this->inav() === PluginNavs::NAV_LICENSE,
			'classes' => $isPro ? [ 'sidebar-license-link' ] : [ 'sidebar-license-link', 'is-free-plan' ],
			'badge'   => $isPro ? [
				'text'   => 'PRO',
				'status' => 'good',
			] : [],
		];
	}

	private function buildLiveMonitorItem() :array {
		return [
			'slug'    => 'live_monitor',
			'title'   => __( 'Live Monitor', 'wp-simple-firewall' ),
			'img'     => self::con()->svgs->iconClass( 'broadcast' ),
			'is_action' => true,
			'classes' => [ 'sidebar-live-monitor-launch' ],
			'data'    => [
				'live-monitor-launch' => '1',
			],
		];
	}

	/**
	 * @return array{title:string,items:list<array<string,mixed>>}
	 */
	private function buildHomeConnectItems() :array {
		if ( self::con()->comps->whitelabel->isEnabled() ) {
			return [
				'title' => '',
				'items' => [],
			];
		}

		$connectMeta = $this->connectMetaItem();
		return [
			'title' => $connectMeta[ 'title' ],
			'items' => $connectMeta[ 'sub_items' ],
		];
	}

	/**
	 * @return array{
	 *   slug:string,
	 *   title:string,
	 *   img:string,
	 *   sub_items:list<array{slug:string,title:string,img:string,href:string,target:string}>
	 * }
	 */
	private function connectMetaItem() :array {
		$links = new ExternalLinks();
		return [
			'slug'      => 'meta-connect',
			'title'     => __( 'Connect', 'wp-simple-firewall' ),
			'img'       => self::con()->svgs->iconClass( 'box-arrow-up-right' ),
			'sub_items' => [
				[
					'slug'   => 'connect-home',
					'title'  => __( 'Shield Home', 'wp-simple-firewall' ),
					'img'    => self::con()->svgs->iconClass( 'house-door' ),
					'href'   => $links->url( ExternalLinks::HOME ),
					'target' => '_blank',
				],
				[
					'slug'   => 'connect-facebook',
					'title'  => __( 'Facebook Group', 'wp-simple-firewall' ),
					'img'    => self::con()->svgs->iconClass( 'facebook' ),
					'href'   => $links->url( ExternalLinks::FACEBOOK_GROUP ),
					'target' => '_blank',
				],
				[
					'slug'   => 'connect-helpdesk',
					'title'  => __( 'Help Desk', 'wp-simple-firewall' ),
					'img'    => self::con()->svgs->iconClass( 'life-preserver' ),
					'href'   => $links->url( ExternalLinks::HELPDESK ),
					'target' => '_blank',
				],
				[
					'slug'   => 'connect-newsletter',
					'title'  => __( 'Newsletter', 'wp-simple-firewall' ),
					'img'    => self::con()->svgs->iconClass( 'envelope-paper' ),
					'href'   => $links->url( ExternalLinks::NEWSLETTER ),
					'target' => '_blank',
				],
			],
		];
	}

	/**
	 * @return ActionsSummary
	 */
	private function getActionsQueueSummary() :array {
		try {
			return $this->buildActionsQueueSummaryContract();
		}
		catch ( \Throwable $e ) {
			return [
				'total_items'    => 0,
				'severity'       => 'good',
				'critical_items' => 0,
				'warning_items'  => 0,
			];
		}
	}

	/**
	 * @return ActionsSummary
	 */
	protected function buildActionsQueueSummaryContract() :array {
		$siteQuery = self::con()->comps->site_query;
		$summary = $siteQuery->attention()[ 'summary' ];
		$counts = $siteQuery->attentionCounts();
		return [
			'total_items'    => $summary[ 'total' ],
			'severity'       => $summary[ 'severity' ],
			'critical_items' => $counts[ 'critical' ],
			'warning_items'  => $counts[ 'todo' ],
		];
	}

	private function buildToolItem( string $slug, string $title, string $icon, string $href, bool $active ) :array {
		return [
			'slug'   => $slug,
			'title'  => $title,
			'img'    => self::con()->svgs->iconClass( $icon ),
			'href'   => $href,
			'active' => $active,
		];
	}

	private function isCurrentRoute( string $nav, string $subnav = '' ) :bool {
		return $this->inav() === $nav && $this->subnav() === $subnav;
	}

	private function normalizeItems( array $items ) :array {
		$isSecAdmin = self::con()->isPluginAdmin();
		return \array_values( \array_map(
			fn( array $item ) :array => $this->normalizeItem( $item, $isSecAdmin ),
			$items
		) );
	}

	private function normalizeItem( array $item, bool $isSecAdmin ) :array {
		$item = Services::DataManipulation()->mergeArraysRecursive( [
			'slug'      => 'no-slug',
			'title'     => __( 'NO TITLE', 'wp-simple-firewall' ),
			'href'      => '',
			'is_action' => false,
			'classes'   => [],
			'id'        => '',
			'active'    => false,
			'sub_items' => [],
			'target'    => '',
			'data'      => [],
			'badge'     => [],
			'badges'    => [],
			'kind'      => '',
			'mode'      => '',
			'route'     => [],
		], $item );

		$item[ 'is_action' ] = (bool)$item[ 'is_action' ];
		if ( $item[ 'is_action' ] ) {
			$item[ 'href' ] = '';
			$item[ 'target' ] = '';
		}

		if ( empty( $item[ 'sub_items' ] ) ) {
			if ( !$item[ 'is_action' ] && \trim( (string)$item[ 'href' ] ) === '' ) {
				throw new \LogicException( sprintf( 'Sidebar link item requires a non-empty href: %s', $item[ 'slug' ] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-contract check on plugin-defined menu items: never shown by Shield (AJAX actions log it and answer generically).
			}
			$item[ 'classes' ][] = 'body_content_link';
		}
		else {
			$item[ 'sub_items' ] = \array_values( \array_map( function ( $sub ) use ( $isSecAdmin ) {
				$sub = Services::DataManipulation()->mergeArraysRecursive( [
					'slug'      => 'no-slug',
					'title'     => __( 'NO TITLE', 'wp-simple-firewall' ),
					'href'      => '',
					'is_action' => false,
					'active'    => false,
					'classes'   => [],
					'data'      => [],
					'target'    => '',
				], $sub );
				$sub[ 'is_action' ] = (bool)$sub[ 'is_action' ];
				if ( $sub[ 'is_action' ] ) {
					$sub[ 'href' ] = '';
					$sub[ 'target' ] = '';
				}
				if ( !$sub[ 'is_action' ] && \trim( (string)$sub[ 'href' ] ) === '' ) {
					throw new \LogicException( sprintf( 'Sidebar sub-link item requires a non-empty href: %s', $sub[ 'slug' ] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-contract check on plugin-defined menu items: never shown by Shield (AJAX actions log it and answer generically).
				}
				if ( $sub[ 'active' ] ) {
					$sub[ 'classes' ][] = 'active';
				}
				if ( !$isSecAdmin ) {
					$sub[ 'classes' ][] = 'disabled';
				}
				$sub[ 'classes' ] = \array_values( \array_unique( \array_filter( $sub[ 'classes' ] ) ) );
				return $sub;
			}, $item[ 'sub_items' ] ) );

			if ( !$item[ 'active' ] ) {
				$item[ 'active' ] = \count( \array_filter( $item[ 'sub_items' ], fn( array $sub ) :bool => (bool)( $sub[ 'active' ] ?? false ) ) ) > 0;
			}
		}

		if ( $item[ 'active' ] ) {
			$item[ 'classes' ][] = 'active';
		}
		if ( !$isSecAdmin ) {
			$item[ 'classes' ][] = 'disabled';
		}

		$item[ 'classes' ] = \array_values( \array_unique( \array_filter( $item[ 'classes' ] ) ) );
		return $item;
	}

	private function resolveCurrentMode() :string {
		$nav = $this->inav();
		if ( empty( $nav ) ) {
			return '';
		}

		$subNav = $this->subnav();
		if ( $nav === PluginNavs::NAV_DASHBOARD && $subNav === PluginNavs::SUBNAV_DASHBOARD_OVERVIEW ) {
			return '';
		}

		return PluginNavs::modeForRoute( $nav, $subNav );
	}

	private function inav() :string {
		return (string)Services::Request()->query( Constants::NAV_ID );
	}

	private function subnav() :string {
		return (string)Services::Request()->query( Constants::NAV_SUB_ID );
	}
}
