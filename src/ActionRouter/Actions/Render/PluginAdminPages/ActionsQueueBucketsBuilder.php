<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas\MaintenanceItemDetails;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildAttentionItems;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Tool\StatusPriority;

/**
 * @phpstan-import-type AttentionItem from BuildAttentionItems
 * @phpstan-import-type AttentionQuery from BuildAttentionItems
 * @phpstan-import-type AssessmentRowsByZone from ActionsQueueLandingAssessmentBuilder
 * @phpstan-import-type BucketSelection from ActionsQueueDrillDownPresentationBuilder
 * @phpstan-import-type CompactSummaryAction from ActionsQueueCompactSummaryRowBuilder
 * @phpstan-import-type CompactSummaryRow from ActionsQueueCompactSummaryRowBuilder
 * @phpstan-import-type GroupDefinition from ActionsQueueGroupDefinitions
 * @phpstan-type HealthyRow array{
 *   icon_class:string,
 *   title:string,
 *   inline_meta:string,
 *   summary:string,
 *   badge_label:string,
 *   is_ignored:bool,
 *   actions:list<CompactSummaryAction>,
 *   drawer_json:string,
 *   group_key:string,
 *   zone:'scans'|'maintenance'
 * }
 * @phpstan-type BucketSource array{
 *   attention_items:list<AttentionItem>,
 *   item_count:int,
 *   healthy_item_count:int,
 *   disabled_item_count:int,
 *   disabled_upgrade_count:int,
 *   disabled_groups:array<string,array{
 *     is_available:bool,
 *     show_in_actions_queue:bool,
 *     show_in_fix_now:bool,
 *     disabled_reason:''|'not_enabled'|'upgrade_required',
 *     disabled_message:string,
 *     disabled_status:string,
 *     disabled_actions:list<array<string,mixed>>
 *   }>
 * }
 * @phpstan-type BucketData array{
 *   key:string,
 *   label:string,
 *   status:string,
 *   item_count:int,
 *   display_count:int,
 *   is_interactive:bool,
 *   summary_text:string,
 *   icon_class:string,
 *   selection:BucketSelection
 * }
 */
class ActionsQueueBucketsBuilder {

	private ?ActionsQueueGroupDefinitions $groupDefinitions = null;
	private ?ActionsQueueDrillDownPresentationBuilder $presentation = null;
	private ?ActionsQueueCompactSummaryRowBuilder $summaryRowBuilder = null;
	private ?ScansResultsRailTabAvailability $scanAvailability = null;

	public function __construct( ?ScansResultsRailTabAvailability $scanAvailability = null ) {
		$this->scanAvailability = $scanAvailability;
	}

	/**
	 * @param AttentionQuery $attentionQuery
	 * @param AssessmentRowsByZone $assessmentRowsByZone
	 * @return list<BucketData>
	 */
	public function build( array $attentionQuery, array $assessmentRowsByZone ) :array {
		return $this->buildWithSources( $attentionQuery, $assessmentRowsByZone )[ 'buckets' ];
	}

	/**
	 * @param AttentionQuery $attentionQuery
	 * @param AssessmentRowsByZone $assessmentRowsByZone
	 * @return array{
	 *   buckets:list<BucketData>,
	 *   sources:array<string,BucketSource>
	 * }
	 */
	public function buildWithSources( array $attentionQuery, array $assessmentRowsByZone ) :array {
		$sources = $this->classify( $attentionQuery, $assessmentRowsByZone );
		$buckets = [];
		$presentation = $this->presentation();

		foreach ( $this->getBucketDefinitions() as $bucketKey => $definition ) {
			$bucketSource = $sources[ $bucketKey ];
			$status = $this->bucketStatus( $bucketSource );
			$summary = $this->buildBucketHeaderSummary( $definition[ 'label' ], $bucketSource );
			$headerOverrides = $this->buildBucketHeaderOverrides( $bucketSource );
			$selection = $presentation->buildBucketSelection(
				$bucketKey,
				$definition[ 'label' ],
				$definition[ 'meta' ],
				$status,
				$definition[ 'icon_class' ],
				$bucketSource[ 'item_count' ],
				$summary,
				$headerOverrides
			);
			$buckets[] = [
				'key'            => $bucketKey,
				'label'          => $definition[ 'label' ],
				'status'         => $status,
				'item_count'     => $bucketSource[ 'item_count' ],
				'display_count'  => $this->buildBucketDisplayCount( $bucketSource ),
				'is_interactive' => $bucketSource[ 'item_count' ] > 0
					|| $bucketSource[ 'healthy_item_count' ] > 0
					|| $bucketSource[ 'disabled_item_count' ] > 0,
				'summary_text'   => $this->buildSummaryText( $bucketSource ),
				'icon_class'     => $definition[ 'icon_class' ],
				'selection'      => $selection,
			];
		}

		return [
			'buckets' => $buckets,
			'sources' => $sources,
		];
	}

