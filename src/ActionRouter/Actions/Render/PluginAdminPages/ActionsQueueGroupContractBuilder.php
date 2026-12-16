<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Tool\StatusPriority;

/**
 * @phpstan-import-type AttentionItem from \FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildAttentionItems
 * @phpstan-import-type GroupData from ActionsQueueGroupsBuilder
 * @phpstan-import-type GroupSectionData from ActionsQueueGroupsBuilder
 * @phpstan-import-type GroupManagementLink from ActionsQueueGroupsBuilder
 * @phpstan-import-type ActionsQueueScopeCounts from ActionsQueueScanResultScopeStateBuilder
 * @phpstan-import-type CompactSummaryRow from ActionsQueueCompactSummaryRowBuilder
 * @phpstan-type GroupSeed array{
 *   key:string,
 *   definition_key:string,
 *   label:string,
 *   item_count:int,
 *   queue_count?:int,
 *   status:string,
 *   narrative:string,
 *   detail_shell:'asset_cards'|'direct_table'|'maintenance',
 *   icon_class_override?:string,
 *   management_links:list<GroupManagementLink>,
 *   heading_drawer_json?:string,
 *   is_interactive_override?:bool,
 *   is_pro_upsell?:bool,
 *   enable_dialog_json?:string,
 *   status_label_override?:string,
 *   header_summary_override?:string,
 *   header_focus_override?:string,
 *   header_next_step_override?:string,
 *   header_badge_override?:string,
 *   header_badge_status_override?:string,
 *   header_color_key_override?:string,
 *   render_action_class_override?:class-string<\FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\BaseRender>,
 *   render_action_data_override?:array<string,mixed>,
 *   attention_items:list<AttentionItem>,
 *   maintenance_rows:list<CompactSummaryRow>,
 *   ignored_rows?:list<CompactSummaryRow>,
 *   summary_row:array{}|CompactSummaryRow
 * }
 * @phpstan-type ResolvedGroups array{
 *   groups_indexed:array<string,GroupData>,
 *   active_sections:list<GroupSectionData>,
 *   healthy_sections:list<GroupSectionData>
 * }
 * @phpstan-type GroupSectionEntry array{
 *   section_key:string,
 *   heading_label:string,
 *   heading_icon:string,
 *   group:GroupData
 * }
 */
class ActionsQueueGroupContractBuilder {

	use StandardStatusMapping;

	private ActionsQueueGroupDefinitions $groupDefinitions;
	private ActionsQueueDrillDownPresentationBuilder $presentation;
	private ActionsQueueAssetMetadataResolver $assetMetadataResolver;
	private ScanResultsDisplayOptions $queueScanResultsOptions;
	private ActionsQueueScanResultScopeStateBuilder $scanResultScopeStateBuilder;
	private ActionsQueueScanResultScopeResolver $scanResultScopeResolver;

	public function __construct(
		ActionsQueueGroupDefinitions $groupDefinitions,
		ActionsQueueDrillDownPresentationBuilder $presentation,
		?ActionsQueueAssetMetadataResolver $assetMetadataResolver = null,
		?ScanResultsDisplayOptions $queueScanResultsOptions = null,
		?ActionsQueueScanResultScopeStateBuilder $scanResultScopeStateBuilder = null,
		?ActionsQueueScanResultScopeResolver $scanResultScopeResolver = null
	) {
		$this->groupDefinitions = $groupDefinitions;
		$this->presentation = $presentation;
		$this->assetMetadataResolver = $assetMetadataResolver ?? new ActionsQueueAssetMetadataResolver();
		$this->queueScanResultsOptions = $queueScanResultsOptions ?? new ScanResultsDisplayOptions();
		$this->scanResultScopeResolver = $scanResultScopeResolver ?? new ActionsQueueScanResultScopeResolver();
		$this->scanResultScopeStateBuilder = $scanResultScopeStateBuilder ?? new ActionsQueueScanResultScopeStateBuilder(
			null,
			$this->queueScanResultsOptions
		);
	}

	/**
	 * @param list<GroupSeed> $resolvedSeeds
	 * @return ResolvedGroups
	 */
	public function buildResolvedGroups( string $bucketLabel, array $resolvedSeeds ) :array {
		$partitionedGroups = $this->partitionResolvedGroups( $bucketLabel, $resolvedSeeds );

		return [
			'groups_indexed'   => $partitionedGroups[ 'groups_indexed' ],
			'active_sections'  => $this->buildActiveSections( $partitionedGroups[ 'active_entries' ] ),
			'healthy_sections' => $this->buildHealthySections( $partitionedGroups[ 'healthy_entries' ] ),
		];
	}

