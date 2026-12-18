<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\BuildOptionsForDisplay;

/**
 * Lays out the Actions Queue landing: a section for each lane (Fix now, Review next), whether or not anything in
 * it needs action, then one for what's passing and one for what the plan doesn't cover or is turned off. Each
 * section holds boxes, so the template only draws them.
 *
 * @phpstan-import-type BucketData from ActionsQueueBucketsBuilder
 * @phpstan-import-type BucketSelection from ActionsQueueDrillDownPresentationBuilder
 * @phpstan-import-type GroupData from ActionsQueueGroupsBuilder
 * @phpstan-import-type GroupsLayerData from ActionsQueueGroupsBuilder
 * @phpstan-import-type HealthyRow from ActionsQueueBucketsBuilder
 * @phpstan-type LandingEntry array{
 *   group:GroupData,
 *   bucket_selection:BucketSelection
 * }
 * @phpstan-type HeadedEntry array{
 *   group:GroupData,
 *   bucket_selection:BucketSelection,
 *   heading:string,
 *   icon_class:string,
 *   is_to_do:bool
 * }
 * @phpstan-type LandingBox array{
 *   type:'shared'|'group'|'passing',
 *   kind:string,
 *   heading:string,
 *   icon_class:string,
 *   collapsible:bool,
 *   starts_open:bool,
 *   two_columns:bool,
 *   count:int,
 *   entries:list<LandingEntry>,
 *   rows:list<HealthyRow>
 * }
 * @phpstan-type LandingSection array{
 *   key:string,
 *   status:string,
 *   label:string,
 *   tab_label:string,
 *   icon_class:string,
 *   count:int,
 *   show_count:bool,
 *   summary:string,
 *   breakdown:list<array{label:string,count:int}>,
 *   selection_json:string,
 *   is_open:bool,
 *   empty_text:string,
 *   ignored_count:int,
 *   boxes:list<LandingBox>,
 *   is_selected_tab:bool
 * }
 */
class ActionsQueueLandingSectionsBuilder {

	/** @return array<string,string> */
	public static function tabLabels() :array {
		return [
			'critical'    => __( 'Fix now', 'wp-simple-firewall' ),
			'review'      => __( 'Review next', 'wp-simple-firewall' ),
			'passing'     => __( 'Passing', 'wp-simple-firewall' ),
			'not_covered' => __( 'Not covered', 'wp-simple-firewall' ),
		];
	}

	/**
	 * Each kind of problem gets a box of its own: Shield's own to-dos first (choosing a report email, while Shield holds
	 * alerts for it, and scans that can't run), then the most serious. Anything else follows in the order it came.
	 */
	private const KIND_ORDER = [ 'maintenance_shield', 'wordpress', 'malware', 'file_locker', 'vulnerabilities', 'plugins', 'themes' ];

	/**
	 * Housekeeping on plugins and themes closes a lane, always in this order, whatever each holds or has ignored.
	 * Each item is a name and a button or two, so they list two to a line where there's room.
	 */
	private const CLOSING_KIND_ORDER = [ 'wp_plugins_updates', 'wp_plugins_inactive', 'wp_themes_updates', 'wp_themes_inactive' ];

