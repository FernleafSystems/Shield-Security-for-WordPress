<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\SidebarShortcutUpdate;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ActionsQueueLandingSectionsBuilder,
	ConfigureGoalPanels,
	InvestigateTabs,
	PageImportExport,
	PageReportsLanding
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Utilities\URL;

/**
 * Only lasting Shield destinations belong here. Resolve labels and links on the receiving site, never
 * from the browser's URL, which can contain a particular IP, user, invitation or temporary action.
 *
 * @phpstan-type Destination array{label:string,href:string,parent:string}
 */
class SidebarShortcutMenu {

	use PluginControllerConsumer;

	/**
	 * @return array{
	 *   items:string,
	 *   choices:array<string,array{label:string,kind_label:string,icon:string,add_label:string,choose_label:string}>,
	 *   sharing:bool,
	 *   page:string,
	 *   group:string,
	 *   action:string,
	 *   strings:array{
	 *     title:string,add:string,saved:string,disabled:string,synced:string,
	 *     sharing:string,remove:string,confirm:string,no:string,yes:string
	 *   }
	 * }
	 */
	public function build( string $nav, string $subNav ) :array {
		$destinations = $this->destinations();
		$canEdit = self::con()->this_req->is_security_admin;
		$page = $nav.':'.$subNav;
		$group = '';
		if ( $nav === PluginNavs::NAV_TOOLS && $subNav === PluginNavs::SUBNAV_TOOLS_IMPORT ) {
			$group = 'import';
		}
		elseif ( PluginNavs::isModeLandingRoute( $nav, $subNav ) || PluginNavs::modeForNav( $nav ) === PluginNavs::MODE_INVESTIGATE ) {
			$group = PluginNavs::modeForNav( $nav );
		}
		$choices = [];
		if ( $canEdit ) {
			foreach ( $destinations as $id => $item ) {
				if ( $id === $page || ( $item[ 'parent' ] !== '' && \strpos( $id, $group.':' ) === 0 ) ) {
					$choices[ $id ] = [
						'label'        => $item[ 'label' ],
						'kind_label'   => $id === $page ? __( 'Whole page', 'wp-simple-firewall' ) : __( 'Current tab', 'wp-simple-firewall' ),
						'icon'         => $this->icon( $item ),
						/* translators: %s is the page or tab name. */
						'add_label'    => \sprintf( __( 'Add shortcut to %s', 'wp-simple-firewall' ), $item[ 'label' ] ),
						'choose_label' => $id !== $page && isset( $destinations[ $page ] )
							? \sprintf(
								/* translators: %1$s: page name, %2$s: tab name. */
								__( 'Add shortcut to %1$s or %2$s', 'wp-simple-firewall' ),
								$destinations[ $page ][ 'label' ],
								$item[ 'label' ]
							)
							: '',
					];
				}
			}
		}
		return [
			'items'   => (string)\wp_json_encode( $this->items( $destinations ) ),
			'choices' => $choices,
			'sharing' => $canEdit && self::con()->comps->import_export->sharesSidebarShortcuts(),
			'page'    => $page,
			'group'   => $group,
			'action'  => $canEdit ? ActionData::BuildJson( SidebarShortcutUpdate::class ) : '',
			'strings' => [
				'title'    => __( 'Shortcuts', 'wp-simple-firewall' ),
				'add'      => __( 'Add shortcut', 'wp-simple-firewall' ),
				'saved'    => __( 'This shortcut already exists.', 'wp-simple-firewall' ),
				'disabled' => !$canEdit
					? __( 'Only Security Admins can add shortcuts.', 'wp-simple-firewall' )
					: ( $nav === PluginNavs::NAV_DASHBOARD
						? __( 'Shortcuts are unavailable on top-level pages.', 'wp-simple-firewall' )
						: __( 'No shortcut is available for this view.', 'wp-simple-firewall' ) ),
				'synced'   => __( 'Managed by your master site', 'wp-simple-firewall' ),
				'sharing'  => __( 'Shared with connected sites', 'wp-simple-firewall' ),
				'remove'   => __( 'Remove shortcut', 'wp-simple-firewall' ),
				'confirm'  => __( 'Remove this shortcut?', 'wp-simple-firewall' ),
				'no'       => __( 'No', 'wp-simple-firewall' ),
				'yes'      => __( 'Yes', 'wp-simple-firewall' ),
			],
		];
	}

