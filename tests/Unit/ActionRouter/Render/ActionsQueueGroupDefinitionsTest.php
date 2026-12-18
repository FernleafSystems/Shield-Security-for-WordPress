<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Scans\Results\{
	FileLocker,
	Malware,
	Wordpress
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ActionsQueueGroupDefinitions
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class ActionsQueueGroupDefinitionsTest extends BaseUnitTest {

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
	}

	public function test_definitions_reuse_existing_scan_metadata_and_render_contracts() :void {
		$definitions = ( new ActionsQueueGroupDefinitions() )->all();

		$this->assertGroupDefinitionShape( $definitions[ 'wordpress' ] );
		$this->assertSame( 'direct_table', $definitions[ 'wordpress' ][ 'detail_shell' ] );
		$this->assertSame( 'expandable', $definitions[ 'wordpress' ][ 'card_type' ] );
		$this->assertSame( Wordpress::class, $definitions[ 'wordpress' ][ 'render_action_class' ] );
		$this->assertSame(
			[
				'display_context'         => 'actions_queue',
				'results_display_options' => [
					'include_ignored'  => false,
					'include_repaired' => false,
					'include_predicted_clean' => false,
					'include_deleted'  => false,
					'ignored_only'     => false,
				],
			],
			$definitions[ 'wordpress' ][ 'render_action_data' ]
		);
		$this->assertGroupDefinitionShape( $definitions[ 'malware' ] );
		$this->assertSame( 'direct_table', $definitions[ 'malware' ][ 'detail_shell' ] );
		$this->assertSame( 'expandable', $definitions[ 'vulnerabilities' ][ 'card_type' ] );
		$this->assertGroupDefinitionShape( $definitions[ 'abandoned' ] );
		$this->assertSame( 'expandable', $definitions[ 'abandoned' ][ 'card_type' ] );
		$this->assertGroupDefinitionShape( $definitions[ 'hidden_plugins' ] );
		$this->assertSame( 'direct_table', $definitions[ 'hidden_plugins' ][ 'detail_shell' ] );
		$this->assertSame( 'expandable', $definitions[ 'hidden_plugins' ][ 'card_type' ] );
		$this->assertNull( $definitions[ 'hidden_plugins' ][ 'render_action_class' ] );
		$this->assertSame( [], $definitions[ 'hidden_plugins' ][ 'render_action_data' ] );
		$this->assertSame( Malware::class, $definitions[ 'malware' ][ 'render_action_class' ] );
		$this->assertSame(
			[
				'display_context'         => 'actions_queue',
				'results_display_options' => [
					'include_ignored'  => false,
					'include_repaired' => false,
					'include_predicted_clean' => false,
					'include_deleted'  => false,
					'ignored_only'     => false,
				],
			],
			$definitions[ 'malware' ][ 'render_action_data' ]
		);
		$this->assertSame( 'asset_cards', $definitions[ 'plugins' ][ 'detail_shell' ] );
		$this->assertSame( 'asset_cards', $definitions[ 'themes' ][ 'detail_shell' ] );
		$this->assertSame(
			[ 'wordpress', 'malware', 'wpcontent' ],
			( new ActionsQueueGroupDefinitions() )->directTableGroupKeysForHiddenResults()
		);
		$this->assertNull( $definitions[ 'vulnerabilities' ][ 'render_action_class' ] );
		$this->assertSame( [], $definitions[ 'vulnerabilities' ][ 'render_action_data' ] );
		$this->assertNull( $definitions[ 'abandoned' ][ 'render_action_class' ] );
		$this->assertSame( [], $definitions[ 'abandoned' ][ 'render_action_data' ] );
		$this->assertSame( 'asset_cards', $definitions[ 'file_locker' ][ 'detail_shell' ] );
		$this->assertSame( FileLocker::class, $definitions[ 'file_locker' ][ 'render_action_class' ] );
		$this->assertSame( 'maintenance', $definitions[ 'maintenance' ][ 'detail_shell' ] );
		$this->assertSame( 'category', $definitions[ 'maintenance' ][ 'card_type' ] );
		$this->assertNull( $definitions[ 'maintenance' ][ 'render_action_class' ] );
		$this->assertGroupDefinitionShape( $definitions[ 'maintenance' ] );
		$this->assertGroupDefinitionShape( $definitions[ 'maintenance_system' ] );
		$this->assertSame( 'bi bi-shield-lock-fill', $definitions[ 'maintenance_system' ][ 'icon_class' ] );
		$this->assertSame( 'maintenance', $definitions[ 'maintenance_system' ][ 'detail_shell' ] );
		$this->assertSame( 'category', $definitions[ 'maintenance_system' ][ 'card_type' ] );
		$this->assertNull( $definitions[ 'maintenance_system' ][ 'render_action_class' ] );
		$this->assertGroupDefinitionShape( $definitions[ 'maintenance_wordpress' ] );
		$this->assertSame( 'bi bi-wordpress', $definitions[ 'maintenance_wordpress' ][ 'icon_class' ] );
		$this->assertSame( 'maintenance', $definitions[ 'maintenance_wordpress' ][ 'detail_shell' ] );
		$this->assertSame( 'category', $definitions[ 'maintenance_wordpress' ][ 'card_type' ] );
		$this->assertNull( $definitions[ 'maintenance_wordpress' ][ 'render_action_class' ] );
	}

	public function test_definitions_own_group_section_metadata_for_fix_now_ordering() :void {
		$definitions = new ActionsQueueGroupDefinitions();

		foreach ( [ 'wordpress', 'plugins', 'themes', 'malware', 'file_locker' ] as $key ) {
			$this->assertSame( 'wordpress', $definitions->sectionKeyForGroupKey( $key ) );
			$this->assertSame( 0, $definitions->sectionOrderForGroupKey( $key ) );
			$this->assertSame( 'File Integrity', $definitions->sectionLabelForGroupKey( $key ) );
		}
		foreach ( [ 'vulnerabilities', 'abandoned', 'hidden_plugins' ] as $key ) {
			$this->assertSame( 'vulnerabilities', $definitions->sectionKeyForGroupKey( $key ) );
			$this->assertSame( 1, $definitions->sectionOrderForGroupKey( $key ) );
			$this->assertSame( 'Plugin & Theme Risks', $definitions->sectionLabelForGroupKey( $key ) );
		}

		$this->assertSame( 2, $definitions->sortOrderForGroupKey( 'wordpress' ) );
		$this->assertSame( 5, $definitions->sortOrderForGroupKey( 'malware' ) );
		$this->assertSame( 6, $definitions->sortOrderForGroupKey( 'file_locker' ) );
		$this->assertSame( '', $definitions->sectionLabelForGroupKey( 'maintenance' ) );
	}

	public function test_summary_keys_map_back_to_canonical_group_keys() :void {
		$definitions = new ActionsQueueGroupDefinitions();

		$this->assertSame( 'wordpress', $definitions->groupKeyForSummaryKey( 'wp_files' ) );
		$this->assertSame( 'plugins', $definitions->groupKeyForSummaryKey( 'plugin_files' ) );
		$this->assertSame( 'themes', $definitions->groupKeyForSummaryKey( 'theme_files' ) );
		$this->assertSame( 'vulnerabilities', $definitions->groupKeyForSummaryKey( 'vulnerable_assets' ) );
		$this->assertSame( 'abandoned', $definitions->groupKeyForSummaryKey( 'abandoned' ) );
		$this->assertSame( 'hidden_plugins', $definitions->groupKeyForSummaryKey( 'hidden_plugins' ) );
		$this->assertSame( 'malware', $definitions->groupKeyForSummaryKey( 'malware' ) );
		$this->assertSame( 'file_locker', $definitions->groupKeyForSummaryKey( 'file_locker' ) );
		$this->assertSame( 'maintenance', $definitions->groupKeyForSummaryKey( 'wp_updates' ) );
		$this->assertSame( 'maintenance', $definitions->groupKeyForSummaryKey( 'custom_summary_key' ) );
	}

	public function test_review_maintenance_mapping_is_scoped_to_review_grouping_only() :void {
		$definitions = new ActionsQueueGroupDefinitions();

		$this->assertSame( 'maintenance_system', $definitions->reviewMaintenanceGroupKeyForItemKey( 'system_lib_openssl' ) );
		$this->assertSame( 'maintenance_system', $definitions->reviewMaintenanceGroupKeyForItemKey( 'system_ssl_certificate' ) );
		$this->assertSame( 'maintenance_system', $definitions->reviewMaintenanceGroupKeyForItemKey( 'system_php_version' ) );
		$this->assertSame( 'maintenance_wordpress', $definitions->reviewMaintenanceGroupKeyForItemKey( 'wp_updates' ) );
		$this->assertSame( 'maintenance_wordpress', $definitions->reviewMaintenanceGroupKeyForItemKey( 'wp_db_password' ) );
		$this->assertSame( 'maintenance_wordpress', $definitions->reviewMaintenanceGroupKeyForItemKey( 'default_admin_user' ) );
		$this->assertSame( 'maintenance_wordpress', $definitions->reviewMaintenanceGroupKeyForItemKey( 'admin_two_factor' ) );
		$this->assertSame( 'wp_plugins_updates', $definitions->reviewMaintenanceGroupKeyForItemKey( 'wp_plugins_updates' ) );
		$this->assertTrue( $definitions->isReviewMaintenanceAggregateGroupKey( 'maintenance_system' ) );
		$this->assertTrue( $definitions->isReviewMaintenanceAggregateGroupKey( 'maintenance_wordpress' ) );
		$this->assertFalse( $definitions->isReviewMaintenanceAggregateGroupKey( 'maintenance' ) );
	}

	public function test_shields_own_todos_share_a_group_that_alone_starts_open() :void {
		$definitions = new ActionsQueueGroupDefinitions();

		$this->assertSame( 'maintenance_shield', $definitions->reviewMaintenanceGroupKeyForItemKey( 'scans_blocked' ) );
		$this->assertSame( 'maintenance_shield', $definitions->reviewMaintenanceGroupKeyForItemKey( 'report_email' ) );
		$this->assertSame( 'maintenance_shield', $definitions->reviewMaintenanceAggregateGroupKeys()[ 0 ] );
		$this->assertTrue( ActionsQueueGroupDefinitions::startsOpen( 'maintenance_shield' ) );
		foreach ( [ 'maintenance_system', 'maintenance_wordpress', 'wp_plugins_updates', 'malware' ] as $groupKey ) {
			$this->assertFalse( ActionsQueueGroupDefinitions::startsOpen( $groupKey ), $groupKey );
		}
	}

	public function test_summary_behaviour_is_centralized() :void {
		$definitions = new ActionsQueueGroupDefinitions();

		$this->assertSame(
			[
				'definition_key' => 'plugins',
				'seed_strategy'  => 'asset_cards',
				'asset_source'   => 'plugins',
			],
			$definitions->summaryBehaviourForKey( 'plugin_files' )
		);
		$this->assertSame(
			[
				'definition_key'        => 'abandoned',
				'seed_strategy'         => 'vulnerability_section',
				'vulnerability_section' => 'abandoned',
			],
			$definitions->summaryBehaviourForKey( 'abandoned' )
		);
		$this->assertSame(
			[
				'definition_key' => 'hidden_plugins',
				'seed_strategy'  => 'cloaked_plugins',
			],
			$definitions->summaryBehaviourForKey( 'hidden_plugins' )
		);
		$this->assertSame(
			[
				'definition_key' => 'maintenance',
				'seed_strategy'  => 'maintenance',
			],
			$definitions->summaryBehaviourForKey( 'custom_summary_key' )
		);
	}

	private function assertGroupDefinitionShape( array $definition ) :void {
		foreach ( [
			'key',
			'label',
			'sort_order',
			'section_key',
			'section_order',
			'section_label',
			'icon_class',
			'detail_shell',
			'card_type',
			'summary_keys',
			'healthy_interaction_mode',
			'render_action_class',
			'render_action_data',
		] as $key ) {
			$this->assertArrayHasKey( $key, $definition );
		}
	}
}
