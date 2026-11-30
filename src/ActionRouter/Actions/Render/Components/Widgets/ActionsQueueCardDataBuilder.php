<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildAttentionItems;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\ScanResultsLagWarning;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * @phpstan-import-type AttentionGroup from BuildAttentionItems
 * @phpstan-import-type AttentionGroups from BuildAttentionItems
 * @phpstan-import-type AttentionItem from BuildAttentionItems
 * @phpstan-import-type AttentionQuery from BuildAttentionItems
 * @phpstan-type ActionsQueueCardRow array{
 *   key:string,
 *   label:string,
 *   icon_class:string,
 *   severity:string,
 *   count:int
 * }
 * @phpstan-type ActionsQueueCardLane array{
 *   mode:string,
 *   label:string,
 *   description:string,
 *   href:string,
 *   icon_class:string,
 *   edge_status:string,
 *   extra_classes:string,
 *   indicator_type:string,
 *   indicator_severity:string,
 *   indicator_text:string,
 *   indicator_subtext:string
 * }
 * @phpstan-type DashboardStripSummary array{
 *   id:string,
 *   label:string,
 *   value:string,
 *   summary:string,
 *   accessible_label:string,
 *   count:int,
 *   status:string,
 *   href:string,
 *   ignored_text:string
 * }
 * @phpstan-type DashboardStrip array{
 *   overall:array{
 *     status:string,
 *     icon_class:string,
 *     title:string,
 *     summary:string,
 *     accessible_label:string,
 *     ignored_text:string
 *   },
 *   summaries:list<DashboardStripSummary>
 * }
 * @phpstan-type ActionsQueueCardData array{
 *   summary:array{has_items:bool,total_items:int,severity:string},
 *   subtitle:string,
 *   shield_status:string,
 *   shield_icon_class:string,
 *   all_clear:array{
 *     title:string,
 *     subtitle:string,
 *     icon_class:string,
 *     checks:list<array{
 *       slug:string,
 *       label:string,
 *       icon_class:string,
 *       severity:string
 *     }>
 *   },
 *   actions_lane:ActionsQueueCardLane,
 *   actions_queue_rows:list<ActionsQueueCardRow>,
 *   dashboard_strip:DashboardStrip
 * }
 */
class ActionsQueueCardDataBuilder {

	use PluginControllerConsumer;

	private const VALID_SEVERITIES = [
		'good',
		'warning',
		'critical',
	];

	private ?ActionsQueueIgnoredCounter $ignoredCounter;

	public function __construct( ?ActionsQueueIgnoredCounter $ignoredCounter = null ) {
		$this->ignoredCounter = $ignoredCounter;
	}

	/**
	 * @param AttentionQuery $attentionQuery
	 * @return ActionsQueueCardData
	 */
	public function build( array $attentionQuery ) :array {
		$queueSummary = $this->getQueueSummary( $attentionQuery );
		$zoneGroups = $this->getQueueZoneGroups( $attentionQuery );
		$shieldStatus = $this->normalizeSeverity( $queueSummary[ 'severity' ] );
		$actionsLane = $this->buildActionsLane( $queueSummary, $zoneGroups );

		return [
			'summary'            => $queueSummary,
			'subtitle'           => $this->buildShieldSubtitle( $queueSummary ),
			'shield_status'      => $shieldStatus,
			'shield_icon_class'  => $this->buildShieldIconClass( $shieldStatus ),
			'all_clear'          => $this->buildAllClearData(),
			'actions_lane'       => $actionsLane,
			'actions_queue_rows' => $this->buildActionsQueueRows( $zoneGroups ),
			'dashboard_strip'    => $this->buildDashboardStrip( $zoneGroups, $actionsLane[ 'href' ] ),
		];
	}