	/**
	 * @param array<string,Destination> $destinations
	 * @return list<array{id:string,label:string,href:string,parent:string,icon:string,synced:bool}>
	 */
	public function items( array $destinations ) :array {
		$store = new SidebarShortcuts();
		$synced = $store->synced();
		$items = [];
		foreach ( \array_unique( \array_merge( $store->local(), $synced ) ) as $id ) {
			if ( isset( $destinations[ $id ] ) ) {
				$items[] = $destinations[ $id ] + [
					'id'     => $id,
					'icon'   => $this->icon( $destinations[ $id ] ),
					'synced' => \in_array( $id, $synced, true ),
				];
			}
		}
		return $items;
	}

	/** @param Destination $destination */
	private function icon( array $destination ) :string {
		return $destination[ 'parent' ] === '' ? 'bi-window' : 'bi-segmented-nav';
	}

	/** @return array<string,Destination> */
	public function destinations() :array {
		$con = self::con();
		$urls = $con->plugin_urls;
		$items = [];
		foreach ( StaticToolDefinitions::all() as $tool ) {
			if ( $tool[ 'id' ] === 'tool_central' && !$con->comps->central->isEnabled() ) {
				continue;
			}
			$nav = $tool[ 'nav' ];
			$sub = $tool[ 'subnav' ];
			// Never duplicate the fixed navigation or a tool already represented by an Investigate tab.
			if ( isset( $tool[ 'href' ] ) || $nav === PluginNavs::NAV_DASHBOARD
				|| PluginNavs::isModeLandingRoute( $nav, $sub ) || InvestigateTabs::forRoute( $nav, $sub ) !== '' ) {
				continue;
			}
			$items[ $nav.':'.$sub ] = [
				'label'  => $tool[ 'title' ],
				'href'   => $urls->adminTopNav( $nav, $sub ),
				'parent' => '',
			];
		}

		$import = $items[ PluginNavs::NAV_TOOLS.':'.PluginNavs::SUBNAV_TOOLS_IMPORT ];
		foreach ( PageImportExport::tabs() as $key => $tab ) {
			if ( $tab[ 'is_available' ] ) {
				$items[ 'import:'.$key ] = [
					'label'  => $tab[ 'label' ],
					'href'   => $import[ 'href' ].'#'.$tab[ 'tab_id' ],
					'parent' => $import[ 'label' ],
				];
			}
		}

		$queue = $urls->actionsQueueScans( '' );
		foreach ( ActionsQueueLandingSectionsBuilder::tabLabels() as $key => $label ) {
			$items[ 'actions:'.$key ] = [
				'label'  => $label,
				'href'   => URL::Build( $queue, [ 'aq_section' => $key ] ),
				'parent' => PluginNavs::modeLabel( PluginNavs::MODE_ACTIONS ),
			];
		}

		$investigate = ( new InvestigateTabs() )->build( '' );
		foreach ( $investigate[ 'tabs' ] as $tab ) {
			$items[ 'investigate:'.$tab[ 'key' ] ] = [
				'label'  => $tab[ 'label' ],
				'href'   => $tab[ 'href' ],
				'parent' => $investigate[ 'label' ],
			];
		}
		foreach ( PluginNavs::reportsWorkspaceDefinitions() as $key => $workspace ) {
			$items[ 'reports:'.$key ] = [
				'label'  => $workspace[ 'menu_title' ],
				'href'   => $urls->reportsHome( $key ),
				'parent' => PluginNavs::modeLabel( PluginNavs::MODE_REPORTS ),
			];
		}
		$configure = PluginNavs::modeLabel( PluginNavs::MODE_CONFIGURE );
		$items[ 'configure:search' ] = [
			'label'  => __( 'Search', 'wp-simple-firewall' ),
			'href'   => $urls->configureHome(),
			'parent' => $configure,
		];
		foreach ( ConfigureGoalPanels::labels()[ 'goals' ] as $key => $goal ) {
			if ( $key !== PageReportsLanding::SETTINGS_GOAL ) {
				$items[ 'configure:'.$key ] = [
					'label'  => $goal[ 'tab' ],
					'href'   => $urls->configureHome( $key ),
					'parent' => $configure,
				];
			}
		}
		$items[ 'configure:protection_level' ] = [
			'label'  => __( 'Protection level', 'wp-simple-firewall' ),
			'href'   => $urls->protectionLevel(),
			'parent' => $configure,
		];
		return $items;
	}
}