	/**
	 * @param list<BucketData>              $buckets
	 * @param array<string,GroupsLayerData> $bucketGroups the groups of each lane that has any
	 * @param list<HealthyRow>              $healthyRows
	 * @param list<string>                  $aggregateGroupKeys groups that gather several maintenance items
	 * @return list<LandingSection>
	 */
	public function build( array $buckets, array $bucketGroups, array $healthyRows, array $aggregateGroupKeys ) :array {
		$lanes = [];
		$passingCandidates = [];
		$notCoveredCandidates = [];
		$activeKeys = [];

		$hasOpenLane = false;
		foreach ( $buckets as $bucket ) {
			$laneEntries = [];
			$toDoEntries = [];

			$layer = $bucketGroups[ $bucket[ 'key' ] ] ?? null;
			$tagged = $layer === null ? [] : \array_merge(
				\array_map( fn( array $s ) :array => [ $s, false ], $layer[ 'active_sections' ] ),
				\array_map( fn( array $s ) :array => [ $s, true ], $layer[ 'healthy_sections' ] )
			);
			foreach ( $tagged as [ $groupSection, $isHealthySection ] ) {
				foreach ( $groupSection[ 'groups' ] as $group ) {
					$entry = [
						'group'            => $group,
						'bucket_selection' => $layer[ 'bucket_selection' ],
						'heading'          => $groupSection[ 'heading_label' ],
						'icon_class'       => $groupSection[ 'heading_icon' ],
						'is_to_do'         => false,
					];
					if ( $group[ 'is_pro_upsell' ] || $group[ 'enable_dialog_json' ] !== '' ) {
						$notCoveredCandidates[] = $entry;
					}
					elseif ( $group[ 'status' ] !== 'good' && !$isHealthySection ) {
						$entry[ 'is_to_do' ] = true;
						$laneEntries[] = $entry;
						$toDoEntries[] = $entry;
						$activeKeys[] = $group[ 'key' ];
					}
					elseif ( $this->countIgnored( $group ) > 0 ) {
						// Nothing left to do only because it's all ignored: that isn't passing. The group stays in
						// its lane, faded, so each item can be restored. It counts for nothing.
						$laneEntries[] = $entry;
						$activeKeys[] = $group[ 'key' ];
					}
					else {
						$passingCandidates[] = $entry;
					}
				}
			}
			$ignoredCount = (int)\array_sum( \array_map(
				fn( array $entry ) :int => $this->countIgnored( $entry[ 'group' ] ),
				$laneEntries
			) );

			// A lane with nothing to do stays, in green with a zero, and says so: a lane that came and went would
			// leave people wondering where it had gone. It starts folded, holding at most what was ignored. Of
			// the lanes with something to do, only the one that needs attention next starts open; the rest show a
			// one-line breakdown.
			$hasNothingToDo = empty( $toDoEntries );
			$isOpen = !$hasNothingToDo && !$hasOpenLane;
			// Review next is the longest lane, so its boxes start folded to a heading and a count.
			$boxes = $this->buildLaneBoxes( $laneEntries, $bucket[ 'key' ] === 'review' );
			$lanes[] = [
				'key'            => $bucket[ 'key' ],
				'status'         => $hasNothingToDo ? 'good' : $bucket[ 'status' ],
				'label'          => $bucket[ 'label' ],
				'tab_label'      => $bucket[ 'label' ],
				'icon_class'     => $hasNothingToDo ? 'bi bi-check-circle-fill' : $bucket[ 'icon_class' ],
				'count'          => $hasNothingToDo ? 0 : $bucket[ 'display_count' ],
				'show_count'     => true,
				'summary'        => $hasNothingToDo ? '' : $bucket[ 'summary_text' ],
				'breakdown'      => $this->buildBreakdown( $boxes ),
				'selection_json' => $bucket[ 'selection' ][ 'selection_json' ],
				'is_open'        => $isOpen,
				'empty_text'     => $hasNothingToDo ? $this->emptyLaneText( $bucket[ 'key' ] ) : '',
				// How many of the lane's items are ignored. A lane that says there's nothing to do says this too.
				'ignored_count'  => $ignoredCount,
				'boxes'          => $boxes,
				// As tabs, the lane that starts open is the one showing first.
				'is_selected_tab' => $isOpen,
			];
			$hasOpenLane = $hasOpenLane || !$hasNothingToDo;
		}

		// Each lane lists every group it doesn't flag as passing, so the same passing group can arrive from
		// several lanes, and a group one lane flags can arrive as passing from another. List each group once,
		// and only as passing when no lane needs it. A group gathering several maintenance items ("System",
		// "WordPress") would only repeat items already listed one by one, so passing lists the items themselves.
		$seen = \array_fill_keys( $activeKeys, true );
		$passing = [];
		foreach ( $passingCandidates as $entry ) {
			$key = $entry[ 'group' ][ 'key' ];
			if ( !isset( $seen[ $key ] ) && !\in_array( \explode( ':', $key )[ 0 ], $aggregateGroupKeys, true ) ) {
				$passing[] = $entry;
				$seen[ $key ] = true;
			}
		}
		$notCovered = [];
		foreach ( $notCoveredCandidates as $entry ) {
			$key = $entry[ 'group' ][ 'key' ];
			if ( !isset( $seen[ $key ] ) ) {
				$notCovered[] = $entry;
				$seen[ $key ] = true;
			}
		}

		// A passing check can show both as a group and as a summary row; list it once, and never when it needs
		// action.
		$passingLabels = \array_map( fn( array $e ) :string => \mb_strtolower( $e[ 'group' ][ 'label' ] ), $passing );
		$healthyRows = \array_values( \array_filter(
			$healthyRows,
			fn( array $row ) :bool => !\in_array( \mb_strtolower( $row[ 'title' ] ), $passingLabels, true )
									  && !isset( $seen[ $row[ 'group_key' ] ] )
		) );

		$sections = $lanes;
		$passingSection = $this->buildPassingSection( $passing, $healthyRows );
		if ( $passingSection !== null ) {
			$sections[] = $passingSection;
		}
		if ( !empty( $notCovered ) ) {
			$sections[] = $this->buildNotCoveredSection( $notCovered );
		}

		// With nothing to do in any lane, none starts open, and the first section is the tab showing.
		if ( !$hasOpenLane ) {
			$sections[ 0 ][ 'is_selected_tab' ] = true;
		}
		return $sections;
	}