	/**
	 * @return GroupData
	 */
	public function buildEmptyGroup( string $groupKey, string $bucketLabel ) :array {
		$assetGroup = $this->buildEmptyScopedAssetGroup( $groupKey, $bucketLabel );
		if ( $assetGroup !== null ) {
			return $assetGroup;
		}

		return $this->buildDefinitionEmptyGroup( $groupKey, $bucketLabel );
	}

	/**
	 * @return GroupData
	 */
	private function buildDefinitionEmptyGroup( string $groupKey, string $bucketLabel ) :array {
		$definition = $this->groupDefinitions->definitionForGroupKey( $groupKey );
		$narrative = __( 'No matching items remain in this group.', 'wp-simple-firewall' );
		$renderActionData = $definition[ 'render_action_data' ];
		$headerOverrides = $this->buildIgnoredHeaderOverridesForGroup(
			$definition[ 'key' ],
			$renderActionData
		);
		$selection = $this->presentation->buildGroupSelection(
			$bucketLabel,
			$groupKey,
			$definition[ 'label' ],
			'good',
			$definition[ 'icon_class' ],
			0,
			$definition[ 'detail_shell' ],
			$this->buildDetailRenderAction(
				$definition[ 'render_action_class' ],
				$renderActionData
			),
			$narrative,
			$headerOverrides
		);

		return [
			'key'                 => $groupKey,
			'label'               => $definition[ 'label' ],
			'item_count'          => 0,
			'queue_count'         => 0,
			'status'              => 'good',
			'status_label'        => $this->standardStatusLabel( 'good' ),
			'icon_class'          => $definition[ 'icon_class' ],
			'detail_shell'        => $definition[ 'detail_shell' ],
			'card_type'           => $definition[ 'card_type' ],
			'narrative'           => $narrative,
			'drill_hint'          => '',
			'drill_icon'          => 'bi bi-search',
			'management_links'    => [],
			'heading_drawer_json' => '',
			'is_interactive'      => false,
			'is_pro_upsell'      => false,
			'enable_dialog_json' => '',
			'render_action_data'  => $renderActionData,
			'maintenance_rows'    => [],
			'ignored_rows'        => [],
			'summary_row'         => [],
			'selection'           => $selection,
		];
	}

	/**
	 * @return GroupData|null
	 */
	private function buildEmptyScopedAssetGroup( string $groupKey, string $bucketLabel ) :?array {
		[ 'definition_key' => $definitionKey, 'asset_key' => $assetKey ] = $this->parseScopedAssetGroupKey( $groupKey );
		if ( $definitionKey === '' || $assetKey === '' ) {
			return null;
		}

		$assetType = $definitionKey === 'plugins' ? 'plugin' : 'theme';
		$metadata = $this->assetMetadataResolver->resolve( $assetType, $assetKey );
		if ( $metadata === null ) {
			return null;
		}

		$narrative = __( 'No matching items remain in this group.', 'wp-simple-firewall' );
		$renderActionData = $this->queueScanResultsOptions->buildSubjectActionData(
			$metadata[ 'subject_type' ],
			$metadata[ 'subject_id' ]
		);
		$headerOverrides = $this->buildIgnoredHeaderOverridesForGroup(
			$definitionKey,
			$renderActionData
		);
		$selection = $this->presentation->buildGroupSelection(
			$bucketLabel,
			$groupKey,
			$metadata[ 'title' ],
			'good',
			$metadata[ 'icon_class' ],
			0,
			'direct_table',
			$this->buildDetailRenderAction(
				ActionsQueueAssetFileStatusDetail::class,
				$renderActionData
			),
			$narrative,
			$headerOverrides
		);

		return [
			'key'                 => $groupKey,
			'label'               => $metadata[ 'title' ],
			'item_count'          => 0,
			'queue_count'         => 0,
			'status'              => 'good',
			'status_label'        => $this->standardStatusLabel( 'good' ),
			'icon_class'          => $metadata[ 'icon_class' ],
			'detail_shell'        => 'direct_table',
			'card_type'           => 'expandable',
			'narrative'           => $narrative,
			'drill_hint'          => '',
			'drill_icon'          => 'bi bi-search',
			'management_links'    => [],
			'heading_drawer_json' => '',
			'is_interactive'      => false,
			'is_pro_upsell'      => false,
			'enable_dialog_json' => '',
			'render_action_data'  => $renderActionData,
			'maintenance_rows'    => [],
			'ignored_rows'        => [],
			'summary_row'         => [],
			'selection'           => $selection,
		];
	}

