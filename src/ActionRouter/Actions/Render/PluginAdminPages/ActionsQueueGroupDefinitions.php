<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\BaseRender;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Scans\Results\{
	FileLocker,
	Malware,
	Plugins,
	Themes,
	Wordpress
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\ActionsQueueItemIcons;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;

/**
 * @phpstan-type GroupDefinition array{
 *   key:string,
 *   label:string,
 *   sort_order:int,
 *   section_key:string,
 *   section_order:int,
 *   section_label:string,
 *   icon_class:string,
 *   detail_shell:'asset_cards'|'direct_table'|'maintenance',
 *   card_type:'expandable'|'category',
 *   summary_keys:list<string>,
 *   healthy_interaction_mode:'none'|'default_detail',
 *   render_action_class:class-string<BaseRender>|null,
 *   render_action_data:array<string,mixed>
 * }
 * @phpstan-type GroupMetadata array{
 *   sort_order:int,
 *   section_key:string,
 *   section_order:int,
 *   detail_shell:'asset_cards'|'direct_table'|'maintenance',
 *   card_type:'expandable'|'category',
 *   healthy_interaction_mode:'none'|'default_detail',
 *   render_action_class:class-string<BaseRender>|null,
 *   render_action_data:'scan_results'|array<string,mixed>
 * }
 * @phpstan-type SummaryBehaviour array{
 *   definition_key:string,
 *   seed_strategy:'attention_aggregate'|'asset_cards'|'vulnerability_section'|'cloaked_plugins'|'file_locker_unlocked'|'maintenance',
 *   asset_source?:'plugins'|'themes',
 *   vulnerability_section?:'vulnerable'|'abandoned'
 * }
 */
class ActionsQueueGroupDefinitions {

	/**
	 * @var array<string,GroupMetadata>
	 */
	private const GROUP_METADATA = [
		// A null render action is a group listed in the queue itself, with no separate detail to open.
		'wordpress' => [
			'sort_order'               => 2,
			'section_key'              => 'wordpress',
			'section_order'            => 0,
			'detail_shell'             => 'direct_table',
			'card_type'                => 'expandable',
			'healthy_interaction_mode' => 'none',
			'render_action_class'      => Wordpress::class,
			'render_action_data'       => 'scan_results',
		],
		'wpcontent' => [
			'sort_order'               => 3,
			'section_key'              => 'wpcontent',
			'section_order'            => 0,
			'detail_shell'             => 'direct_table',
			'card_type'                => 'expandable',
			'healthy_interaction_mode' => 'none',
			'render_action_class'      => Wordpress::class,
			'render_action_data'       => 'scan_results',
		],
		'plugins' => [
			'sort_order'               => 3,
			'section_key'              => 'wordpress',
			'section_order'            => 0,
			'detail_shell'             => 'asset_cards',
			'card_type'                => 'expandable',
			'healthy_interaction_mode' => 'none',
			'render_action_class'      => Plugins::class,
			'render_action_data'       => 'scan_results',
		],
		'themes' => [
			'sort_order'               => 4,
			'section_key'              => 'wordpress',
			'section_order'            => 0,
			'detail_shell'             => 'asset_cards',
			'card_type'                => 'expandable',
			'healthy_interaction_mode' => 'none',
			'render_action_class'      => Themes::class,
			'render_action_data'       => 'scan_results',
		],
		'vulnerabilities' => [
			'sort_order'               => 0,
			'section_key'              => 'vulnerabilities',
			'section_order'            => 1,
			'detail_shell'             => 'direct_table',
			'card_type'                => 'expandable',
			'healthy_interaction_mode' => 'none',
			'render_action_class'      => null,
			'render_action_data'       => [],
		],
		'abandoned' => [
			'sort_order'               => 1,
			'section_key'              => 'vulnerabilities',
			'section_order'            => 1,
			'detail_shell'             => 'direct_table',
			'card_type'                => 'expandable',
			'healthy_interaction_mode' => 'none',
			'render_action_class'      => null,
			'render_action_data'       => [],
		],
		'hidden_plugins' => [
			'sort_order'               => 2,
			'section_key'              => 'vulnerabilities',
			'section_order'            => 1,
			'detail_shell'             => 'direct_table',
			'card_type'                => 'expandable',
			'healthy_interaction_mode' => 'none',
			'render_action_class'      => null,
			'render_action_data'       => [],
		],
		'malware' => [
			'sort_order'               => 5,
			'section_key'              => 'wordpress',
			'section_order'            => 0,
			'detail_shell'             => 'direct_table',
			'card_type'                => 'expandable',
			'healthy_interaction_mode' => 'none',
			'render_action_class'      => Malware::class,
			'render_action_data'       => 'scan_results',
		],
		'file_locker' => [
			'sort_order'               => 6,
			'section_key'              => 'wordpress',
			'section_order'            => 0,
			'detail_shell'             => 'asset_cards',
			'card_type'                => 'expandable',
			'healthy_interaction_mode' => 'default_detail',
			'render_action_class'      => FileLocker::class,
			'render_action_data'       => 'scan_results',
		],
		'maintenance' => [
			'sort_order'               => 7,
			'section_key'              => '',
			'section_order'            => 99,
			'icon_class'               => 'bi bi-wrench',
			'detail_shell'             => 'maintenance',
			'card_type'                => 'category',
			'healthy_interaction_mode' => 'none',
			'render_action_class'      => null,
			'render_action_data'       => [],
		],
	];

	private const SUMMARY_BEHAVIOUR_OVERRIDES = [
		'plugin_files' => [
			'definition_key' => 'plugins',
			'seed_strategy'  => 'asset_cards',
			'asset_source'   => 'plugins',
		],
		'theme_files' => [
			'definition_key' => 'themes',
			'seed_strategy'  => 'asset_cards',
			'asset_source'   => 'themes',
		],
		'vulnerable_assets' => [
			'definition_key'        => 'vulnerabilities',
			'seed_strategy'         => 'vulnerability_section',
			'vulnerability_section' => 'vulnerable',
		],
		'abandoned' => [
			'definition_key'        => 'abandoned',
			'seed_strategy'         => 'vulnerability_section',
			'vulnerability_section' => 'abandoned',
		],
		'hidden_plugins' => [
			'definition_key' => 'hidden_plugins',
			'seed_strategy'  => 'cloaked_plugins',
		],
		'file_locker_unlocked' => [
			'definition_key' => 'file_locker',
			'seed_strategy'  => 'file_locker_unlocked',
		],
	];

	/**
	 * Shield's own to-dos and its configuration come first and start open; the other groups start folded to their
	 * heading.
	 */
	private const REVIEW_MAINTENANCE_GROUPS = [
		'maintenance_shield' => [
			'icon_key'    => 'maintenance_shield',
			'starts_open' => true,
			'item_keys'   => [
				'scans_blocked',
				'report_email',
			],
		],
		'maintenance_configuration' => [
			'icon_key'    => 'configuration',
			'starts_open' => true,
			'item_keys'   => [
				'configuration',
			],
		],
		'maintenance_system' => [
			'icon_key'  => 'system_ssl_certificate',
			'item_keys' => [
				'system_lib_openssl',
				'system_ssl_certificate',
				'system_php_version',
			],
		],
		'maintenance_wordpress' => [
			'icon_key'  => 'wp_updates',
			'item_keys' => [
				'wp_updates',
				'wp_db_password',
				'default_admin_user',
				'admin_two_factor',
			],
		],
	];

	/**
	 * @var array<string,GroupDefinition>|null
	 */
	private ?array $definitions = null;

	private ScanResultsDisplayOptions $queueScanResultsOptions;

	public function __construct( ?ScanResultsDisplayOptions $queueScanResultsOptions = null ) {
		$this->queueScanResultsOptions = $queueScanResultsOptions ?? new ScanResultsDisplayOptions();
	}

	/**
	 * @return array<string,GroupDefinition>
	 */
	public function all() :array {
		if ( $this->definitions !== null ) {
			return $this->definitions;
		}

		$definitions = [];
		$itemIcons = new ActionsQueueItemIcons();

		foreach ( PluginNavs::actionsQueueScanDefinitions() as $key => $scanDefinition ) {
			$metadata = self::GROUP_METADATA[ $key ];
			$labelOverride = $this->labelOverrideForGroupKey( $key );
			$definitions[ $key ] = [
				'key'                      => $key,
				'label'                    => $labelOverride !== '' ? $labelOverride : $scanDefinition[ 'label' ],
				'sort_order'               => $metadata[ 'sort_order' ],
				'section_key'              => $metadata[ 'section_key' ],
				'section_order'            => $metadata[ 'section_order' ],
				'section_label'            => $this->sectionLabelOverrideForGroupKey( $key ),
				'icon_class'               => $metadata[ 'icon_class' ] ?? $itemIcons->iconClassForScanKey( $key ),
				'detail_shell'             => $metadata[ 'detail_shell' ],
				'card_type'                => $metadata[ 'card_type' ],
				'summary_keys'             => $scanDefinition[ 'summary_keys' ],
				'healthy_interaction_mode' => $metadata[ 'healthy_interaction_mode' ],
				'render_action_class'      => $metadata[ 'render_action_class' ],
				'render_action_data'       => $this->renderActionDataForMode( $metadata[ 'render_action_data' ] )
					+ ( $key === 'wpcontent' ? [ 'scan_area' => 'wpcontent' ] : [] ),
			];
		}

		foreach ( $definitions as &$definition ) {
			$sectionKey = $definition[ 'section_key' ];
			if ( $definition[ 'section_label' ] === ''
				&& $sectionKey !== ''
				&& isset( $definitions[ $sectionKey ] ) ) {
				$ownerSectionLabel = $definitions[ $sectionKey ][ 'section_label' ];
				$definition[ 'section_label' ] = $ownerSectionLabel !== ''
					? $ownerSectionLabel
					: $definitions[ $sectionKey ][ 'label' ];
			}
		}
		unset( $definition );

		$maintenance = self::GROUP_METADATA[ 'maintenance' ];
		$definitions[ 'maintenance' ] = [
			'key'                      => 'maintenance',
			'label'                    => $this->labelOverrideForGroupKey( 'maintenance' ),
			'sort_order'               => $maintenance[ 'sort_order' ],
			'section_key'              => $maintenance[ 'section_key' ],
			'section_order'            => $maintenance[ 'section_order' ],
			'section_label'            => '',
			'icon_class'               => $maintenance[ 'icon_class' ],
			'detail_shell'             => $maintenance[ 'detail_shell' ],
			'card_type'                => $maintenance[ 'card_type' ],
			'summary_keys'             => [],
			'healthy_interaction_mode' => 'none',
			'render_action_class'      => $maintenance[ 'render_action_class' ],
			'render_action_data'       => [],
		];

		foreach ( self::REVIEW_MAINTENANCE_GROUPS as $groupKey => $group ) {
			$definitions[ $groupKey ] = [
				'key'                      => $groupKey,
				'label'                    => $this->reviewMaintenanceLabelForGroupKey( $groupKey ),
				'sort_order'               => $maintenance[ 'sort_order' ],
				'section_key'              => $maintenance[ 'section_key' ],
				'section_order'            => $maintenance[ 'section_order' ],
				'section_label'            => '',
				'icon_class'               => $itemIcons->iconClassForKey( $group[ 'icon_key' ] ),
				'detail_shell'             => $maintenance[ 'detail_shell' ],
				'card_type'                => $maintenance[ 'card_type' ],
				'summary_keys'             => [],
				'healthy_interaction_mode' => 'none',
				'render_action_class'      => $maintenance[ 'render_action_class' ],
				'render_action_data'       => [],
			];
		}

		$this->definitions = $definitions;
		return $this->definitions;
	}

	public function groupKeyForSummaryKey( string $summaryKey ) :string {
		return $this->summaryBehaviourForKey( $summaryKey )[ 'definition_key' ];
	}

	/**
	 * WP Content uses the same key for its scan row and group. Keep its destination
	 * consistent when the last active file is ignored and the row becomes healthy.
	 * @return 'critical'|'review'
	 */
	public static function scanBucketForKey( string $key ) :string {
		return $key === 'wpcontent' ? 'review' : 'critical';
	}

	/**
	 * @return list<string>
	 */
	public function criticalScanGroupKeys() :array {
		return \array_values( \array_filter(
			\array_keys( PluginNavs::actionsQueueScanDefinitions() ),
			static fn( string $key ) :bool => self::scanBucketForKey( $key ) === 'critical'
		) );
	}

	/**
	 * @return list<string>
	 */
	public function directTableGroupKeysForHiddenResults() :array {
		return [ 'wordpress', 'malware', 'wpcontent' ];
	}

	/**
	 * @deprecated Kept for queue builders loaded before an in-place update.
	 * @return list<string>
	 */
	public function ignoredOnlyDirectTableGroupKeys() :array {
		return $this->directTableGroupKeysForHiddenResults();
	}

	public function groupKeyForGroupKey( string $groupKey ) :string {
		if ( \strpos( $groupKey, ':' ) !== false ) {
			$definitionKey = \strstr( $groupKey, ':', true );
			if ( \is_string( $definitionKey ) && isset( $this->all()[ $definitionKey ] ) ) {
				return $definitionKey;
			}
		}

		return isset( $this->all()[ $groupKey ] )
			? $groupKey
			: 'maintenance';
	}

	/**
	 * @return GroupDefinition
	 */
	public function definitionForGroupKey( string $groupKey ) :array {
		return $this->all()[ $this->groupKeyForGroupKey( $groupKey ) ];
	}

	public function sortOrderForGroupKey( string $groupKey ) :int {
		return $this->definitionForGroupKey( $groupKey )[ 'sort_order' ];
	}

	public function sectionKeyForGroupKey( string $groupKey ) :string {
		return $this->definitionForGroupKey( $groupKey )[ 'section_key' ];
	}

	public function sectionOrderForGroupKey( string $groupKey ) :int {
		return $this->definitionForGroupKey( $groupKey )[ 'section_order' ];
	}

	public function sectionLabelForGroupKey( string $groupKey ) :string {
		return $this->definitionForGroupKey( $groupKey )[ 'section_label' ];
	}

	/**
	 * The icon beside a section's heading, so it reads like the group headings around it.
	 */
	public function sectionIconForGroupKey( string $groupKey ) :string {
		switch ( $this->sectionKeyForGroupKey( $groupKey ) ) {
			case 'wordpress':
				return 'bi bi-file-earmark-check';

			case 'wpcontent':
				return 'bi bi-folder2-open';

			case 'vulnerabilities':
				return 'bi bi-shield-exclamation';

			default:
				return '';
		}
	}

	/**
	 * @return SummaryBehaviour
	 */
	public function summaryBehaviourForKey( string $summaryKey ) :array {
		if ( isset( self::SUMMARY_BEHAVIOUR_OVERRIDES[ $summaryKey ] ) ) {
			return self::SUMMARY_BEHAVIOUR_OVERRIDES[ $summaryKey ];
		}

		$definition = PluginNavs::actionsQueueScanDefinitionForSummaryKey( $summaryKey );
		if ( $definition !== null ) {
			return [
				'definition_key' => $definition[ 'slug' ],
				'seed_strategy'  => 'attention_aggregate',
			];
		}

		return [
			'definition_key' => 'maintenance',
			'seed_strategy'  => 'maintenance',
		];
	}

	public function healthyInteractionModeForGroupKey( string $groupKey ) :string {
		return $this->definitionForGroupKey( $groupKey )[ 'healthy_interaction_mode' ];
	}

	public function reviewMaintenanceGroupKeyForItemKey( string $itemKey ) :string {
		foreach ( self::REVIEW_MAINTENANCE_GROUPS as $groupKey => $group ) {
			if ( \in_array( $itemKey, $group[ 'item_keys' ], true ) ) {
				return $groupKey;
			}
		}

		return $itemKey;
	}

	/**
	 * The groups that each gather several maintenance items under one heading.
	 * @return list<string>
	 */
	public function reviewMaintenanceAggregateGroupKeys() :array {
		return \array_keys( self::REVIEW_MAINTENANCE_GROUPS );
	}

	public function isReviewMaintenanceAggregateGroupKey( string $groupKey ) :bool {
		return isset( self::REVIEW_MAINTENANCE_GROUPS[ $groupKey ] );
	}

	/**
	 * Whether a group that folds to its heading starts open.
	 */
	public static function startsOpen( string $groupKey ) :bool {
		return self::REVIEW_MAINTENANCE_GROUPS[ $groupKey ][ 'starts_open' ] ?? false;
	}

	/**
	 * @param array<string,mixed>|string $mode
	 * @return array<string,mixed>
	 */
	private function renderActionDataForMode( $mode ) :array {
		if ( \is_array( $mode ) ) {
			return $mode;
		}

		return $mode === 'scan_results'
			? $this->queueScanResultsOptions->buildDisplayContextActionData()
			: [];
	}

	private function labelOverrideForGroupKey( string $groupKey ) :string {
		switch ( $groupKey ) {
			case 'malware':
				return __( 'PHP Malware', 'wp-simple-firewall' );

			case 'file_locker':
				return __( 'Critical File Locker', 'wp-simple-firewall' );

			case 'maintenance':
				return __( 'To-dos', 'wp-simple-firewall' );

			default:
				return '';
		}
	}

	private function sectionLabelOverrideForGroupKey( string $groupKey ) :string {
		switch ( $groupKey ) {
			case 'wpcontent':
				return __( 'Unidentified files in wp-content', 'wp-simple-firewall' );

			case 'wordpress':
				return __( 'File Integrity', 'wp-simple-firewall' );

			case 'vulnerabilities':
				return __( 'Plugin & Theme Risks', 'wp-simple-firewall' );

			default:
				return '';
		}
	}

	private function reviewMaintenanceLabelForGroupKey( string $groupKey ) :string {
		switch ( $groupKey ) {
			case 'maintenance_shield':
				return __( 'Shield', 'wp-simple-firewall' );

			case 'maintenance_configuration':
				return __( 'Configuration', 'wp-simple-firewall' );

			case 'maintenance_system':
				return __( 'System', 'wp-simple-firewall' );

			case 'maintenance_wordpress':
				return __( 'WordPress', 'wp-simple-firewall' );

			default:
				return '';
		}
	}
}
