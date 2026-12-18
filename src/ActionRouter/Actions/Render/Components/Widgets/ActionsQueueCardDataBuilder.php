<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildAttentionItems;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\ScanResultsLagWarning;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Utilities\URL;

/**
 * @phpstan-import-type AttentionGroup from BuildAttentionItems
 * @phpstan-import-type AttentionItem from BuildAttentionItems
 * @phpstan-import-type AttentionQuery from BuildAttentionItems
 * @phpstan-type LaunchpadItem array{label:string,count:int,severity:string}
 * @phpstan-type Launchpad array{
 *   items:list<LaunchpadItem>,
 *   more:int,
 *   more_label:string,
 *   queue_href:string,
 *   queue_label:string,
 *   heading:string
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
 *     icon:string,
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
 *   launchpad:Launchpad,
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
	 * The Launchpad's status card, which Shield's dashboard and the WordPress Dashboard widget both show.
	 * @param AttentionQuery $attentionQuery
	 * @return ActionsQueueCardData
	 */
	public function build( array $attentionQuery ) :array {
		$entry = PluginNavs::defaultEntryForMode( PluginNavs::MODE_ACTIONS );
		$queueHref = self::con()->plugin_urls->adminTopNav( $entry[ 'nav' ], $entry[ 'subnav' ] );

		return [
			'launchpad'       => $this->buildLaunchpad( $attentionQuery[ 'items' ], $queueHref ),
			'dashboard_strip' => $this->buildDashboardStrip( $attentionQuery, $queueHref ),
		];
	}

	/**
	 * The most pressing queue groups, listed without links: the card has one way into the Actions Queue, which
	 * lists every group with its own action.
	 * @param list<AttentionItem> $attentionItems
	 * @return Launchpad
	 */
	private function buildLaunchpad( array $attentionItems, string $queueHref ) :array {
		$items = \array_values( \array_filter( $attentionItems, static fn( array $item ) :bool => $item[ 'count' ] > 0 ) );
		$top = \array_map(
			fn( array $item ) :array => [
				'label'    => $item[ 'label' ],
				'count'    => $item[ 'count' ],
				'severity' => $this->normalizeSeverity( $item[ 'severity' ] ) === 'critical' ? 'critical' : 'warning',
			],
			\array_slice( $items, 0, 3 )
		);

		return [
			'items'       => $top,
			'more'        => \count( $items ) - \count( $top ),
			/* translators: %s: number of further queue groups */
			'more_label'  => __( 'and %s more', 'wp-simple-firewall' ),
			'queue_href'  => $queueHref,
			'queue_label' => __( 'Open Actions Queue', 'wp-simple-firewall' ),
			'heading'     => __( 'Needs attention', 'wp-simple-firewall' ),
		];
	}

	/**
	 * @param AttentionQuery $attentionQuery
	 * @return DashboardStrip
	 */
	private function buildDashboardStrip( array $attentionQuery, string $href ) :array {
		$zoneGroups = $attentionQuery[ 'groups' ];
		$maintenance = $zoneGroups[ 'maintenance' ];
		$scanCount = $zoneGroups[ 'scans' ][ 'total' ];
		$maintenanceCount = $maintenance[ 'total' ];
		$totalCount = $scanCount + $maintenanceCount;
		// The sidebar's and admin bar's two counts: what needs action now, and what can wait.
		$counts = BuildAttentionItems::countsOf( $attentionQuery[ 'items' ] );
		$criticalCount = $counts[ 'critical' ];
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
			$status = 'critical';
			$title = __( 'Critical Action Required', 'wp-simple-firewall' );
			$restCount = $counts[ 'todo' ];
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
				// By name for the widget, which draws its icons inline, and as a font class for Shield's own pages.
				'icon'             => $iconMap[ $status ],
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
		// Opens the queue at the lane holding the group's most pressing items, rather than at its first lane.
		if ( $status !== 'good' ) {
			$href = URL::Build( $href, [ 'aq_section' => $status === 'critical' ? 'critical' : 'review' ] );
		}
		if ( $id === 'maintenance' && $status === 'critical' ) {
			$status = 'warning';
		}
		$criticalCount = BuildAttentionItems::countsOf( $group[ 'items' ] )[ 'critical' ];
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
			/* translators: %s: number of issues. */
			return sprintf( _n( '%s issue', '%s issues', $count, 'wp-simple-firewall' ), $count );
		}

		/* translators: %s: number of to-do items. */
		return sprintf( _n( '%s to-do', '%s to-dos', $count, 'wp-simple-firewall' ), $count );
	}

	private function buildDashboardStripSummaryDetail( string $id, int $count, string $status, int $criticalCount ) :string {
		if ( $count < 1 ) {
			return $id === 'scans'
				? __( 'No security issues found.', 'wp-simple-firewall' )
				: __( 'Nothing to review.', 'wp-simple-firewall' );
		}

		if ( $id === 'scans' ) {
			if ( $criticalCount > 0 && $criticalCount < $count ) {
				/* translators: %s: number of critical security findings */
				return \sprintf( _n( '%s needs action in Fix now. See Review next for the rest.', '%s need action in Fix now. See Review next for the rest.', $criticalCount, 'wp-simple-firewall' ), $criticalCount );
			}
			return $status === 'critical'
				? __( 'Critical security findings need review.', 'wp-simple-firewall' )
				: __( 'Security items need review.', 'wp-simple-firewall' );
		}

		return $criticalCount > 0
			? sprintf(
				/* translators: %s: number of critical to-dos */
				_n( '%s is critical and needs action now.', '%s are critical and need action now.', $criticalCount, 'wp-simple-firewall' ),
				$criticalCount
			)
			: __( 'Routine items to review when you have time.', 'wp-simple-firewall' );
	}

	private function normalizeSeverity( string $severity ) :string {
		$severity = sanitize_key( $severity );
		return \in_array( $severity, self::VALID_SEVERITIES, true ) ? $severity : 'good';
	}
}
