<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\ActionsQueueItemIcons;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Tool\StatusPriority;
use FernleafSystems\Wordpress\Services\Services;

/**
 * @phpstan-import-type AttentionItem from \FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildAttentionItems
 * @phpstan-import-type BucketSource from ActionsQueueBucketsBuilder
 * @phpstan-import-type GroupManagementLink from ActionsQueueGroupsBuilder
 * @phpstan-import-type GroupSeed from ActionsQueueGroupContractBuilder
 * @phpstan-import-type MaintenanceQueueItem from MaintenanceQueueItemDisplayNormalizer
 * @phpstan-import-type QueueAssetSummaryRecord from ActionsQueueScanAssetCardsBuilder
 * @phpstan-import-type VulnerabilitySection from ScansVulnerabilitiesBuilder
 */
class ActionsQueueGroupSeedCollector {

	use PluginControllerConsumer;

	private ActionsQueueGroupDefinitions $groupDefinitions;
	private ScanResultsDisplayOptions $queueScanResultsOptions;
	private ActionsQueueMaintenanceGroupSeedBuilder $maintenanceSeedBuilder;
	private ActionsQueueGroupScanSource $scanSource;
	private ActionsQueueGroupMaintenanceSource $maintenanceSource;

	public function __construct(
		ActionsQueueGroupDefinitions $groupDefinitions,
		ScanResultsDisplayOptions $queueScanResultsOptions,
		ActionsQueueMaintenanceGroupSeedBuilder $maintenanceSeedBuilder,
		ActionsQueueGroupScanSource $scanSource,
		ActionsQueueGroupMaintenanceSource $maintenanceSource
	) {
		$this->groupDefinitions = $groupDefinitions;
		$this->queueScanResultsOptions = $queueScanResultsOptions;
		$this->maintenanceSeedBuilder = $maintenanceSeedBuilder;
		$this->scanSource = $scanSource;
		$this->maintenanceSource = $maintenanceSource;
	}

	/**
	 * @phpstan-param BucketSource $bucketSource
	 * @return list<GroupSeed>
	 */
	public function collect( string $bucketKey, array $bucketSource ) :array {
		$seeds = [];
		$maintenanceItemsByGroupKey = null;
		$maintenanceGroupsBuilt = [];
		$expandedAssetSources = [];
		$vulnerableExpanded = false;
		$abandonedExpanded = false;

		foreach ( $bucketSource[ 'attention_items' ] as $item ) {
			$summaryBehaviour = $this->groupDefinitions->summaryBehaviourForKey( $item[ 'key' ] );
			$definitionKey = $summaryBehaviour[ 'definition_key' ];

			switch ( $summaryBehaviour[ 'seed_strategy' ] ) {
				case 'asset_cards':
					$assetSource = $summaryBehaviour[ 'asset_source' ];
					if ( !isset( $expandedAssetSources[ $assetSource ] ) ) {
						$expandedAssetSources[ $assetSource ] = true;
						$seeds = \array_merge(
							$seeds,
							$this->buildAssetSeeds(
								$definitionKey,
								$assetSource,
								$this->attentionItemsForAssetSource( $bucketSource[ 'attention_items' ], $assetSource )
							)
						);
					}
					continue 2;

				case 'vulnerability_section':
					if ( $summaryBehaviour[ 'vulnerability_section' ] === 'vulnerable' && !$vulnerableExpanded ) {
						$vulnerableExpanded = true;
						$seeds = \array_merge(
							$seeds,
							$this->buildVulnerabilitySeeds(
								$summaryBehaviour[ 'definition_key' ],
								$this->scanSource->vulnerabilitySection( $summaryBehaviour[ 'vulnerability_section' ] ),
								$item
							)
						);
					}
					elseif ( $summaryBehaviour[ 'vulnerability_section' ] === 'abandoned' && !$abandonedExpanded ) {
						$abandonedExpanded = true;
						$seeds = \array_merge(
							$seeds,
							$this->buildVulnerabilitySeeds(
								$summaryBehaviour[ 'definition_key' ],
								$this->scanSource->vulnerabilitySection( $summaryBehaviour[ 'vulnerability_section' ] ),
								$item
							)
						);
					}
					continue 2;

				case 'cloaked_plugins':
					$this->mergeCloakedPluginsSeed( $seeds, $definitionKey, $item );
					continue 2;

				case 'file_locker_unlocked':
					$seeds[ $definitionKey ] = $this->buildUnlockedFileLockerSeed( $definitionKey, $item );
					continue 2;

				case 'maintenance':
					if ( $maintenanceItemsByGroupKey === null ) {
						$maintenanceItemsByGroupKey = $this->groupMaintenanceItemsByGroupKey(
							$this->activeMaintenanceItems(
								$this->maintenanceSource->itemsForBucket( $bucketSource, $bucketKey )
							)
						);
					}
					$groupKey = $this->groupDefinitions->reviewMaintenanceGroupKeyForItemKey( $item[ 'key' ] );
					if ( isset( $maintenanceGroupsBuilt[ $groupKey ] ) ) {
						continue 2;
					}
					if ( isset( $maintenanceItemsByGroupKey[ $groupKey ] ) ) {
						$seeds[] = $this->maintenanceSeedBuilder->build(
							$groupKey,
							$maintenanceItemsByGroupKey[ $groupKey ]
						);
						$maintenanceGroupsBuilt[ $groupKey ] = true;
					}
					continue 2;
			}

			$this->mergeAttentionSeed( $seeds, $definitionKey, $item );
		}

		return \array_values( \array_filter( $seeds, static fn( array $seed ) :bool => $seed[ 'label' ] !== '' ) );
	}

