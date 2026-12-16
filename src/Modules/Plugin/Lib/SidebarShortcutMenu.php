<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\SidebarShortcutUpdate;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ConfigureGoalPanels,
	InvestigateTabs,
	PageImportExport,
	PageReportsLanding
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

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
	 *   choices:array<string,array{label:string,kind_label:string,icon:string,add_label:string}>,
	 *   sharing:bool,
	 *   page:string,
	 *   group:string,
	 *   action:string,
	 *   strings:array<string,string>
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
						'label'      => $item[ 'label' ],
						'kind_label' => $id === $page ? __( 'Whole page', 'wp-simple-firewall' ) : __( 'Current tab', 'wp-simple-firewall' ),
						'icon'       => $this->icon( $item ),
						/* translators: %s is the page or tab name. */
						'add_label'  => \sprintf( __( 'Add shortcut to %s', 'wp-simple-firewall' ), $item[ 'label' ] ),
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
				'title'   => __( 'Shortcuts', 'wp-simple-firewall' ),
				'add'     => __( 'Add shortcut', 'wp-simple-firewall' ),
				'synced'  => __( 'Managed by your master site', 'wp-simple-firewall' ),
				'sharing' => __( 'Shared with connected sites', 'wp-simple-firewall' ),
				'remove'  => __( 'Remove shortcut', 'wp-simple-firewall' ),
				'confirm' => __( 'Remove this shortcut?', 'wp-simple-firewall' ),
				'cancel'  => __( 'Cancel', 'wp-simple-firewall' ),
				'yes'     => __( 'Remove', 'wp-simple-firewall' ),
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

		$investigate = ( new InvestigateTabs() )->build( '' );
		foreach ( $investigate[ 'tabs' ] as $tab ) {
			if ( $tab[ 'key' ] !== InvestigateTabs::LOOKUP ) {
				$items[ 'investigate:'.$tab[ 'key' ] ] = [
					'label'  => $tab[ 'label' ],
					'href'   => $tab[ 'href' ],
					'parent' => $investigate[ 'label' ],
				];
			}
		}
		foreach ( PluginNavs::reportsWorkspaceDefinitions() as $key => $workspace ) {
			$items[ 'reports:'.$key ] = [
				'label'  => $workspace[ 'menu_title' ],
				'href'   => $urls->reportsHome( $key ),
				'parent' => PluginNavs::modeLabel( PluginNavs::MODE_REPORTS ),
			];
		}
		$configure = PluginNavs::modeLabel( PluginNavs::MODE_CONFIGURE );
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