	/**
	 * A passing check as a row, with the group it belongs to, so the landing lists it once, and its zone. A to-do
	 * that's ignored isn't passing: it's listed once, faded, in the lane it would otherwise be in.
	 * @param AssessmentRowsByZone $assessmentRowsByZone
	 * @return list<HealthyRow>
	 */
	public function buildHealthyRows( array $assessmentRowsByZone ) :array {
		$rows = [];

		foreach ( [ 'scans', 'maintenance' ] as $zone ) {
			foreach ( $assessmentRowsByZone[ $zone ] as $row ) {
				if ( $row[ 'status' ] === 'good' && !$row[ 'is_ignored' ] ) {
					// The group the row belongs to, so the landing lists it once, and which block it goes in.
					$rows[] = $this->buildHealthyRow( $row, $zone ) + [
						'group_key' => $zone === 'scans'
							? $this->groupDefinitions()->groupKeyForSummaryKey( (string)$row[ 'key' ] )
							: (string)$row[ 'key' ],
						'zone'      => $zone,
					];
				}
			}
		}

		return $rows;
	}

	/**
	 * @phpstan-param array{
	 *   key:string,
	 *   item_icon_class:string,
	 *   label:string,
	 *   description:string
	 * } $row
	 * @param 'scans'|'maintenance' $zone
	 * @return CompactSummaryRow
	 */
	private function buildHealthyRow( array $row, string $zone ) :array {
		return $this->summaryRowBuilder()->build(
			(string)$row[ 'item_icon_class' ],
			(string)$row[ 'label' ],
			(string)$row[ 'description' ],
			'',
			false,
			[],
			'',
			// A to-do that's passing still explains itself in its drawer.
			$zone === 'maintenance' ? MaintenanceItemDetails::requestJsonFor( (string)$row[ 'key' ] ) : ''
		);
	}