	/**
	 * @param list<GroupSeed> $resolvedSeeds
	 * @return array{
	 *   groups_indexed:array<string,GroupData>,
	 *   active_entries:list<GroupSectionEntry>,
	 *   healthy_entries:list<GroupSectionEntry>
	 * }
	 */
	private function partitionResolvedGroups( string $bucketLabel, array $resolvedSeeds ) :array {
		$indexed = [];
		$activeEntries = [];
		$healthyEntries = [];

		foreach ( $resolvedSeeds as $seed ) {
			$group = $this->resolveSeed( $bucketLabel, $seed );
			$indexed[ $group[ 'key' ] ] = $group;
			$entry = [
				'section_key'   => $this->groupDefinitions->sectionKeyForGroupKey( $seed[ 'definition_key' ] ),
				'heading_label' => $this->groupDefinitions->sectionLabelForGroupKey( $seed[ 'definition_key' ] ),
				'heading_icon'  => $this->groupDefinitions->sectionIconForGroupKey( $seed[ 'definition_key' ] ),
				'group'         => $group,
			];
			if ( $this->isActiveStatus( $group[ 'status' ] ) ) {
				$activeEntries[] = $entry;
			}
			else {
				$healthyEntries[] = $entry;
			}
		}

		$activeSectionKeys = \array_column( $activeEntries, 'section_key' );
		foreach ( $healthyEntries as $index => $entry ) {
			if ( $entry[ 'section_key' ] !== '' && \in_array( $entry[ 'section_key' ], $activeSectionKeys, true ) ) {
				$activeEntries[] = $entry;
				unset( $healthyEntries[ $index ] );
			}
		}

		return [
			'groups_indexed'  => $indexed,
			'active_entries'  => $activeEntries,
			'healthy_entries' => \array_values( $healthyEntries ),
		];
	}