	private function emptyLaneText( string $bucketKey ) :string {
		return $bucketKey === 'critical'
			? __( 'There are no items that require your immediate attention.', 'wp-simple-firewall' )
			: __( 'There are no items that need to be reviewed.', 'wp-simple-firewall' );
	}

	/**
	 * How many of a group's items someone has ignored: those with a way back. What Shield leaves out by itself,
	 * such as its own loader among the cloaked plugins, isn't one of them.
	 * @param GroupData $group
	 */
	private function countIgnored( array $group ) :int {
		return \count( \array_filter(
			\array_merge( $group[ 'maintenance_rows' ], $group[ 'ignored_rows' ] ),
			fn( array $row ) :bool => $row[ 'is_ignored' ]
									  && \in_array( 'unignore', \array_column( $row[ 'actions' ], 'kind' ), true )
		) );
	}

	/**
	 * How much of a group still needs doing, as the lane counts it: for a group that lists its items, those not
	 * ignored; otherwise what it adds to the queue's counts, so a plugin with changed files is one however many
	 * of its files changed.
	 * @param GroupData $group
	 */
	private function countStillToDo( array $group ) :int {
		if ( $group[ 'card_type' ] !== 'category' ) {
			return $group[ 'queue_count' ];
		}
		return empty( $group[ 'maintenance_rows' ] )
			? 1
			: \count( \array_filter( $group[ 'maintenance_rows' ], fn( array $row ) :bool => !$row[ 'is_ignored' ] ) );
	}

	/**
	 * A folded lane's one-line summary of what still needs doing: its boxes, in the order they open, each with
	 * the count its heading shows.
	 * @param list<LandingBox> $boxes
	 * @return list<array{label:string,count:int}>
	 */
	private function buildBreakdown( array $boxes ) :array {
		$breakdown = [];
		foreach ( $boxes as $box ) {
			if ( $box[ 'count' ] > 0 ) {
				$breakdown[] = [
					'label' => $box[ 'type' ] === 'shared' && $box[ 'heading' ] !== ''
						? $box[ 'heading' ]
						: $box[ 'entries' ][ 0 ][ 'group' ][ 'label' ],
					'count' => $box[ 'count' ],
				];
			}
		}
		return $breakdown;
	}

	/**
	 * What a box's heading counts: what its groups still need doing. Groups left in the lane only for their
	 * ignored items count for nothing.
	 * @param list<HeadedEntry> $entries
	 */
	private function countBoxToDo( array $entries ) :int {
		return (int)\array_sum( \array_map(
			fn( array $entry ) :int => $entry[ 'is_to_do' ] ? $this->countStillToDo( $entry[ 'group' ] ) : 0,
			$entries
		) );
	}

	/**
	 * A lane's entries gathered by kind of problem, the kinds in the order the lane shows them.
	 * @param list<HeadedEntry> $entries
	 * @return array<string,list<HeadedEntry>>
	 */
	private function entriesByKind( array $entries ) :array {
		$byKind = [];
		foreach ( $entries as $entry ) {
			$byKind[ \explode( ':', $entry[ 'group' ][ 'key' ] )[ 0 ] ][] = $entry;
		}
		$kinds = \array_merge(
			\array_intersect( self::KIND_ORDER, \array_keys( $byKind ) ),
			\array_diff( \array_keys( $byKind ), self::KIND_ORDER, self::CLOSING_KIND_ORDER ),
			\array_intersect( self::CLOSING_KIND_ORDER, \array_keys( $byKind ) )
		);
		return \array_replace( \array_fill_keys( $kinds, [] ), $byKind );
	}