	/**
	 * @param AttentionGroups $zoneGroups
	 * @return DashboardStrip
	 */
	private function buildDashboardStrip( array $zoneGroups, string $href ) :array {
		$maintenance = $zoneGroups[ 'maintenance' ];
		$scanCount = $zoneGroups[ 'scans' ][ 'total' ];
		$scanStatus = $this->localDashboardStatus( $zoneGroups[ 'scans' ] );
		$maintenanceCount = $maintenance[ 'total' ];
		$totalCount = $scanCount + $maintenanceCount;
		// Ignored items count for nothing, so a group with nothing waiting says how many it's leaving out.
		$scanIgnored = $scanCount === 0 ? $this->ignoredCounter()->securityIssues() : 0;
		$maintenanceIgnored = $maintenanceCount === 0 ? $this->ignoredCounter()->toDos() : 0;
		// "All Clear" is only said with nothing waiting in either group, which is when both were counted.
		$overallIgnoredText = $totalCount === 0 ? $this->ignoredText( $scanIgnored + $maintenanceIgnored ) : '';

		if ( $totalCount === 0 ) {
			$status = 'good';
			$title = __( 'All Clear', 'wp-simple-firewall' );
			$summary = $this->buildDashboardOverallSummary( __( 'Your site is protected. All systems operational.', 'wp-simple-firewall' ) );
		}
		elseif ( $scanStatus === 'critical' || $this->normalizeSeverity( $maintenance[ 'severity' ] ) === 'critical' ) {
			$status = 'critical';
			$title = __( 'Critical Action Required', 'wp-simple-firewall' );
			$summary = $this->buildDashboardOverallSummary(
				sprintf(
					/* translators: %s: number of security issues and to-dos together */
					_n( '%s item needs your attention.', '%s items need your attention.', $totalCount, 'wp-simple-firewall' ),
					$totalCount
				)
			);
		}
		elseif ( $scanCount > 0 ) {
			$status = 'warning';
			$title = __( 'Review Recommended', 'wp-simple-firewall' );
			$summary = $this->buildDashboardOverallSummary(
				sprintf(
					/* translators: %s: number of items */
					_n( '%s item needs review.', '%s items need review.', $totalCount, 'wp-simple-firewall' ),
					$totalCount
				)
			);
		}
		else {
			// Only to-dos: nothing is wrong, and the card says so first rather than calling for action.
			$status = 'warning';
			$title = __( 'No Security Issues', 'wp-simple-firewall' );
			$summary = $this->buildDashboardOverallSummary(
				sprintf(
					/* translators: %s: number of to-dos */
					_n( '%s to-do to review when you have time.', '%s to-dos to review when you have time.', $maintenanceCount, 'wp-simple-firewall' ),
					$maintenanceCount
				)
			);
		}

		$iconMap = [
			'good'     => 'shield-check',
			'warning'  => 'shield-exclamation',
			'critical' => 'shield-x',
		];

		return [
			'overall'   => [
				'status'           => $status,
				'icon_class'       => self::con()->svgs->iconClass( $iconMap[ $status ] ),
				'title'            => $title,
				'summary'          => $summary,
				'accessible_label' => \trim( $title.' '.$summary.' '.$overallIgnoredText ),
				'ignored_text'     => $overallIgnoredText,
			],
			'summaries' => [
				$this->buildDashboardStripSummary(
					'scans',
					__( 'Security Issues', 'wp-simple-firewall' ),
					$zoneGroups[ 'scans' ],
					$href,
					$this->ignoredText( $scanIgnored )
				),
				$this->buildDashboardStripSummary(
					'maintenance',
					__( 'To-dos', 'wp-simple-firewall' ),
					$maintenance,
					$href,
					$this->ignoredText( $maintenanceIgnored )
				),
			],
		];
	}

	private function ignoredText( int $count ) :string {
		/* translators: %s: how many items are ignored */
		return $count > 0 ? sprintf( __( '%s ignored', 'wp-simple-firewall' ), $count ) : '';
	}

	private function ignoredCounter() :ActionsQueueIgnoredCounter {
		return $this->ignoredCounter ??= new ActionsQueueIgnoredCounter();
	}

	private function buildDashboardOverallSummary( string $default ) :string {
		$runtimeWarning = ( new ScanResultsLagWarning() )->getText();
		return $runtimeWarning !== '' ? $runtimeWarning : $default;
	}

	/**
	 * @param AttentionGroup $group
	 */
	private function localDashboardStatus( array $group ) :string {
		return $group[ 'total' ] > 0 ? $this->normalizeSeverity( $group[ 'severity' ] ) : 'good';
	}

	/**
	 * One group's line on the strip: its whole count, and a detail line that says how many of them are critical, as
	 * the group's status is critical when any one of its items is.
	 * @param AttentionGroup $group
	 * @return DashboardStripSummary
	 */
	private function buildDashboardStripSummary(
		string $id,
		string $label,
		array $group,
		string $href,
		string $ignoredText
	) :array {
		$count = $group[ 'total' ];
		$status = $this->localDashboardStatus( $group );
		$criticalCount = (int)\array_sum( \array_column( \array_filter(
			$group[ 'items' ],
			fn( array $item ) :bool => $this->normalizeSeverity( $item[ 'severity' ] ) === 'critical'
		), 'count' ) );
		$value = $this->buildDashboardStripSummaryValue( $id, $count );
		$summary = $this->buildDashboardStripSummaryDetail( $id, $count, $status, $criticalCount );

		return [
			'id'               => $id,
			'label'            => $label,
			'value'            => $value,
			'summary'          => $summary,
			'accessible_label' => \trim( $label.' '.$value.' '.$summary.' '.$ignoredText ),
			'count'            => $count,
			'status'           => $status,
			'href'             => $href,
			'ignored_text'     => $ignoredText,
		];
	}

