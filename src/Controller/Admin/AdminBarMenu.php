<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Admin;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Enum\EnumDashboardDisplay;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\UserManagement\Lib\Session\FindSessions;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\URL;

/**
 * @phpstan-type AdminBarItem array{
 *   id:string,
 *   title:string,
 *   href?:string,
 *   parent?:string
 * }
 * @phpstan-type AdminBarGroup array{
 *   title:string,
 *   href:string,
 *   items:list<AdminBarItem>,
 *   id?:string,
 *   parent?:string
 * }
 */
class AdminBarMenu {

	use PluginControllerConsumer;
	use ExecOnce;

	/**
	 * Above this a counter shows "99+", so the bar never carries a large number.
	 */
	private const COUNTER_MAX = 99;

	protected function canRun() :bool {
		$con = self::con();
		return !$con->this_req->is_force_off
			   && !$con->this_req->wp_is_ajax
			   && $con->isValidAdminArea()
			   && Services::WpUsers()->isUserAdmin()
			   // The site's "dashboard_display" setting is the filter's default, so the filter has the final say either way.
			   && (bool)apply_filters( 'shield/show_admin_bar_menu', $con->comps->opts_lookup->showsInDashboard( EnumDashboardDisplay::ADMIN_BAR ) );
	}

	protected function run() {
		// @phpstan-ignore return.void
		add_action( 'admin_bar_menu', fn( $adminBar ) => $adminBar instanceof \WP_Admin_Bar ? $this->createAdminBarMenu( $adminBar ) : null, 100 );
	}

	private function createAdminBarMenu( \WP_Admin_Bar $adminBar ) :void {

		$con = self::con();
		$canSeeDetails = $con->isPluginAdmin();
		$isPluginAdminPageRequest = $con->isPluginAdminPageRequest();
		$scanCounts = $this->scanCounts();
		$groups = $canSeeDetails ? $this->buildDetailGroups( $scanCounts, $isPluginAdminPageRequest ) : [];

		$subNodeGroupsToAdd = [];
		$topNodeID = $con->prefix( 'adminbarmenu' );

		foreach ( $groups as $key => $group ) {

			$group[ 'id' ] = $con->prefix( 'adminbarmenu-sub'.$key );
			foreach ( $group[ 'items' ] as $item ) {
				$item[ 'parent' ] = $group[ 'id' ];
				$this->addAdminBarNode( $adminBar, $item );
			}

			unset( $group[ 'items' ] );
			$group[ 'parent' ] = $topNodeID;
			$subNodeGroupsToAdd[] = $group;
		}

		$adminBar->add_node( [
			'id'    => $topNodeID,
			'title' => sprintf(
				'%s %s',
				$con->labels->Name,
				$this->topCounterMarkup( $scanCounts, $canSeeDetails && $isPluginAdminPageRequest )
			),
			'href'  => $con->plugin_urls->actionsQueueScans()
		] );

		foreach ( $subNodeGroupsToAdd as $nodeGroup ) {
			$this->addAdminBarNode( $adminBar, $nodeGroup );
		}
	}

	/**
	 * @param array<string,int> $scanCounts
	 * @return list<AdminBarGroup>
	 */
	private function buildDetailGroups( array $scanCounts, bool $isPluginAdminPageRequest ) :array {
		return \array_values( \array_filter( [
			$this->hackGuard( $scanCounts ),
			$isPluginAdminPageRequest ? $this->users() : null,
		] ) );
	}

	/**
	 * The Actions Queue's scan findings, each as the queue counts it, and kept with the site's status, so the bar
	 * works nothing out on most admin pages.
	 * @return array<string,int> count for each kind of finding the bar lists, in the order it lists them
	 */
	private function scanCounts() :array {
		$rowCounts = \array_column( self::con()->comps->site_query->scanState()[ 'rows' ], 'count', 'key' );
		$counts = [];
		foreach ( \array_keys( $this->hackGuardItemDefinitions() ) as $key ) {
			$counts[ $key ] = (int)( $rowCounts[ $key ] ?? 0 );
		}
		return $counts;
	}

	/**
	 * @param array<string,int> $scanCounts
	 * @return AdminBarGroup|null
	 */
	private function hackGuard( array $scanCounts ) :?array {
		$total = (int)\array_sum( $scanCounts );
		if ( $total < 1 ) {
			return null;
		}

		return [
			'title' => sprintf(
				'%s %s', esc_html__( 'Scan Results', 'wp-simple-firewall' ),
				$this->counterMarkup( $this->formatCounterLabel( $total ), 'shield-counter--issue', 'total' )
			),
			'href'  => self::con()->plugin_urls->actionsQueueScans(),
			'items' => $this->buildHackGuardItems( $scanCounts ),
		];
	}

	/**
	 * @param array<string,int> $scanCounts
	 * @return list<AdminBarItem>
	 */
	private function buildHackGuardItems( array $scanCounts ) :array {
		$items = [];
		$con = self::con();

		foreach ( $this->hackGuardItemDefinitions() as $key => $definition ) {
			$count = $scanCounts[ $key ];
			if ( $count < 1 ) {
				continue;
			}

			$items[] = [
				'id'    => $con->prefix( 'problems-scan-'.$definition[ 'suffix' ] ),
				'title' => $definition[ 'label' ].$this->counterMarkup( $this->formatCounterLabel( $count ), 'shield-counter--issue', $key ),
				// Straight to that problem in the Actions Queue, which opens and highlights it.
				'href'  => URL::Build( $con->plugin_urls->actionsQueueScans(), [ 'aq_focus' => $definition[ 'queue_kind' ] ] ),
			];
		}

		return $items;
	}