	/**
	 * Groups shown as single rows share a box for their kind, under that kind's heading; a group that lists its
	 * items brings its own heading and box.
	 * @param list<HeadedEntry> $laneEntries
	 * @return list<LandingBox>
	 */
	private function buildLaneBoxes( array $laneEntries, bool $collapsible ) :array {
		$kindHeadings = $this->kindHeadings();
		$boxes = [];
		foreach ( $this->entriesByKind( $laneEntries ) as $kind => $kindEntries ) {
			$single = [];
			$listed = [];
			foreach ( $kindEntries as $entry ) {
				if ( $this->listsItsItems( $entry[ 'group' ] ) ) {
					$listed[] = $entry;
				}
				else {
					$single[] = $entry;
				}
			}
			if ( !empty( $single ) ) {
				$first = $single[ 0 ];
				$heading = $kindHeadings[ $kind ] ?? $first[ 'heading' ];
				$boxes[] = $this->box(
					'shared',
					(string)$kind,
					$heading,
					$first[ 'group' ][ 'icon_class' ] !== '' ? $first[ 'group' ][ 'icon_class' ] : $first[ 'icon_class' ],
					$collapsible && $heading !== '',
					$this->entries( $single ),
					[],
					false,
					false,
					$this->countBoxToDo( $single )
				);
			}
			foreach ( $listed as $entry ) {
				$boxes[] = $this->box(
					'group', (string)$kind, '', '', $collapsible, $this->entries( [ $entry ] ), [],
					\in_array( $kind, self::CLOSING_KIND_ORDER, true ),
					ActionsQueueGroupDefinitions::startsOpen( $entry[ 'group' ][ 'key' ] ),
					$this->countBoxToDo( [ $entry ] )
				);
			}
		}
		return $boxes;
	}

	/**
	 * @param list<HeadedEntry> $passing
	 * @param list<HealthyRow> $healthyRows
	 * @return LandingSection|null
	 */
	private function buildPassingSection( array $passing, array $healthyRows ) :?array {
		$count = \count( $passing ) + \count( $healthyRows );
		if ( $count === 0 ) {
			return null;
		}

		// Shield's own protections first, then WordPress and the server.
		$boxes = \array_values( \array_filter( [
			$this->box(
				'passing', '', __( 'Shield protections', 'wp-simple-firewall' ), 'bi bi-shield-check', false,
				$this->entries( \array_filter( $passing, fn( array $e ) :bool => $e[ 'group' ][ 'detail_shell' ] !== 'maintenance' ) ),
				\array_values( \array_filter( $healthyRows, fn( array $r ) :bool => $r[ 'zone' ] === 'scans' ) )
			),
			$this->box(
				'passing', '', __( 'System', 'wp-simple-firewall' ), 'bi bi-hdd-stack', false,
				$this->entries( \array_filter( $passing, fn( array $e ) :bool => $e[ 'group' ][ 'detail_shell' ] === 'maintenance' ) ),
				\array_values( \array_filter( $healthyRows, fn( array $r ) :bool => $r[ 'zone' ] === 'maintenance' ) )
			),
		], fn( array $box ) :bool => !empty( $box[ 'entries' ] ) || !empty( $box[ 'rows' ] ) ) );

		$names = \array_values( \array_filter( \array_merge(
			\array_map( fn( array $e ) :string => $e[ 'group' ][ 'label' ], $passing ),
			\array_map( fn( array $r ) :string => $r[ 'title' ], $healthyRows )
		), fn( string $name ) :bool => $name !== '' ) );

		return [
			'key'            => 'passing',
			'status'         => 'good',
			/* translators: %s: number of checks */
			'label'          => \sprintf( __( '%s checks passing', 'wp-simple-firewall' ), $count ),
			'tab_label'      => self::tabLabels()[ 'passing' ],
			'icon_class'     => 'bi bi-check-circle-fill',
			'count'          => $count,
			'show_count'     => false,
			'summary'        => \count( $names ) > 3
				? \sprintf(
					/* translators: %1$s: comma-separated names of the first three checks, %2$s: number of additional checks. */
					__( '%1$s and %2$s more', 'wp-simple-firewall' ),
					\implode( ', ', \array_slice( $names, 0, 3 ) ),
					\count( $names ) - 3
				)
				: \implode( ', ', $names ),
			'breakdown'      => [],
			'selection_json' => '',
			'is_open'        => false,
			'empty_text'     => '',
			'ignored_count'  => 0,
			'boxes'          => $boxes,
			'is_selected_tab' => false,
		];
	}