	/**
	 * @param AttentionQuery $attentionQuery
	 * @param AssessmentRowsByZone $assessmentRowsByZone
	 * @return array<string,BucketSource>
	 */
	public function classify( array $attentionQuery, array $assessmentRowsByZone = [ 'scans' => [], 'maintenance' => [] ] ) :array {
		$sources = [
			'critical' => [
				'attention_items' => [],
				'item_count' => 0,
				'healthy_item_count' => 0,
				'disabled_item_count' => 0,
				'disabled_upgrade_count' => 0,
				'disabled_groups' => [],
			],
			'review' => [
				'attention_items' => [],
				'item_count' => 0,
				'healthy_item_count' => 0,
				'disabled_item_count' => 0,
				'disabled_upgrade_count' => 0,
				'disabled_groups' => [],
			],
		];

		foreach ( $attentionQuery[ 'items' ] as $item ) {
			$bucketKey = $this->bucketKeyForAttentionItem( $item );
			if ( !isset( $sources[ $bucketKey ] ) ) {
				continue;
			}
			$sources[ $bucketKey ][ 'attention_items' ][] = $item;
			$sources[ $bucketKey ][ 'item_count' ] += $item[ 'count' ];
		}

		foreach ( [ 'scans', 'maintenance' ] as $zone ) {
			foreach ( $assessmentRowsByZone[ $zone ] as $row ) {
				if ( $row[ 'status' ] === 'good' ) {
					$sources[ $row[ 'drill_bucket' ] ][ 'healthy_item_count' ]++;
				}
			}
		}

		foreach ( $this->groupDefinitions()->criticalScanGroupKeys() as $groupKey ) {
			$availability = $this->scanAvailability()->build( $groupKey );
			if ( !$availability[ 'show_in_fix_now' ] || $availability[ 'is_available' ] ) {
				continue;
			}
			// File Locker is switched on by locking files, which Review next asks for, so it's never listed as
			// switched off; only as an upgrade.
			if ( $groupKey === 'file_locker' && $availability[ 'disabled_reason' ] === 'not_enabled' ) {
				continue;
			}

			$sources[ 'critical' ][ 'disabled_item_count' ]++;
			$sources[ 'critical' ][ 'disabled_groups' ][ $groupKey ] = $availability;
			if ( $availability[ 'disabled_reason' ] === 'upgrade_required' ) {
				$sources[ 'critical' ][ 'disabled_upgrade_count' ]++;
			}
		}

		return $sources;
	}

	private function bucketKeyForStatus( string $status ) :string {
		$status = StatusPriority::normalize( $status, 'good' );

		if ( $status === 'critical' ) {
			return 'critical';
		}
		if ( $status === 'warning' ) {
			return 'review';
		}

		return 'later';
	}

	/**
	 * @phpstan-param AttentionItem $item
	 */
	private function bucketKeyForAttentionItem( array $item ) :string {
		return $this->bucketKeyForStatus( $item[ 'severity' ] );
	}

	/**
	 * @param BucketSource $bucketSource
	 */
	private function buildSummaryText( array $bucketSource ) :string {
		$summaryParts = $this->buildSummaryParts( $bucketSource );

		if ( empty( $summaryParts ) ) {
			if ( $bucketSource[ 'healthy_item_count' ] > 0 ) {
				return __( 'Everything here is currently looking good.', 'wp-simple-firewall' );
			}
			if ( $bucketSource[ 'disabled_item_count' ] > 0 ) {
				return $this->buildDisabledSummaryText( $bucketSource );
			}
			return __( 'No items to review here.', 'wp-simple-firewall' );
		}

		return \implode( ', ', \array_slice( $summaryParts, 0, 2 ) );
	}

	/**
	 * @param BucketSource $bucketSource
	 * @return list<string>
	 */
	private function buildSummaryParts( array $bucketSource ) :array {
		// Files left unlocked aren't changes to look at, so they're named apart from File Locker's changes.
		$counts = \array_fill_keys( \array_merge( \array_keys( $this->getGroupDefinitions() ), [ 'file_locker_unlocked' ] ), 0 );

		foreach ( $bucketSource[ 'attention_items' ] as $item ) {
			$countKey = $item[ 'key' ] === 'file_locker_unlocked'
				? $item[ 'key' ]
				: $this->groupDefinitions()->groupKeyForSummaryKey( $item[ 'key' ] );
			$counts[ $countKey ] += $item[ 'count' ];
		}

		return $this->buildOrderedSummaryParts( $counts, false );
	}

	/**
	 * @param array<string,int> $counts
	 * @return list<string>
	 */
	private function buildOrderedSummaryParts( array $counts, bool $useChecksLabel ) :array {
		\arsort( $counts );
		$parts = [];

		foreach ( $counts as $groupKey => $count ) {
			if ( $count < 1 ) {
				continue;
			}
			$parts[] = $this->summaryLabelForGroup( $groupKey, $count, $useChecksLabel );
		}

		return $parts;
	}