	/**
	 * @phpstan-param GroupSeed $seed
	 * @return GroupData
	 */
	private function resolveSeed( string $bucketLabel, array $seed ) :array {
		$definition = $this->groupDefinitions->definitionForGroupKey( $seed[ 'definition_key' ] );
		$iconClass = $seed[ 'icon_class_override' ] ?? $definition[ 'icon_class' ];
		$narrative = $seed[ 'narrative' ] !== ''
			? $seed[ 'narrative' ]
			: $this->buildNarrative( $seed[ 'definition_key' ], $seed[ 'item_count' ] );
		$renderActionClass = $seed[ 'render_action_class_override' ] ?? $definition[ 'render_action_class' ];
		$isInteractive = $seed[ 'is_interactive_override' ]
			?? ( $renderActionClass !== null && $this->determineInteractivity( $seed ) );
		$renderActionData = $seed[ 'render_action_data_override' ]
			?? $definition[ 'render_action_data' ];
		// Enable and upgrade rows open a dialog, so keep their explanation even if old findings remain.
		$scopeCounts = !empty( $seed[ 'is_pro_upsell' ] ) || !empty( $seed[ 'enable_dialog_json' ] )
			? null
			: $this->buildScanResultsScopeCountsForGroup( $seed[ 'definition_key' ], $renderActionData );
		if ( $this->shouldExposeHiddenDirectTableGroup( $seed, $scopeCounts ) ) {
			$isInteractive = true;
			$renderActionData = $definition[ 'render_action_data' ];
		}
		if ( $isInteractive && $scopeCounts !== null && $scopeCounts[ 'predicted_clean_count' ] > 0 ) {
			$predictions = $this->scanResultScopeStateBuilder->predictionSummary( $scopeCounts[ 'predicted_clean_count' ] );
			$narrative = $scopeCounts[ 'active_count' ] > 0 ? $narrative.' '.$predictions : $predictions;
		}
		$seedHeaderOverrides = \array_filter( [
			'summary'      => $seed[ 'header_summary_override' ] ?? '',
			'focus'        => $seed[ 'header_focus_override' ] ?? '',
			'next_step'    => $seed[ 'header_next_step_override' ] ?? '',
			'badge'        => $seed[ 'header_badge_override' ] ?? '',
			'badge_status' => $seed[ 'header_badge_status_override' ] ?? '',
			'color_key'    => $seed[ 'header_color_key_override' ] ?? '',
		], static fn( string $value ) :bool => $value !== '' );
		$headerOverrides = \array_merge(
			$this->buildIgnoredHeaderOverridesFromScopeCounts( $scopeCounts ),
			$seedHeaderOverrides
		);
		$selection = $this->presentation->buildGroupSelection(
			$bucketLabel,
			$seed[ 'key' ],
			$seed[ 'label' ],
			$seed[ 'status' ],
			$iconClass,
			$seed[ 'item_count' ],
			$seed[ 'detail_shell' ],
			$this->buildDetailRenderAction( $renderActionClass, $renderActionData ),
			$narrative,
			$headerOverrides
		);

		return [
			'key'                 => $seed[ 'key' ],
			'label'               => $seed[ 'label' ],
			// What's inside it, such as files to look at, for its own text and link.
			'item_count'          => $seed[ 'item_count' ],
			// What it adds to the queue's counts: one for a plugin or theme, or for WordPress's files.
			'queue_count'         => $seed[ 'queue_count' ] ?? $seed[ 'item_count' ],
			'status'              => $seed[ 'status' ],
			'status_label'        => $seed[ 'status_label_override' ] ?? $this->standardStatusLabel( $seed[ 'status' ] ),
			'icon_class'          => $iconClass,
			'detail_shell'        => $seed[ 'detail_shell' ],
			'card_type'           => $definition[ 'card_type' ],
			'narrative'           => $narrative,
			'drill_hint'          => $this->buildDrillHint(
				$seed[ 'definition_key' ],
				$seed[ 'item_count' ],
				$seed[ 'detail_shell' ],
				$seed[ 'status' ]
			),
			'drill_icon'          => $this->isFileLockerToManage( $seed[ 'definition_key' ], $seed[ 'status' ] )
				? 'bi bi-file-lock2'
				: 'bi bi-search',
			'management_links'    => $seed[ 'management_links' ],
			'heading_drawer_json' => $seed[ 'heading_drawer_json' ] ?? '',
			'is_interactive'      => $isInteractive,
			'is_pro_upsell'      => (bool)( $seed[ 'is_pro_upsell' ] ?? false ),
			'enable_dialog_json' => $seed[ 'enable_dialog_json' ] ?? '',
			'render_action_data'  => $renderActionData,
			'maintenance_rows'    => $seed[ 'maintenance_rows' ],
			'ignored_rows'        => $seed[ 'ignored_rows' ] ?? [],
			'summary_row'         => $seed[ 'summary_row' ],
			'selection'           => $selection,
		];
	}

	private function buildNarrative( string $definitionKey, int $itemCount ) :string {
		switch ( $definitionKey ) {
			case 'vulnerabilities':
				return \sprintf(
					/* translators: %s: number of plugins and themes */
					_n( '%s plugin/theme contains known vulnerabilities.', '%s plugins/themes contain known vulnerabilities.', $itemCount, 'wp-simple-firewall' ),
					$itemCount
				);

			case 'abandoned':
				return \sprintf(
					/* translators: %s: number of abandoned plugins and themes */
					_n( '%s abandoned asset needs review.', '%s abandoned assets need review.', $itemCount, 'wp-simple-firewall' ),
					$itemCount
				);

			case 'hidden_plugins':
				return \sprintf(
					/* translators: %s: number of cloaked plugins */
					_n( '%s cloaked plugin needs review.', '%s cloaked plugins need review.', $itemCount, 'wp-simple-firewall' ),
					$itemCount
				);

			case 'wpcontent':
				return __( 'Plugins and services can create files in wp-content. Shield cannot verify their origin. This finding alone does not indicate malware.', 'wp-simple-firewall' );

			case 'wordpress':
			case 'plugins':
			case 'themes':
				return \sprintf(
					/* translators: %s: number of files */
					_n( '%s file needs review.', '%s files need review.', $itemCount, 'wp-simple-firewall' ),
					$itemCount
				);

			case 'malware':
				return \sprintf(
					/* translators: %s: number of suspected malware results */
					_n( '%s potential malware result needs review.', '%s potential malware results need review.', $itemCount, 'wp-simple-firewall' ),
					$itemCount
				);

			case 'file_locker':
				return \sprintf(
					/* translators: %s: number of locked file changes */
					_n( '%s locked file change needs review.', '%s locked file changes need review.', $itemCount, 'wp-simple-firewall' ),
					$itemCount
				);

			case 'maintenance':
				return \sprintf(
					/* translators: %s: number of to-do items */
					_n( '%s to-do needs review.', '%s to-dos need review.', $itemCount, 'wp-simple-firewall' ),
					$itemCount
				);

			default:
				return \sprintf(
					/* translators: %s: number of items */
					_n( '%s item needs review.', '%s items need review.', $itemCount, 'wp-simple-firewall' ),
					$itemCount
				);
		}
	}