	/**
	 * The group's whole count. How many of them are critical is the detail line's to say, as a group's status is
	 * critical when any one of its items is.
	 */
	private function buildDashboardStripSummaryValue( string $id, int $count ) :string {
		if ( $count < 1 ) {
			return $id === 'scans'
				? __( 'None waiting', 'wp-simple-firewall' )
				: __( 'Up to date', 'wp-simple-firewall' );
		}

		// Security issues can be critical findings or items to review, such as critical files left unlocked; the
		// status says which.
		if ( $id === 'scans' ) {
			/* translators: %s: number of issues */
			return sprintf( _n( '%s issue', '%s issues', $count, 'wp-simple-firewall' ), $count );
		}

		/* translators: %s: number of to-dos */
		return sprintf( _n( '%s to-do', '%s to-dos', $count, 'wp-simple-firewall' ), $count );
	}

	private function buildDashboardStripSummaryDetail( string $id, int $count, string $status, int $criticalCount ) :string {
		if ( $count < 1 ) {
			return $id === 'scans'
				? __( 'No security issues found.', 'wp-simple-firewall' )
				: __( 'Nothing to review.', 'wp-simple-firewall' );
		}

		if ( $id === 'scans' ) {
			return $status === 'critical'
				? __( 'Critical security findings need review.', 'wp-simple-firewall' )
				: __( 'Security items need review.', 'wp-simple-firewall' );
		}

		return $status === 'critical'
			/* translators: %s: number of critical to-dos */
			? sprintf( _n( '%s is critical and needs action now.', '%s are critical and need action now.', $criticalCount, 'wp-simple-firewall' ), $criticalCount )
			: __( 'Routine items to review when you have time.', 'wp-simple-firewall' );
	}

	/**
	 * @param AttentionQuery $attentionQuery
	 * @return array{has_items:bool,total_items:int,severity:string}
	 */
	private function getQueueSummary( array $attentionQuery ) :array {
		$hasItems = !$attentionQuery[ 'summary' ][ 'is_all_clear' ];

		return [
			'has_items'   => $hasItems,
			'total_items' => $attentionQuery[ 'summary' ][ 'total' ],
			'severity'    => $attentionQuery[ 'summary' ][ 'severity' ],
		];
	}

	/**
	 * @param AttentionQuery $attentionQuery
	 * @return AttentionGroups
	 */
	private function getQueueZoneGroups( array $attentionQuery ) :array {
		return $attentionQuery[ 'groups' ];
	}

	private function normalizeSeverity( string $severity ) :string {
		$severity = sanitize_key( $severity );
		return \in_array( $severity, self::VALID_SEVERITIES, true ) ? $severity : 'good';
	}

	/**
	 * @param array{has_items:bool,total_items:int,severity:string} $queueSummary
	 */
	private function buildShieldSubtitle( array $queueSummary ) :string {
		$warning = ( new ScanResultsLagWarning() )->getText();
		if ( $warning !== '' ) {
			return $warning;
		}

		return $queueSummary[ 'has_items' ]
			? sprintf(
				/* translators: %s: number of issues */
				_n( '%s issue needs your attention.', '%s issues need your attention.', $queueSummary[ 'total_items' ], 'wp-simple-firewall' ),
				$queueSummary[ 'total_items' ]
			)
			: __( 'Your site is protected. All systems operational.', 'wp-simple-firewall' );
	}

	private function buildShieldIconClass( string $shieldStatus ) :string {
		$iconMap = [
			'good'     => 'shield-shaded',
			'warning'  => 'shield-exclamation',
			'critical' => 'shield-x',
		];

		return self::con()->svgs->iconClass( $iconMap[ $shieldStatus ] );
	}

	/**
	 * @param array{has_items:bool,total_items:int,severity:string} $queueSummary
	 * @param AttentionGroups $zoneGroups
	 * @return ActionsQueueCardLane
	 */
	private function buildActionsLane( array $queueSummary, array $zoneGroups ) :array {
		$severity = $this->normalizeSeverity( $queueSummary[ 'severity' ] );
		$iconMap = [
			'good'     => 'shield-check',
			'warning'  => 'shield-exclamation',
			'critical' => 'shield-x',
		];
		$indicatorText = $queueSummary[ 'has_items' ]
			? sprintf(
				/* translators: %s: number of issues */
				_n( '%s issue needs attention', '%s issues need attention', $queueSummary[ 'total_items' ], 'wp-simple-firewall' ),
				$queueSummary[ 'total_items' ]
			)
			: __( 'All Clear', 'wp-simple-firewall' );

		$extraClasses = '';
		if ( $severity === 'critical' ) {
			$extraClasses = ' has-critical';
		}
		elseif ( $severity === 'warning' ) {
			$extraClasses = ' has-issues';
		}

		$entry = PluginNavs::defaultEntryForMode( PluginNavs::MODE_ACTIONS );

		return [
			'mode'               => PluginNavs::MODE_ACTIONS,
			'label'              => PluginNavs::modeLabel( PluginNavs::MODE_ACTIONS ),
			'description'        => __( 'Take action on critical issues such as scan results, vulnerabilities and malware.', 'wp-simple-firewall' ),
			'href'               => self::con()->plugin_urls->adminTopNav( $entry[ 'nav' ], $entry[ 'subnav' ] ),
			'icon_class'         => self::con()->svgs->iconClass( $iconMap[ $severity ] ),
			'edge_status'        => 'shield',
			'extra_classes'      => $extraClasses,
			'indicator_type'     => 'status',
			'indicator_severity' => $severity,
			'indicator_text'     => $indicatorText,
			'indicator_subtext'  => $queueSummary[ 'has_items' ] ? $this->buildQueueBreakdownText( $zoneGroups ) : '',
		];
	}

