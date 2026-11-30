<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildAttentionItems;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\ScanResultsLagWarning;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Utilities\URL;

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
 *     ignored_text:string,
 *     ignored_href:string
 *   },
 *   summaries:list<DashboardStripSummary>
 * }
 * @phpstan-type ActionsQueueCardData array{
 *   summary:array{has_items:bool,total_items:int},
 *   queue_href:string,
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
		$zoneGroups = $attentionQuery[ 'groups' ];
		$entry = PluginNavs::defaultEntryForMode( PluginNavs::MODE_ACTIONS );
		$queueHref = self::con()->plugin_urls->adminTopNav( $entry[ 'nav' ], $entry[ 'subnav' ] );

		return [
			'summary'            => $this->getQueueSummary( $attentionQuery ),
			'queue_href'         => $queueHref,
			'actions_queue_rows' => $this->buildActionsQueueRows( $zoneGroups ),
			'dashboard_strip'    => $this->buildDashboardStrip( $zoneGroups, $queueHref ),
		];
	}

	/**
	 * @param AttentionGroups $zoneGroups
	 * @return DashboardStrip
	 */
	private function buildDashboardStrip( array $zoneGroups, string $href ) :array {
		$maintenance = $zoneGroups[ 'maintenance' ];
		$scanCount = $zoneGroups[ 'scans' ][ 'total' ];
		$maintenanceCount = $maintenance[ 'total' ];
		$totalCount = $scanCount + $maintenanceCount;
		$criticalCount = $this->criticalCount( $zoneGroups[ 'scans' ] ) + $this->criticalCount( $maintenance );
		// Ignored items count for nothing, so a group with nothing waiting says how many it's leaving out.
		$scanIgnored = $scanCount === 0 ? $this->ignoredCounter()->securityIssues() : 0;
		$maintenanceIgnored = $maintenanceCount === 0 ? $this->ignoredCounter()->toDos() : 0;
		// "All Clear" is only said with nothing waiting in either group, which is when both were counted.
		$overallIgnoredText = $totalCount === 0 ? $this->ignoredText( $scanIgnored + $maintenanceIgnored ) : '';

		if ( $totalCount === 0 ) {
			// Ignored items can include a critical one, so it says only that nothing is waiting.
			$status = 'good';
			$title = __( 'All Clear', 'wp-simple-firewall' );
			$summary = $this->buildDashboardOverallSummary( __( 'Nothing needs your attention.', 'wp-simple-firewall' ) );
		}
		elseif ( $criticalCount > 0 ) {
			// What needs action now, apart from what can wait: the sidebar's and admin bar's two counts.
			$status = 'critical';
			$title = __( 'Critical Action Required', 'wp-simple-firewall' );
			$restCount = $totalCount - $criticalCount;
			$summary = $this->buildDashboardOverallSummary( \trim( sprintf(
				/* translators: %s: number of critical items */
				_n( '%s needs action now.', '%s need action now.', $criticalCount, 'wp-simple-firewall' ),
				$criticalCount
			).' '.( $restCount > 0 ? sprintf(
				/* translators: %s: number of items that aren't critical */
				_n( '%s more to review when you have time.', '%s more to review when you have time.', $restCount, 'wp-simple-firewall' ),
				$restCount
			) : '' ) ) );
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
				// To where the queue lists what's ignored, rather than its first tab.
				'ignored_href'     => URL::Build( $href, [ 'aq_focus' => 'ignored' ] ),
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

	/**
	 * While scans run, the counts stay and the warning that results may lag follows them.
	 */
	private function buildDashboardOverallSummary( string $counts ) :string {
		return \trim( $counts.' '.( new ScanResultsLagWarning() )->getText() );
	}

	/**
	 * @param AttentionGroup $group
	 */
	private function localDashboardStatus( array $group ) :string {
		return $group[ 'total' ] > 0 ? $this->normalizeSeverity( $group[ 'severity' ] ) : 'good';
	}

	/**
	 * @param AttentionGroup $group
	 */
	private function criticalCount( array $group ) :int {
		return (int)\array_sum( \array_column( \array_filter(
			$group[ 'items' ],
			fn( array $item ) :bool => $this->normalizeSeverity( $item[ 'severity' ] ) === 'critical'
		), 'count' ) );
	}

	/**
	 * One group's line on the strip: its whole count, and a detail line that says how many of them are critical.
	 * To-dos are orange even when one is critical, as they are in the sidebar and admin bar; the headline is what
	 * turns red.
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
		if ( $id === 'maintenance' && $status === 'critical' ) {
			$status = 'warning';
		}
		$criticalCount = $this->criticalCount( $group );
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

		return $criticalCount > 0
			/* translators: %s: number of critical to-dos */
			? sprintf( _n( '%s is critical and needs action now.', '%s are critical and need action now.', $criticalCount, 'wp-simple-firewall' ), $criticalCount )
			: __( 'Routine items to review when you have time.', 'wp-simple-firewall' );
	}

	/**
	 * @param AttentionQuery $attentionQuery
	 * @return array{has_items:bool,total_items:int}
	 */
	private function getQueueSummary( array $attentionQuery ) :array {
		$hasItems = !$attentionQuery[ 'summary' ][ 'is_all_clear' ];

		return [
			'has_items'   => $hasItems,
			'total_items' => $attentionQuery[ 'summary' ][ 'total' ],
		];
	}

	private function normalizeSeverity( string $severity ) :string {
		$severity = sanitize_key( $severity );
		return \in_array( $severity, self::VALID_SEVERITIES, true ) ? $severity : 'good';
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
}