	/**
	 * What isn't being checked, in a box for each reason: what's switched off, which can be turned on from here,
	 * then what the site's plan doesn't include. Only the second is a matter of upgrading, so the section takes
	 * Pro's padlock and colour only when that is all it holds.
	 * @param non-empty-list<HeadedEntry> $notCovered
	 * @return LandingSection
	 */
	private function buildNotCoveredSection( array $notCovered ) :array {
		$isSwitchedOff = fn( array $entry ) :bool => $entry[ 'group' ][ 'enable_dialog_json' ] !== '';
		$switchedOff = \array_values( \array_filter( $notCovered, $isSwitchedOff ) );
		$outsidePlan = \array_values( \array_filter( $notCovered, fn( array $entry ) :bool => !$isSwitchedOff( $entry ) ) );

		return [
			'key'            => 'not_covered',
			'status'         => empty( $switchedOff ) ? 'pro' : 'neutral',
			'label'          => self::tabLabels()[ 'not_covered' ],
			'tab_label'      => self::tabLabels()[ 'not_covered' ],
			'icon_class'     => empty( $switchedOff ) ? 'bi bi-lock-fill' : 'bi bi-slash-circle',
			'count'          => \count( $notCovered ),
			'show_count'     => true,
			'summary'        => \implode( ', ', \array_map(
				fn( array $entry ) :string => $entry[ 'group' ][ 'label' ],
				\array_merge( $switchedOff, $outsidePlan )
			) ),
			'breakdown'      => [],
			'selection_json' => '',
			'is_open'        => false,
			'empty_text'     => '',
			'ignored_count'  => 0,
			'boxes'          => \array_values( \array_filter( [
				$this->box( 'shared', '', __( 'Switched off', 'wp-simple-firewall' ), 'bi bi-toggle-off', false, $this->entries( $switchedOff ) ),
				$this->box( 'shared', '', BuildOptionsForDisplay::outsidePlanLabel(), 'bi bi-lock-fill', false, $this->entries( $outsidePlan ) ),
			], fn( array $box ) :bool => !empty( $box[ 'entries' ] ) ) ),
			'is_selected_tab' => false,
		];
	}

	/**
	 * @param GroupData $group
	 */
	private function listsItsItems( array $group ) :bool {
		return $group[ 'card_type' ] === 'category' || !empty( $group[ 'maintenance_rows' ] ) || !empty( $group[ 'ignored_rows' ] );
	}

	/**
	 * @param iterable<array{group:GroupData,bucket_selection:BucketSelection}> $entries
	 * @return list<LandingEntry>
	 */
	private function entries( iterable $entries ) :array {
		$list = [];
		foreach ( $entries as $entry ) {
			$list[] = [
				'group'            => $entry[ 'group' ],
				'bucket_selection' => $entry[ 'bucket_selection' ],
			];
		}
		return $list;
	}

	/**
	 * @param 'shared'|'group'|'passing' $type
	 * @param list<LandingEntry> $entries
	 * @param list<HealthyRow>   $rows
	 * @return LandingBox
	 */
	private function box( string $type, string $kind, string $heading, string $iconClass, bool $collapsible, array $entries, array $rows = [], bool $twoColumns = false, bool $startsOpen = false, int $count = 0 ) :array {
		return [
			'type'        => $type,
			'kind'        => $kind,
			'heading'     => $heading,
			'icon_class'  => $iconClass,
			'collapsible' => $collapsible,
			'starts_open' => $startsOpen,
			'two_columns' => $twoColumns,
			'count'       => $count,
			'entries'     => $entries,
			'rows'        => $rows,
		];
	}

	/**
	 * @return array<string,string>
	 */
	private function kindHeadings() :array {
		return [
			'wordpress'   => __( 'WordPress files', 'wp-simple-firewall' ),
			'malware'     => __( 'PHP malware', 'wp-simple-firewall' ),
			'file_locker' => __( 'Critical File Locker', 'wp-simple-firewall' ),
			'plugins'     => __( 'Plugins with scan results', 'wp-simple-firewall' ),
			'themes'      => __( 'Themes with scan results', 'wp-simple-firewall' ),
		];
	}
}