	/**
	 * File Locker with no changed files to look at (only those are critical) is in the queue for files left
	 * unlocked, or as passing: its row manages the locks.
	 */
	private function isFileLockerToManage( string $definitionKey, string $status ) :bool {
		return $definitionKey === 'file_locker' && $status !== 'critical';
	}

	private function buildDrillHint( string $definitionKey, int $itemCount, string $detailShell, string $status ) :string {
		if ( $this->isFileLockerToManage( $definitionKey, $status ) ) {
			return __( 'Manage', 'wp-simple-firewall' );
		}
		if ( $itemCount < 1 || $detailShell === 'maintenance' || $status === 'good' ) {
			return '';
		}

		switch ( $definitionKey ) {
			case 'wordpress':
			case 'plugins':
			case 'themes':
			case 'wpcontent':
			case 'malware':
			case 'file_locker':
				/* translators: %s: number of files */
				$pattern = _n( 'View %s file', 'View %s files', $itemCount, 'wp-simple-firewall' );
				break;

			default:
				return '';
		}

		return \sprintf( $pattern, number_format_i18n( $itemCount ) );
	}

	private function buildActiveSections( array $entries ) :array {
		$sections = $this->buildSectionsMap( $entries );
		\usort( $sections, fn( array $left, array $right ) :int => $this->compareActiveSections( $left, $right ) );

		return \array_values( \array_map( function ( array $section ) :array {
			\usort( $section[ 'groups' ], fn( array $left, array $right ) :int => $this->compareGroups( $left, $right, false ) );
			return [
				'heading_label' => $section[ 'heading_label' ],
				'heading_icon'  => $section[ 'heading_icon' ],
				'groups'        => $section[ 'groups' ],
			];
		}, $sections ) );
	}

	/**
	 * @param list<GroupSectionEntry> $entries
	 * @return list<GroupSectionData>
	 */
	private function buildHealthySections( array $entries ) :array {
		\usort( $entries, fn( array $left, array $right ) :int => $this->compareHealthyEntries( $left, $right ) );
		$sections = $this->buildSectionsMap( $entries );

		return \array_values( \array_map( function ( array $section ) :array {
			return [
				'heading_label' => $section[ 'heading_label' ],
				'heading_icon'  => $section[ 'heading_icon' ],
				'groups'        => $section[ 'groups' ],
			];
		}, $sections ) );
	}

	/**
	 * @param list<GroupSectionEntry> $entries
	 * @return list<array{
	 *   section_key:string,
	 *   heading_label:string,
	 *   heading_icon:string,
	 *   groups:list<GroupData>
	 * }>
	 */
	private function buildSectionsMap( array $entries ) :array {
		$sections = [];
		foreach ( $entries as $entry ) {
			$sectionKey = $entry[ 'section_key' ];
			if ( !isset( $sections[ $sectionKey ] ) ) {
				$sections[ $sectionKey ] = [
					'section_key'    => $sectionKey,
					'heading_label'  => $entry[ 'heading_label' ],
					'heading_icon'   => $entry[ 'heading_icon' ],
					'groups'        => [],
				];
			}
			$sections[ $sectionKey ][ 'groups' ][] = $entry[ 'group' ];
		}

		return \array_values( $sections );
	}