	/**
	 * @param array<int|string,GroupSeed> $seeds
	 * @phpstan-param AttentionItem $item
	 */
	private function mergeAttentionSeed( array &$seeds, string $definitionKey, array $item ) :void {
		$seedKey = $definitionKey;
		if ( !isset( $seeds[ $seedKey ] ) ) {
			$definition = $this->groupDefinitions->definitionForGroupKey( $definitionKey );
			$seeds[ $seedKey ] = [
				'key'              => $definitionKey,
				'definition_key'   => $definitionKey,
				'label'            => $definition[ 'label' ],
				'item_count'       => 0,
				'status'           => 'good',
				'narrative'        => '',
				'detail_shell'     => $definition[ 'detail_shell' ],
				'management_links' => [],
				'attention_items'  => [],
				'maintenance_rows' => [],
				'summary_row'      => [],
			];
		}

		$seeds[ $seedKey ][ 'item_count' ] += $item[ 'count' ];
		$seeds[ $seedKey ][ 'status' ] = StatusPriority::highest( [
			$seeds[ $seedKey ][ 'status' ],
			$item[ 'severity' ],
		], 'good' );
		$seeds[ $seedKey ][ 'attention_items' ][] = $item;
		unset( $seeds[ $seedKey ][ 'render_action_data_override' ] );
	}

	/**
	 * Critical files left unlocked: File Locker's row manages the locks, rather than listing changes to look at.
	 * @phpstan-param AttentionItem $item
	 * @return GroupSeed
	 */
	private function buildUnlockedFileLockerSeed( string $definitionKey, array $item ) :array {
		$definition = $this->groupDefinitions->definitionForGroupKey( $definitionKey );
		$statusLabel = __( 'Not all locked', 'wp-simple-firewall' );

		return [
			'key'                          => $definitionKey,
			'definition_key'               => $definitionKey,
			'label'                        => $definition[ 'label' ],
			'item_count'                   => $item[ 'count' ],
			'status'                       => $item[ 'severity' ],
			'narrative'                    => $item[ 'description' ],
			'detail_shell'                 => $definition[ 'detail_shell' ],
			'management_links'             => [],
			'is_interactive_override'      => true,
			'attention_items'              => [ $item ],
			'maintenance_rows'             => [],
			'summary_row'                  => [],
			'status_label_override'        => $statusLabel,
			'header_summary_override'      => $item[ 'description' ],
			'header_focus_override'        => __( 'Lock each critical file so any change to it is caught.', 'wp-simple-firewall' ),
			'header_next_step_override'    => __( 'Open File Locker and lock the files that are not locked yet.', 'wp-simple-firewall' ),
			'header_badge_override'        => $statusLabel,
			'header_badge_status_override' => 'neutral',
			'header_color_key_override'    => 'neutral',
		];
	}