	private function summaryLabelForGroup( string $groupKey, int $count, bool $useChecksLabel ) :string {
		switch ( $groupKey ) {
			case 'vulnerabilities':
				return \sprintf(
					/* translators: %s: number of vulnerable plugins and themes */
					_n( '%s vulnerable asset', '%s vulnerable assets', $count, 'wp-simple-firewall' ),
					$count
				);

			case 'abandoned':
				return \sprintf(
					/* translators: %s: number of abandoned assets */
					_n( '%s abandoned asset', '%s abandoned assets', $count, 'wp-simple-firewall' ),
					$count
				);

			case 'hidden_plugins':
				return \sprintf(
					/* translators: %s: number of cloaked plugins */
					_n( '%s cloaked plugin', '%s cloaked plugins', $count, 'wp-simple-firewall' ),
					$count
				);

			case 'wpcontent':
				return $this->groupDefinitions()->sectionLabelForGroupKey( $groupKey );

			case 'wordpress':
				// Counted once, however many files changed: the box itself says how many.
				return __( 'WordPress files changed', 'wp-simple-firewall' );

			case 'plugins':
				return \sprintf(
					/* translators: %s: number of plugins with changed files */
					_n( '%s plugin with changed files', '%s plugins with changed files', $count, 'wp-simple-firewall' ),
					$count
				);

			case 'themes':
				return \sprintf(
					/* translators: %s: number of themes with changed files */
					_n( '%s theme with changed files', '%s themes with changed files', $count, 'wp-simple-firewall' ),
					$count
				);

			case 'malware':
				return \sprintf(
					/* translators: %s: number of malware detections */
					_n( '%s potential malware detection', '%s potential malware detections', $count, 'wp-simple-firewall' ),
					$count
				);

			case 'file_locker':
				return \sprintf(
					/* translators: %s: number of file changes */
					_n( '%s file change', '%s file changes', $count, 'wp-simple-firewall' ),
					$count
				);

			case 'file_locker_unlocked':
				return \sprintf(
					/* translators: %s: number of critical files not locked */
					_n( '%s critical file not locked', '%s critical files not locked', $count, 'wp-simple-firewall' ),
					$count
				);

			case 'maintenance':
				return \sprintf(
					$useChecksLabel
						? /* translators: %s: number of checks */
							_n( '%s check', '%s checks', $count, 'wp-simple-firewall' )
						: /* translators: %s: number of to-do items. */
							_n( '%s to-do', '%s to-dos', $count, 'wp-simple-firewall' ),
					$count
				);

			default:
				return \sprintf(
					/* translators: %s: number of items */
					_n( '%s item', '%s items', $count, 'wp-simple-firewall' ),
					$count
				);
		}
	}

	/**
	 * @return array<string,array{
	 *   label:string,
	 *   meta:string,
	 *   icon_class:string
	 * }>
	 */
	private function getBucketDefinitions() :array {
		$labels = ActionsQueueLandingSectionsBuilder::tabLabels();
		return [
			'critical' => [
				'label' => $labels[ 'critical' ],
				'meta' => __( 'Critical queue', 'wp-simple-firewall' ),
				'icon_class' => 'bi bi-exclamation-triangle-fill',
			],
			'review' => [
				'label' => $labels[ 'review' ],
				'meta' => __( 'Review queue', 'wp-simple-firewall' ),
				'icon_class' => 'bi bi-eye-fill',
			],
		];
	}

	/**
	 * @param BucketSource $bucketSource
	 */
	private function bucketStatus( array $bucketSource ) :string {
		if ( $bucketSource[ 'item_count' ] > 0 ) {
			return empty( $bucketSource[ 'attention_items' ] )
				? 'warning'
				: StatusPriority::highest( \array_column( $bucketSource[ 'attention_items' ], 'severity' ), 'warning' );
		}

		if ( $bucketSource[ 'healthy_item_count' ] > 0 ) {
			return 'good';
		}

		if ( $bucketSource[ 'disabled_item_count' ] > 0 ) {
			return 'neutral';
		}

		return 'neutral';
	}