	/**
	 * @param array{section_key:string,heading_label:string,heading_icon:string,groups:list<GroupData>} $left
	 * @param array{section_key:string,heading_label:string,heading_icon:string,groups:list<GroupData>} $right
	 */
	private function compareActiveSections( array $left, array $right ) :int {
		$statusCmp = StatusPriority::rank( StatusPriority::highest( \array_column( $right[ 'groups' ], 'status' ) ) )
			<=> StatusPriority::rank( StatusPriority::highest( \array_column( $left[ 'groups' ], 'status' ) ) );
		if ( $statusCmp !== 0 ) {
			return $statusCmp;
		}

		$sectionCmp = $this->sectionOrderForSectionKey( $left[ 'section_key' ] ) <=> $this->sectionOrderForSectionKey( $right[ 'section_key' ] );
		if ( $sectionCmp !== 0 ) {
			return $sectionCmp;
		}

		return \strcmp( $left[ 'heading_label' ], $right[ 'heading_label' ] );
	}

	/**
	 * @phpstan-param GroupSectionEntry $left
	 * @phpstan-param GroupSectionEntry $right
	 */
	private function compareHealthyEntries( array $left, array $right ) :int {
		$sectionCmp = $this->sectionOrderForSectionKey( $left[ 'section_key' ] ) <=> $this->sectionOrderForSectionKey( $right[ 'section_key' ] );
		if ( $sectionCmp !== 0 ) {
			return $sectionCmp;
		}

		if ( $left[ 'section_key' ] !== $right[ 'section_key' ] ) {
			return \strcmp( $left[ 'heading_label' ], $right[ 'heading_label' ] );
		}

		return $this->compareGroups( $left[ 'group' ], $right[ 'group' ], true );
	}

	/**
	 * @phpstan-param GroupData $left
	 * @phpstan-param GroupData $right
	 */
	private function compareGroups( array $left, array $right, bool $healthy ) :int {
		if ( $healthy ) {
			$healthyCmp = $this->healthyGroupOrder( $left[ 'status' ] ) <=> $this->healthyGroupOrder( $right[ 'status' ] );
			if ( $healthyCmp !== 0 ) {
				return $healthyCmp;
			}
		}
		else {
			$activeCmp = $this->activeGroupOrder( $left[ 'status' ] ) <=> $this->activeGroupOrder( $right[ 'status' ] );
			if ( $activeCmp !== 0 ) {
				return $activeCmp;
			}
		}

		$orderCmp = $this->groupDefinitions->sortOrderForGroupKey( $left[ 'key' ] ) <=> $this->groupDefinitions->sortOrderForGroupKey( $right[ 'key' ] );
		if ( $orderCmp !== 0 ) {
			return $orderCmp;
		}

		$countCmp = $right[ 'item_count' ] <=> $left[ 'item_count' ];
		if ( $countCmp !== 0 ) {
			return $countCmp;
		}

		return \strcmp( $left[ 'label' ], $right[ 'label' ] );
	}

	private function sectionOrderForSectionKey( string $sectionKey ) :int {
		if ( $sectionKey === '' ) {
			return 999;
		}

		return $this->groupDefinitions->sectionOrderForGroupKey( $sectionKey );
	}

	private function isActiveStatus( string $status ) :bool {
		return \in_array( StatusPriority::normalize( $status, 'info' ), [ 'critical', 'warning' ], true );
	}

	private function healthyGroupOrder( string $status ) :int {
		return StatusPriority::normalize( $status, 'info' ) === 'good' ? 0 : 1;
	}

	private function activeGroupOrder( string $status ) :int {
		return -StatusPriority::rank( $status );
	}

	/**
	 * @phpstan-param GroupSeed $seed
	 */
	private function determineInteractivity( array $seed ) :bool {
		return $seed[ 'detail_shell' ] !== 'maintenance'
			&& (
				!empty( $seed[ 'render_action_class_override' ] )
				|| !empty( $seed[ 'render_action_data_override' ] )
				|| $seed[ 'item_count' ] > 0
			);
	}

	/**
	 * @param array<string,mixed> $renderActionData
	 * @return array<string,string>
	 */
	private function buildIgnoredHeaderOverridesForGroup( string $definitionKey, array $renderActionData ) :array {
		return $this->buildIgnoredHeaderOverridesFromScopeCounts(
			$this->buildScanResultsScopeCountsForGroup( $definitionKey, $renderActionData )
		);
	}