	/**
	 * Each cloaked plugin is listed in the queue itself, with its actions.
	 * @param array<int|string,GroupSeed> $seeds
	 * @phpstan-param AttentionItem $item
	 */
	private function mergeCloakedPluginsSeed( array &$seeds, string $definitionKey, array $item ) :void {
		$rows = $this->scanSource->cloakedPluginRows();
		if ( $rows[ 'active' ] === [] ) {
			return;
		}

		$this->mergeAttentionSeed( $seeds, $definitionKey, $item );
		$seeds[ $definitionKey ] = \array_merge( $seeds[ $definitionKey ], [
			'maintenance_rows' => $rows[ 'active' ],
			'ignored_rows'     => $rows[ 'ignored' ],
		] );
	}

	/**
	 * @param list<AttentionItem> $attentionItems
	 * @return list<GroupSeed>
	 */
	private function buildAssetSeeds( string $definitionKey, string $assetSource, array $attentionItems ) :array {
		if ( $attentionItems === [] ) {
			return [];
		}

		$activeItem = $attentionItems[ 0 ];
		$seeds = [];
		foreach ( $this->scanSource->activeAssetSummariesForSource( $assetSource ) as $summary ) {
			$fileCount = \max( 0, (int)( $summary[ 'count_badge' ] ?? 0 ) );
			if ( $fileCount < 1 ) {
				continue;
			}

			$seeds[] = $this->buildScopedAssetSeed(
				$definitionKey,
				$summary,
				StatusPriority::normalize( $activeItem[ 'severity' ], 'warning' ),
				$this->queueScanResultsOptions->buildSubjectActionData(
					$summary[ 'subject_type' ],
					$summary[ 'subject_id' ]
				),
				[ $activeItem ]
			);
		}

		return $seeds;
	}

	/**
	 * @param list<AttentionItem> $attentionItems
	 * @return list<AttentionItem>
	 */
	private function attentionItemsForAssetSource( array $attentionItems, string $assetSource ) :array {
		return \array_values( \array_filter(
			$attentionItems,
			function ( array $item ) use ( $assetSource ) :bool {
				$summaryBehaviour = $this->groupDefinitions->summaryBehaviourForKey( $item[ 'key' ] );
				return $summaryBehaviour[ 'seed_strategy' ] === 'asset_cards'
					&& ( $summaryBehaviour[ 'asset_source' ] ?? '' ) === $assetSource;
			}
		) );
	}

	/**
	 * @phpstan-param VulnerabilitySection $section
	 * @phpstan-param AttentionItem $item
	 * @return list<GroupSeed>
	 */
	private function buildVulnerabilitySeeds( string $definitionKey, array $section, array $item ) :array {
		if ( $section[ 'count' ] === 0 ) {
			return [];
		}

		$item[ 'count' ] = $section[ 'count' ];
		$item[ 'severity' ] = $section[ 'status' ];
		$seeds = [];
		$this->mergeAttentionSeed( $seeds, $definitionKey, $item );
		// Each affected plugin or theme is listed in the queue itself, with its actions, rather than
		// behind a page that holds the same list.
		$rowBuilder = new ActionsQueueCompactSummaryRowBuilder();
		$seeds[ $definitionKey ][ 'maintenance_rows' ] = $rowBuilder->buildForAssets( $section[ 'items' ] );
		$seeds[ $definitionKey ][ 'ignored_rows' ] = $rowBuilder->buildForAssets( $section[ 'ignored_items' ] );
		$seeds[ $definitionKey ][ 'management_links' ] = $this->buildAssetManagementLinks(
			$definitionKey,
			\array_column( \array_merge( $section[ 'items' ], $section[ 'ignored_items' ] ), 'asset_type' )
		);
		return \array_values( $seeds );
	}