	/**
	 * @param BucketSource $bucketSource
	 */
	private function buildBucketHeaderSummary( string $bucketLabel, array $bucketSource ) :string {
		if ( $bucketSource[ 'item_count' ] > 0 ) {
			return $this->presentation()->buildBucketFocusText( $bucketLabel, $bucketSource[ 'item_count' ] );
		}

		if ( $bucketSource[ 'healthy_item_count' ] > 0 ) {
			return __( 'Everything here is currently looking good.', 'wp-simple-firewall' );
		}

		if ( $bucketSource[ 'disabled_item_count' ] > 0 ) {
			return $this->buildDisabledSummaryText( $bucketSource );
		}

		return __( 'There is nothing to review here right now.', 'wp-simple-firewall' );
	}

	/**
	 * @param BucketSource $bucketSource
	 * @return array<string,string>
	 */
	private function buildBucketHeaderOverrides( array $bucketSource ) :array {
		if ( $bucketSource[ 'item_count' ] > 0
			|| $bucketSource[ 'healthy_item_count' ] > 0
			|| $bucketSource[ 'disabled_item_count' ] < 1 ) {
			return [];
		}

		return [
			'focus'        => $bucketSource[ 'disabled_upgrade_count' ] === $bucketSource[ 'disabled_item_count' ]
				? __( 'Upgrade your plan to unlock these protections.', 'wp-simple-firewall' )
				: __( 'Set up these protections before they can run.', 'wp-simple-firewall' ),
			'next_step'    => __( 'Open a protection to switch it on or review the upgrade option.', 'wp-simple-firewall' ),
			'badge'        => $this->presentation()->buildLaneBadge( $bucketSource[ 'disabled_item_count' ] ),
			'badge_status' => 'neutral',
			'color_key'    => 'neutral',
		];
	}

	/**
	 * @param BucketSource $bucketSource
	 */
	private function buildDisabledSummaryText( array $bucketSource ) :string {
		if ( $bucketSource[ 'disabled_upgrade_count' ] === $bucketSource[ 'disabled_item_count' ] ) {
			return __( 'Some protections here require a Pro plan before they can run.', 'wp-simple-firewall' );
		}

		if ( $bucketSource[ 'disabled_upgrade_count' ] > 0 ) {
			return __( 'Some protections here need setup or a Pro plan before they can run.', 'wp-simple-firewall' );
		}

		return __( 'Some protections here are available but not enabled yet.', 'wp-simple-firewall' );
	}

	/**
	 * @param BucketSource $bucketSource
	 */
	private function buildBucketDisplayCount( array $bucketSource ) :int {
		if ( $bucketSource[ 'item_count' ] > 0 ) {
			return $bucketSource[ 'item_count' ];
		}

		if ( $bucketSource[ 'healthy_item_count' ] > 0 ) {
			return 0;
		}

		return $bucketSource[ 'disabled_item_count' ];
	}

	/**
	 * @return array<string,GroupDefinition>
	 */
	private function getGroupDefinitions() :array {
		return $this->groupDefinitions()->all();
	}

	private function groupDefinitions() :ActionsQueueGroupDefinitions {
		if ( $this->groupDefinitions === null ) {
			$this->groupDefinitions = new ActionsQueueGroupDefinitions();
		}

		return $this->groupDefinitions;
	}

	private function presentation() :ActionsQueueDrillDownPresentationBuilder {
		if ( $this->presentation === null ) {
			$this->presentation = new ActionsQueueDrillDownPresentationBuilder();
		}

		return $this->presentation;
	}

	private function summaryRowBuilder() :ActionsQueueCompactSummaryRowBuilder {
		if ( $this->summaryRowBuilder === null ) {
			$this->summaryRowBuilder = new ActionsQueueCompactSummaryRowBuilder();
		}

		return $this->summaryRowBuilder;
	}

	protected function scanAvailability() :ScansResultsRailTabAvailability {
		if ( $this->scanAvailability === null ) {
			$this->scanAvailability = new ScansResultsRailTabAvailability();
		}

		return $this->scanAvailability;
	}
}