	/**
	 * @phpstan-return ActionsQueueScopeCounts|null
	 */
	private function buildScanResultsScopeCountsForGroup( string $definitionKey, array $renderActionData ) :?array {
		$scope = $this->scanResultScopeResolver->resolveForGroup( $definitionKey, $renderActionData );
		if ( empty( $scope ) ) {
			return null;
		}

		try {
			return $this->scanResultScopeStateBuilder->buildCountsForActionScope(
				$scope[ 'type' ],
				$scope[ 'file' ]
			);
		}
		catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * @phpstan-param ActionsQueueScopeCounts|null $counts
	 * @return array<string,string>
	 */
	private function buildIgnoredHeaderOverridesFromScopeCounts( ?array $counts ) :array {
		if ( $counts === null ) {
			return [];
		}

		return $this->buildIgnoredHeaderOverridesFromState(
			$counts[ 'active_count' ],
			$counts[ 'ignored_count' ]
		);
	}

	/**
	 * @phpstan-param GroupSeed $seed
	 * @phpstan-param ActionsQueueScopeCounts|null $scopeCounts
	 */
	private function shouldExposeHiddenDirectTableGroup( array $seed, ?array $scopeCounts ) :bool {
		return $scopeCounts !== null
			   && ActionsQueueScanResultScopeStateBuilder::hasOnlyHiddenResults( $scopeCounts )
			   && (int)$seed[ 'item_count' ] === 0
			   && $seed[ 'detail_shell' ] === 'direct_table'
			   && \in_array( $seed[ 'definition_key' ], $this->groupDefinitions->directTableGroupKeysForHiddenResults(), true )
			   && StatusPriority::normalize( $seed[ 'status' ], 'good' ) === 'good';
	}

	/**
	 * @return array<string,string>
	 */
	private function buildIgnoredHeaderOverridesFromState( int $activeCount, int $ignoredCount ) :array {
		if ( $ignoredCount < 1 ) {
			return [];
		}

		if ( $activeCount > 0 ) {
			return [
				'summary'   => \sprintf(
					/* translators: %s: number of active results */
					_n(
						'%s active result needs review. Ignored results are hidden from active Actions Queue work.',
						'%s active results need review. Ignored results are hidden from active Actions Queue work.',
						$activeCount,
						'wp-simple-firewall'
					),
					\number_format_i18n( $activeCount )
				),
				'focus'     => \sprintf(
					/* translators: %1$s: number of active results, %2$s: number of ignored results */
					__( '%1$s active; %2$s ignored hidden from active work.', 'wp-simple-firewall' ),
					\number_format_i18n( $activeCount ),
					\number_format_i18n( $ignoredCount )
				),
				'next_step' => __( 'Review the active results. Use Display Results to include ignored results if needed.', 'wp-simple-firewall' ),
			];
		}

		return [
			'summary'   => __( 'No active results remain in this group. Ignored results are hidden from active Actions Queue work.', 'wp-simple-firewall' ),
			'focus'     => \sprintf(
				/* translators: %s: number of ignored results */
				_n(
					'%s ignored result is available.',
					'%s ignored results are available.',
					$ignoredCount,
					'wp-simple-firewall'
				),
				\number_format_i18n( $ignoredCount )
			),
			'next_step' => __( 'Use Display Results to show ignored results in the table.', 'wp-simple-firewall' ),
		];
	}

	/**
	 * @return array{definition_key:string,asset_key:string}
	 */
	private function parseScopedAssetGroupKey( string $groupKey ) :array {
		$definitionKey = \strstr( $groupKey, ':', true );
		if ( !\is_string( $definitionKey ) || !\in_array( $definitionKey, [ 'plugins', 'themes' ], true ) ) {
			return [
				'definition_key' => '',
				'asset_key'      => '',
			];
		}

		return [
			'definition_key' => $definitionKey,
			'asset_key'      => \ltrim( (string)\substr( $groupKey, \strlen( $definitionKey ) + 1 ), ':' ),
		];
	}

	/**
	 * @param class-string<\FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\BaseRender>|null $renderActionClass
	 *        null for a group with no detail to open
	 * @param array<string,mixed> $renderActionData
	 * @return array<string,mixed>
	 */
	private function buildDetailRenderAction( ?string $renderActionClass, array $renderActionData ) :array {
		return $renderActionClass === null ? [] : ActionData::BuildAjaxRender( $renderActionClass, $renderActionData );
	}

}