	/**
	 * Where the group's plugins and themes are managed, from its heading rather than from each of its rows: the Plugins
	 * screen (only the vulnerable ones, for vulnerabilities), and the Themes screen.
	 * @param list<string> $assetTypes
	 * @return list<GroupManagementLink>
	 */
	private function buildAssetManagementLinks( string $definitionKey, array $assetTypes ) :array {
		$icons = new ActionsQueueItemIcons();
		$links = [];
		if ( \in_array( 'plugin', $assetTypes, true ) ) {
			$isVulnerable = $definitionKey === 'vulnerabilities';
			$links[] = [
				'label'      => $isVulnerable
					? __( 'Manage Vulnerable Plugins', 'wp-simple-firewall' )
					: __( 'Manage Plugins', 'wp-simple-firewall' ),
				'href'       => $isVulnerable
					? self::con()->plugin_urls->vulnerablePlugins()
					: Services::WpGeneral()->getAdminUrl_Plugins(),
				'target'     => '_blank',
				'rel'        => 'noopener noreferrer',
				'icon_class' => $icons->iconClassForScanKey( 'plugins' ),
			];
		}
		if ( \in_array( 'theme', $assetTypes, true ) ) {
			$links[] = [
				'label'      => __( 'Manage Themes', 'wp-simple-firewall' ),
				'href'       => Services::WpGeneral()->getAdminUrl_Themes(),
				'target'     => '_blank',
				'rel'        => 'noopener noreferrer',
				'icon_class' => $icons->iconClassForScanKey( 'themes' ),
			];
		}
		return $links;
	}

	/**
	 * @param QueueAssetSummaryRecord $summary
	 * @param list<AttentionItem> $attentionItems
	 * @return GroupSeed
	 */
	private function buildScopedAssetSeed(
		string $definitionKey,
		array $summary,
		string $status,
		array $renderActionData,
		array $attentionItems
	) :array {
		return [
			'key'              => $definitionKey.':'.$summary[ 'key' ],
			'definition_key'   => $definitionKey,
			'label'            => $summary[ 'title' ],
			'item_count'       => \max( 0, (int)( $summary[ 'count_badge' ] ?? 0 ) ),
			'status'           => $status,
			'narrative'        => $summary[ 'stat_text' ],
			'detail_shell'     => 'direct_table',
			'management_links' => [],
			'render_action_class_override' => ActionsQueueAssetFileStatusDetail::class,
			'render_action_data_override'  => $renderActionData,
			'attention_items'  => $attentionItems,
			'maintenance_rows' => [],
			'summary_row'      => [],
		];
	}

	/**
	 * @param list<MaintenanceQueueItem> $maintenanceItems
	 * @return list<MaintenanceQueueItem>
	 */
	private function activeMaintenanceItems( array $maintenanceItems ) :array {
		return \array_values( \array_filter(
			$maintenanceItems,
			static fn( array $maintenanceItem ) :bool => \in_array(
				StatusPriority::normalize( $maintenanceItem[ 'severity' ], 'good' ),
				[ 'critical', 'warning' ],
				true
			)
		) );
	}

	/**
	 * @param list<MaintenanceQueueItem> $maintenanceItems
	 * @return array<string,list<MaintenanceQueueItem>>
	 */
	private function groupMaintenanceItemsByGroupKey( array $maintenanceItems ) :array {
		$grouped = [];

		foreach ( $maintenanceItems as $item ) {
			$grouped[ $this->groupDefinitions->reviewMaintenanceGroupKeyForItemKey( $item[ 'key' ] ) ][] = $item;
		}

		return $grouped;
	}
}