	/**
	 * Keyed by the Actions Queue's scan row for each.
	 * @return array<string,array{suffix:string,label:string,queue_kind:string}>
	 */
	private function hackGuardItemDefinitions() :array {
		return [
			'malware'           => [
				'suffix'     => 'malware',
				'label'      => esc_html__( 'Potential Malware', 'wp-simple-firewall' ),
				'queue_kind' => 'malware',
			],
			'wp_files'          => [
				'suffix'     => 'wp',
				'label'      => esc_html__( 'WordPress Core Files', 'wp-simple-firewall' ),
				'queue_kind' => 'wordpress',
			],
			'plugin_files'      => [
				'suffix'     => 'plugin',
				'label'      => esc_html__( 'Plugins With Changed Files', 'wp-simple-firewall' ),
				'queue_kind' => 'plugins',
			],
			'theme_files'       => [
				'suffix'     => 'theme',
				'label'      => esc_html__( 'Themes With Changed Files', 'wp-simple-firewall' ),
				'queue_kind' => 'themes',
			],
			'file_locker'       => [
				'suffix'     => 'file-locker',
				'label'      => esc_html__( 'Locked Files', 'wp-simple-firewall' ),
				'queue_kind' => 'file_locker',
			],
			'abandoned'         => [
				'suffix'     => 'apc',
				'label'      => esc_html__( 'Abandoned Plugins', 'wp-simple-firewall' ),
				'queue_kind' => 'abandoned',
			],
			'vulnerable_assets' => [
				'suffix'     => 'wpv',
				'label'      => esc_html__( 'Vulnerable Plugins & Themes', 'wp-simple-firewall' ),
				'queue_kind' => 'vulnerabilities',
			],
		];
	}

	/**
	 * The counts beside the plugin's name. On the plugin's own pages they're the sidebar's: critical issues and
	 * to-dos side by side, each only when there are any, so putting one right takes its count away rather than
	 * swapping it for the other. Elsewhere in the admin it's the count of scan findings, kept with the site's status
	 * so that it's ready without working out the rest on every page.
	 * @param array<string,int> $scanCounts
	 */
	private function topCounterMarkup( array $scanCounts, bool $isOnPluginPage ) :string {
		if ( $isOnPluginPage ) {
			return $this->attentionCounterMarkup();
		}
		$total = (int)\array_sum( $scanCounts );
		return $this->counterMarkup(
			$this->formatCounterLabel( $total ),
			$total === 0 ? 'shield-counter--ok' : 'shield-counter--issue'
		);
	}

	/**
	 * The sidebar's counts, for the bar on the plugin's own pages. The Actions Queue sends them again whenever it
	 * redraws, and they're held together in one element so its script can swap them in place.
	 */
	public function attentionCounterMarkup() :string {
		$counts = self::con()->comps->site_query->attentionCounts();
		$counters = \array_filter( [
			$counts[ 'critical' ] > 0 ? $this->counterMarkup( $this->formatCounterLabel( $counts[ 'critical' ] ) ) : '',
			$counts[ 'todo' ] > 0 ? $this->counterMarkup( $this->formatCounterLabel( $counts[ 'todo' ] ), 'shield-counter--todo' ) : '',
		] );
		return sprintf(
			'<span data-shield-attention-counters="1">%s</span>',
			empty( $counters ) ? $this->counterMarkup( '0', 'shield-counter--ok' ) : \implode( '', $counters )
		);
	}

	/**
	 * The menu's scan counts, as its counters show them, for the Actions Queue to swap in place whenever it redraws:
	 * the menu's total, and one for each kind of finding, "0" where there's none.
	 * @return array<string,string>
	 */
	public function scanCounterLabels() :array {
		$scanCounts = $this->scanCounts();
		return \array_merge(
			[ 'total' => $this->formatCounterLabel( (int)\array_sum( $scanCounts ) ) ],
			\array_map( fn( int $count ) :string => $this->formatCounterLabel( $count ), $scanCounts )
		);
	}

	/**
	 * @param string $scanKey for a counter in the menu of scan results, which kind of finding it counts
	 */
	private function counterMarkup( string $countLabel, string $class = 'shield-counter--issue', string $scanKey = '' ) :string {
		return sprintf(
			'<div class="wp-core-ui wp-ui-notification shield-counter %s"%s><span aria-hidden="true">%s</span></div>',
			$class,
			$scanKey === '' ? '' : sprintf( ' data-shield-scan-count="%s"', $scanKey ),
			$countLabel
		);
	}

	private function formatCounterLabel( int $count ) :string {
		return $count > self::COUNTER_MAX ? self::COUNTER_MAX.'+' : (string)$count;
	}

	/**
	 * @param AdminBarItem|AdminBarGroup $node
	 */
	private function addAdminBarNode( \WP_Admin_Bar $adminBar, array $node ) :void {
		$adminBar->add_node( $node );
	}

	/**
	 * @return AdminBarGroup|null
	 */
	private function users() :?array {
		$con = self::con();

		$thisGroup = null;

		$recent = ( new FindSessions() )->mostRecent();
		if ( !empty( $recent ) ) {
			$items = [];
			foreach ( $recent as $userID => $user ) {
				$items[] = [
					'id'    => $con->prefix( 'meta-'.$userID ),
					// The admin bar prints titles as HTML. The IP is from INET6_NTOA(), so it can only be an address.
					'title' => sprintf( '<a href="%s">%s (%s)</a>',
						Services::WpUsers()->getAdminUrl_ProfileEdit( $userID ),
						esc_html( $user[ 'user_login' ] ),
						$user[ 'ip' ]
					),
				];
			}

			$thisGroup = [
				'title' => esc_html__( 'Recent Users', 'wp-simple-firewall' ),
				'href'  => $con->plugin_urls->investigateUserSessions(),
				'items' => $items,
			];
		}

		return $thisGroup;
	}
}