	/**
	 * @param AttentionGroups $zoneGroups
	 * @return list<ActionsQueueCardRow>
	 */
	private function buildActionsQueueRows( array $zoneGroups ) :array {
		$rows = [];

		foreach ( $zoneGroups[ 'scans' ][ 'items' ] as $item ) {
			if ( $item[ 'count' ] < 1 ) {
				continue;
			}
			$rows[] = $this->buildScanQueueRowFromAttentionItem( $item );
		}

		if ( $zoneGroups[ 'maintenance' ][ 'total' ] > 0 ) {
			$rows[] = $this->buildMaintenanceQueueRow( $zoneGroups[ 'maintenance' ] );
		}

		return $rows;
	}

	/**
	 * @param AttentionItem $item
	 * @return ActionsQueueCardRow
	 */
	private function buildScanQueueRowFromAttentionItem( array $item ) :array {
		$key = (string)$item[ 'key' ];

		return [
			'key'        => $key,
			'label'      => (string)$item[ 'label' ],
			'icon_class' => self::con()->svgs->iconClass( PluginNavs::actionsLandingScanRowIcon( $key ) ),
			'severity'   => $this->normalizeSeverity( $item[ 'severity' ] ),
			'count'      => $item[ 'count' ],
		];
	}

	/**
	 * @param AttentionGroup $maintenanceGroup
	 * @return ActionsQueueCardRow
	 */
	private function buildMaintenanceQueueRow( array $maintenanceGroup ) :array {
		$count = $maintenanceGroup[ 'total' ];

		return [
			'key'        => 'maintenance',
			'label'      => __( 'To-dos', 'wp-simple-firewall' ),
			'icon_class' => self::con()->svgs->iconClass( 'wrench' ),
			'severity'   => $count > 0 ? 'warning' : 'good',
			'count'      => $count,
		];
	}

	/**
	 * @param AttentionGroups $zoneGroups
	 */
	private function buildQueueBreakdownText( array $zoneGroups ) :string {
		$counts = [
			'critical' => 0,
			'warning'  => 0,
		];
		foreach ( $zoneGroups as $zoneGroup ) {
			foreach ( $zoneGroup[ 'items' ] as $item ) {
				$severity = $this->normalizeSeverity( $item[ 'severity' ] );
				if ( $severity === 'critical' || $severity === 'warning' ) {
					$counts[ $severity ] += $item[ 'count' ];
				}
			}
		}

		$parts = [];
		if ( $counts[ 'critical' ] > 0 ) {
			/* translators: %s: number of critical items */
			$parts[] = sprintf( _n( '%s critical', '%s critical', $counts[ 'critical' ], 'wp-simple-firewall' ), $counts[ 'critical' ] );
		}
		if ( $counts[ 'warning' ] > 0 ) {
			/* translators: %s: number of to-dos */
			$parts[] = sprintf( _n( '%s to-do', '%s to-dos', $counts[ 'warning' ], 'wp-simple-firewall' ), $counts[ 'warning' ] );
		}

		return empty( $parts ) ? '' : implode( ' - ', $parts );
	}


	/**
	 * @return array{
	 *   title:string,
	 *   subtitle:string,
	 *   icon_class:string,
	 *   checks:list<array{
	 *     slug:string,
	 *     label:string,
	 *     icon_class:string,
	 *     severity:string
	 *   }>
	 * }
	 */
	private function buildAllClearData() :array {
		$allClear = ( new ActionsQueueAllClearDataBuilder() )->build( PluginNavs::actionsLandingZoneDefinitions() );
		$allClear[ 'checks' ][] = [
			'slug'       => 'cloaked_plugin_detection',
			'label'      => __( 'Cloaked plugin detection clear', 'wp-simple-firewall' ),
			'icon_class' => self::con()->svgs->iconClass( 'check-circle-fill' ),
			'severity'   => 'good',
		];

		return $allClear;
	}

}
