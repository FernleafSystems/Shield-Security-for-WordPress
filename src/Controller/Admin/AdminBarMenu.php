<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Admin;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Enum\EnumDashboardDisplay;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Counts;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\UserManagement\Lib\Session\FindSessions;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\URL;

/**
 * @phpstan-import-type AdminBarExactScanCounts from Counts
 * @phpstan-import-type AdminBarScanSummaryShape from Counts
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
 * @phpstan-type AdminBarScanStatus array{
 *   summary:AdminBarScanSummaryShape,
 *   is_exact:bool
 * }
 */
class AdminBarMenu {

	use PluginControllerConsumer;
	use ExecOnce;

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
		$scanStatus = $this->scanStatus( $canSeeDetails && $isPluginAdminPageRequest );
		$scanSummary = $scanStatus[ 'summary' ];
		$groups = $canSeeDetails ? $this->buildDetailGroups( $scanStatus, $isPluginAdminPageRequest ) : [];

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
				$this->topCounterMarkup( $scanSummary, $canSeeDetails && $isPluginAdminPageRequest )
			),
			'href'  => $con->plugin_urls->actionsQueueScans()
		] );

		foreach ( $subNodeGroupsToAdd as $nodeGroup ) {
			$this->addAdminBarNode( $adminBar, $nodeGroup );
		}
	}

	/**
	 * @param AdminBarScanStatus $scanStatus
	 * @return list<AdminBarGroup>
	 */
	private function buildDetailGroups( array $scanStatus, bool $isPluginAdminPageRequest ) :array {
		return \array_values( \array_filter( [
			$this->hackGuard( $scanStatus ),
			$isPluginAdminPageRequest ? $this->users() : null,
		] ) );
	}

	/**
	 * @return AdminBarScanStatus
	 */
	private function scanStatus( bool $canRefreshExact ) :array {
		$con = self::con();
		$cache = $con->comps->scans->getAdminBarScanSummaryCache();
		$summary = $cache->read();
		$counts = null;

		if ( $summary === null && $canRefreshExact ) {
			$counts = $con->comps->scans->getScanResultsCount();
			$summary = $cache->refresh( $counts );
		}

		if ( $summary !== null ) {
			return [
				'summary'  => $summary,
				'is_exact' => true,
			];
		}

		$summary = $cache->readBounded();
		if ( $summary === null ) {
			$counts ??= $con->comps->scans->getScanResultsCount();
			$computed = $counts->adminBarScanSummary( false );
			$summary = $cache->storeBounded( $computed ) ?? $computed;
		}

		return [
			'summary'  => $summary,
			'is_exact' => false,
		];
	}

	/**
	 * @param AdminBarScanStatus $scanStatus
	 * @return AdminBarGroup|null
	 */
	private function hackGuard( array $scanStatus ) :?array {
		$summary = $scanStatus[ 'summary' ];
		if ( !$scanStatus[ 'is_exact' ] ) {
			return null;
		}

		if ( $summary[ 'total' ] < 1 ) {
			return null;
		}

		$counterLabel = $this->formatCounterLabel( $summary[ 'total' ], $summary[ 'is_capped' ] );
		/** @var AdminBarExactScanCounts $counts */
		$counts = $summary[ 'counts' ];

		return [
			'title' => sprintf(
				'%s %s', esc_html__( 'Scan Results', 'wp-simple-firewall' ),
				$this->counterMarkup( $counterLabel )
			),
			'href'  => self::con()->plugin_urls->actionsQueueScans(),
			'items' => $this->buildHackGuardItems( $counts ),
		];
	}

	/**
	 * @param AdminBarExactScanCounts $counts
	 * @return list<AdminBarItem>
	 */
	private function buildHackGuardItems( array $counts ) :array {
		$items = [];
		$con = self::con();

		foreach ( $this->hackGuardItemDefinitions() as $key => $definition ) {
			$count = $counts[ $key ];
			if ( $count < 1 ) {
				continue;
			}

			$items[] = [
				'id'    => $con->prefix( 'problems-scan-'.$definition[ 'suffix' ] ),
				'title' => $definition[ 'label' ].$this->counterMarkup( (string)$count ),
				// Straight to that problem in the Actions Queue, which opens and highlights it.
				'href'  => URL::Build( $con->plugin_urls->actionsQueueScans(), [ 'aq_focus' => $definition[ 'queue_kind' ] ] ),
			];
		}

		return $items;
	}

	/**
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
				'label'      => esc_html__( 'Plugin Files', 'wp-simple-firewall' ),
				'queue_kind' => 'plugins',
			],
			'theme_files'       => [
				'suffix'     => 'theme',
				'label'      => esc_html__( 'Theme Files', 'wp-simple-firewall' ),
				'queue_kind' => 'themes',
			],
			'abandoned'         => [
				'suffix'     => 'apc',
				'label'      => esc_html__( 'Abandoned Plugins', 'wp-simple-firewall' ),
				'queue_kind' => 'abandoned',
			],
			'vulnerable_assets' => [
				'suffix'     => 'wpv',
				'label'      => esc_html__( 'Vulnerable Plugins', 'wp-simple-firewall' ),
				'queue_kind' => 'vulnerabilities',
			],
		];
	}

	/**
	 * The counts beside the plugin's name. On the plugin's own pages they're the sidebar's: critical issues and
	 * to-dos side by side, each only when there are any, so putting one right takes its count away rather than
	 * swapping it for the other. Elsewhere in the admin it's the scan count, which is kept ready without working
	 * out the rest on every page.
	 * @param AdminBarScanSummaryShape $scanSummary
	 */
	private function topCounterMarkup( array $scanSummary, bool $isOnPluginPage ) :string {
		if ( $isOnPluginPage ) {
			return $this->attentionCounterMarkup();
		}
		return $this->counterMarkup(
			$this->formatCounterLabel( $scanSummary[ 'total' ], $scanSummary[ 'is_capped' ] ),
			$scanSummary[ 'total' ] === 0 ? 'shield-counter--ok' : 'shield-counter--issue'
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

	private function counterMarkup( string $countLabel, string $class = 'shield-counter--issue' ) :string {
		return sprintf(
			'<div class="wp-core-ui wp-ui-notification shield-counter %s"><span aria-hidden="true">%s</span></div>',
			$class,
			$countLabel
		);
	}

	private function formatCounterLabel( int $count, bool $isCapped = false ) :string {
		return $isCapped ? '99+' : (string)$count;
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
