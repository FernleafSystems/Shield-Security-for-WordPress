<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Scans\Results\{
	FileLocker,
	Malware,
	Wordpress
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ActionsQueueAssetFileStatusDetail,
	ActionsQueueBucketsBuilder,
	ActionsQueueCompactSummaryRowBuilder,
	ActionsQueueDrillDownPresentationBuilder,
	ActionsQueueGroupContractBuilder,
	ActionsQueueGroupDefinitions,
	ActionsQueueGroupMaintenanceSource,
	ActionsQueueGroupScanSource,
	ActionsQueueGroupsBuilder,
	ActionsQueueScanResultScopeStateBuilder,
	ScanResultsDisplayOptions,
	ScansResultsRailTabAvailability
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter\AjaxRenderPolicyAssertions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	MaintenancePluginsService,
	PluginControllerInstaller,
	PluginUrlsControllerInstaller,
	ServicesState,
	UnitTestOptionsComponent
};
use FernleafSystems\Wordpress\Services\Core\{
	General,
	Request,
	Users
};

/**
 * @phpstan-import-type GroupSectionData from ActionsQueueGroupsBuilder
 */
class ActionsQueueGroupsBuilderTest extends BaseUnitTest {

	use AjaxRenderPolicyAssertions;

	private array $servicesSnapshot = [];

	protected function setUp() :void {
		parent::setUp();
		PluginUrlsControllerInstaller::install();
		if ( !\defined( 'HOUR_IN_SECONDS' ) ) {
			\define( 'HOUR_IN_SECONDS', 3600 );
		}
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
		Functions\when( '_n' )->alias(
			static fn( string $single, string $plural, int $count, ...$unused ) :string => $count === 1 ? $single : $plural
		);
		Functions\when( 'number_format_i18n' )->alias( static fn( int $number ) :string => (string)$number );
		Functions\when( 'wp_create_nonce' )->alias( static fn( string $action ) :string => 'nonce-'.$action );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ) :string => '/wp-admin/'.\ltrim( $path, '/' ) );
		Functions\when( 'wp_hash' )->alias(
			static fn( string $data, string $scheme = 'auth' ) :string => 'hash-'.$scheme.'-'.$data
		);
		Functions\when( 'get_rest_url' )->alias(
			static fn( $blog = null, string $path = '' ) :string => '/wp-json/'.\ltrim( $path, '/' )
		);
		Functions\when( 'rawurlencode_deep' )->alias(
			static function ( $value ) {
				if ( \is_array( $value ) ) {
					return \array_map(
						static fn( $item ) :string => \rawurlencode( (string)$item ),
						$value
					);
				}
				return \rawurlencode( (string)$value );
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( array $params, string $url ) :string {
				if ( empty( $params ) ) {
					return $url;
				}
				$pieces = [];
				foreach ( $params as $key => $value ) {
					$pieces[] = $key.'='.( \is_array( $value ) ? \rawurlencode( (string)\json_encode( $value ) ) : $value );
				}
				return $url.( \strpos( $url, '?' ) === false ? '?' : '&' ).\implode( '&', $pieces );
			}
		);

		$this->servicesSnapshot = ServicesState::snapshot();
		ServicesState::mergeItems( [
			'service_wpgeneral' => new class extends General {
				public function ajaxURL() :string {
					return '/admin-ajax.php';
				}
			},
			'service_request' => new class extends Request {
				public function ip() :string {
					return '127.0.0.1';
				}

				public function ts( bool $update = true ) :int {
					return 1700000000;
				}
			},
			'service_wpusers' => new class extends Users {
				public function getCurrentWpUserId() {
					return 0;
				}
			},
			'service_wpplugins' => new MaintenancePluginsService( [
				'updates'      => [],
				'plugins'      => [],
				'active'       => [],
				'plugin_vos'   => [],
				'upgrade_urls' => [],
			] ),
		] );
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		ServicesState::restore( $this->servicesSnapshot );
		parent::tearDown();
	}

	public function test_build_group_scan_source_constructs_with_real_scan_asset_cards_builder_wiring() :void {
		$builder = new class extends ActionsQueueGroupsBuilder {
			public function exposeBuildGroupScanSource() :ActionsQueueGroupScanSource {
				return $this->buildGroupScanSource();
			}
		};

		$this->assertInstanceOf( ActionsQueueGroupScanSource::class, $builder->exposeBuildGroupScanSource() );
	}

	public function test_build_groups_file_integrity_and_asset_risks_with_existing_detail_routes() :void {
		$builder = $this->createBuilder(
			[
				$this->makeQueueAssetSummary( 'example-plugin', 'Example Plugin', 3, 'plugin', 'example-plugin/example-plugin.php' ),
			],
			[
				$this->makeQueueAssetSummary( 'example-theme', 'Example Theme', 1, 'theme', 'example-theme' ),
			],
			[
				'count'    => 2,
				'status'   => 'critical',
				'sections' => [
					'vulnerable' => [
						'ignored_items' => [],
						'label' => 'Known Vulnerabilities',
						'count' => 1,
						'status' => 'critical',
						'items' => [
							[
								'key'         => 'vulnerability-plugin-example-plugin',
								'asset_key'   => 'example-plugin',
								'asset_type'  => 'plugin',
								'label'       => 'Example Plugin',
								'description' => '1 known vulnerability needs review.',
								'count'       => 1,
								'severity'    => 'critical',
								'actions'     => [
									[
										'href'  => '/wp-admin/update-core.php',
										'label' => 'Go to updates',
										'type'  => 'update',
									],
									[
										'href'       => 'https://lookup.example/plugin',
										'label'      => 'Vulnerability Lookup',
										'type'       => 'navigate',
										'attributes' => [
											'target' => '_blank',
										],
									],
								],
							],
						],
					],
					'abandoned'  => [
						'ignored_items' => [],
						'label' => 'Abandoned Assets',
						'count' => 1,
						'status' => 'critical',
						'items' => [
							[
								'key'         => 'abandoned-theme-example-theme',
								'asset_key'   => 'example-theme',
								'asset_type'  => 'theme',
								'label'       => 'Example Theme',
								'description' => 'This asset appears to be abandoned and should be reviewed.',
								'count'       => 1,
								'severity'    => 'critical',
								'actions'     => [],
							],
						],
					],
				],
			]
		);

		$data = $builder->build(
			'critical',
			[
				'items' => [
					[
						'key'      => 'wp_files',
						'count'    => 1,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
					[
						'key'      => 'plugin_files',
						'count'    => 1,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
					[
						'key'      => 'theme_files',
						'count'    => 1,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
					[
						'key'      => 'vulnerable_assets',
						'count'    => 1,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
					[
						'key'      => 'malware',
						'count'    => 2,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
					[
						'key'      => 'file_locker',
						'count'    => 5,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
					[
						'key'      => 'abandoned',
						'count'    => 1,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
				],
			],
			[
				'scans'       => [],
				'maintenance' => [],
			]
		);

		$groups = $this->flattenLayerGroups( $data );
		$this->assertGroupDetailRenderActionsAllowedByPolicy( $groups, 'critical action queue groups' );

		$this->assertSame( 'critical', $data[ 'bucket_selection' ][ 'key' ] );
		$this->assertSame( 'critical', $data[ 'bucket_selection' ][ 'status' ] );
		$this->assertSame( 12, $data[ 'bucket_selection' ][ 'item_count' ] );
		$this->assertSame(
			[
				[ 'wordpress', 'plugins:example-plugin', 'themes:example-theme', 'malware', 'file_locker' ],
				[ 'vulnerabilities', 'abandoned' ],
			],
			$this->sectionGroupKeys( $data[ 'active_sections' ] )
		);
		$this->assertSame( [], $data[ 'healthy_sections' ] );
		$this->assertSame( [ 'expandable' ], \array_values( \array_unique( \array_column( $groups, 'card_type' ) ) ) );
		$groups = \array_column( $groups, null, 'key' );
		// Core files and each plugin count once in the queue; what's inside them is their files.
		$this->assertSame( 1, $groups[ 'wordpress' ][ 'queue_count' ] );
		$this->assertSame( 40, $groups[ 'wordpress' ][ 'item_count' ] );
		$this->assertSame( 1, $groups[ 'plugins:example-plugin' ][ 'queue_count' ] );
		$this->assertSame( 3, $groups[ 'plugins:example-plugin' ][ 'item_count' ] );
		$this->assertSame( 2, $groups[ 'malware' ][ 'queue_count' ] );
		$this->assertSame( 2, $groups[ 'malware' ][ 'item_count' ] );
		$this->assertSame( Wordpress::SLUG, $groups[ 'wordpress' ][ 'selection' ][ 'detail_render_action' ][ 'render_slug' ] );
		$this->assertSame( Malware::SLUG, $groups[ 'malware' ][ 'selection' ][ 'detail_render_action' ][ 'render_slug' ] );
		$this->assertSame( FileLocker::SLUG, $groups[ 'file_locker' ][ 'selection' ][ 'detail_render_action' ][ 'render_slug' ] );
		$this->assertSame( [], $groups[ 'vulnerabilities' ][ 'selection' ][ 'detail_render_action' ] );
		$this->assertSame( [], $groups[ 'vulnerabilities' ][ 'render_action_data' ] );
		$this->assertSame(
			[
				'display_context'         => 'actions_queue',
				'results_display_options' => [
					'include_ignored'  => false,
					'include_repaired' => false,
					'include_deleted'  => false,
					'ignored_only'     => false,
				],
			],
			$groups[ 'malware' ][ 'render_action_data' ]
		);
		$this->assertSame( '1 plugin/theme contains known vulnerabilities.', $groups[ 'vulnerabilities' ][ 'narrative' ] );
		$this->assertSame( 1, $groups[ 'abandoned' ][ 'item_count' ] );
		$this->assertFalse( $groups[ 'abandoned' ][ 'is_interactive' ] );
		$this->assertSame( [], $groups[ 'abandoned' ][ 'render_action_data' ] );
		$this->assertFalse( $groups[ 'vulnerabilities' ][ 'is_interactive' ] );
		$this->assertSame( [], $groups[ 'vulnerabilities' ][ 'selection' ][ 'detail_render_action' ] );
		$this->assertSame( 'direct_table', $groups[ 'plugins:example-plugin' ][ 'detail_shell' ] );
		$this->assertSame( ActionsQueueAssetFileStatusDetail::SLUG, $groups[ 'plugins:example-plugin' ][ 'selection' ][ 'detail_render_action' ][ 'render_slug' ] );
		$this->assertSame(
			[
				'display_context'         => 'actions_queue',
				'results_display_options' => [
					'include_ignored'  => false,
					'include_repaired' => false,
					'include_deleted'  => false,
					'ignored_only'     => false,
				],
				'subject_type'            => 'plugin',
				'subject_id'              => 'example-plugin/example-plugin.php',
			],
			$groups[ 'plugins:example-plugin' ][ 'render_action_data' ]
		);
		$this->assertSame( 'ajax_render', $groups[ 'plugins:example-plugin' ][ 'selection' ][ 'detail_render_action' ][ 'ex' ] ?? '' );
		$this->assertSame( 'actions_queue_asset_file_status_detail', $groups[ 'plugins:example-plugin' ][ 'selection' ][ 'detail_render_action' ][ 'render_slug' ] ?? '' );
		$this->assertSame( 'plugin', $groups[ 'plugins:example-plugin' ][ 'selection' ][ 'detail_render_action' ][ 'subject_type' ] ?? '' );
		$this->assertSame(
			'example-plugin/example-plugin.php',
			$groups[ 'plugins:example-plugin' ][ 'selection' ][ 'detail_render_action' ][ 'subject_id' ] ?? ''
		);
		$this->assertSame( 'actions_queue', $groups[ 'plugins:example-plugin' ][ 'selection' ][ 'detail_render_action' ][ 'display_context' ] ?? '' );
		$this->assertNotSame( '', $groups[ 'plugins:example-plugin' ][ 'drill_hint' ] );
		$this->assertNotSame( '', $groups[ 'malware' ][ 'narrative' ] );
		$this->assertNotSame( '', $groups[ 'malware' ][ 'drill_hint' ] );
		$this->assertSame( 'scanresults_malware', $groups[ 'malware' ][ 'selection' ][ 'detail_render_action' ][ 'render_slug' ] ?? '' );
	}

	public function test_build_keeps_file_integrity_heading_for_wordpress_only_active_findings() :void {
		$data = $this->createBuilder()->build(
			'critical',
			[
				'items' => [
					[
						'key'      => 'wp_files',
						'count'    => 1,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
				],
			],
			[
				'scans'       => [],
				'maintenance' => [],
			]
		);

		$this->assertSame( [ [ 'wordpress' ] ], $this->sectionGroupKeys( $data[ 'active_sections' ] ) );
		$this->assertSame( [ 'wordpress' ], \array_column( $data[ 'active_sections' ][ 0 ][ 'groups' ], 'key' ) );
		$this->assertSame( [], $data[ 'healthy_sections' ] );
	}

	public function test_build_group_returns_selected_plugin_asset_with_lazy_direct_table_detail() :void {
		$builder = $this->createBuilder(
			[
				$this->makeQueueAssetSummary( 'example-plugin', 'Example Plugin', 3, 'plugin', 'example-plugin/example-plugin.php' ),
			]
		);

		$group = $builder->buildGroup(
			'critical',
			'plugins:example-plugin',
			[
				'items' => [
					[
						'key'      => 'plugin_files',
						'count'    => 3,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
				],
			],
			[
				'scans'       => [],
				'maintenance' => [],
			]
		);

		$this->assertSame( 'plugins:example-plugin', $group[ 'key' ] );
		$this->assertSame( 'direct_table', $group[ 'detail_shell' ] );
		$this->assertSame( 'expandable', $group[ 'card_type' ] );
		$this->assertNotSame( '', $group[ 'drill_hint' ] );
		$this->assertSame( ActionsQueueAssetFileStatusDetail::SLUG, $group[ 'selection' ][ 'detail_render_action' ][ 'render_slug' ] );
		$this->assertSame( 'example-plugin/example-plugin.php', $group[ 'render_action_data' ][ 'subject_id' ] );
		$this->assertSame( 'plugins:example-plugin', $group[ 'selection' ][ 'key' ] );
		$this->assertSame( 'direct_table', $group[ 'selection' ][ 'detail_shell' ] );
		$this->assertSame( 'actions_queue_asset_file_status_detail', $group[ 'selection' ][ 'detail_render_action' ][ 'render_slug' ] ?? '' );
		// Ignoring all results is in the results table's own actions column, not the page's context actions.
		$this->assertSame( [], \array_filter(
			$group[ 'selection' ][ 'header' ][ 'actions' ] ?? [],
			fn( array $action ) :bool => ( $this->decodeAjaxAction( $action[ 'ajax_action_json' ] ?? '' )[ 'sub_action' ] ?? '' ) === 'ignore_all'
		) );
	}

	public function test_build_surfaces_disabled_fix_now_scan_groups_as_neutral_clickable_cards() :void {
		$controller = $this->createMock( \FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller::class );
		$controller->method( 'isPremiumActive' )->willReturn( false );
		// A scan that is switched off carries the dialog that turns it on, which reads what is scanned now and
		// what the plan includes.
		$parts = [
			'comps'  => (object)[
				'scans' => new class {
					public function AFS() :object {
						return new class {
							public function isEnabled() :bool {
								return false;
							}

							public function getFileScanAreas() :array {
								return [];
							}
						};
					}
				},
			],
			'opts'   => new UnitTestOptionsComponent( [], UnitTestOptionsComponent::FREE_PLAN_EXCLUDES ),
			'labels' => (object)[ 'Name' => 'Plugin' ],
		];
		$controller->method( '__get' )->willReturnCallback( static fn( string $key ) => $parts[ $key ] ?? null );
		PluginControllerInstaller::install( $controller );
		$builder = $this->createBuilder(
			[],
			[],
			[],
			[],
			[
				'wordpress' => [
					'is_available'     => false,
					'disabled_reason'  => 'not_enabled',
					'disabled_message' => 'WordPress core scanning is not enabled.',
				],
				'vulnerabilities' => [
					'is_available'     => false,
					'disabled_reason'  => 'upgrade_required',
					'disabled_message' => 'Vulnerability scanning requires an upgrade.',
				],
				'file_locker' => [
					'is_available'     => false,
					'disabled_reason'  => 'upgrade_required',
					'disabled_message' => 'File Locker requires an upgrade.',
				],
			]
		);

		$data = $builder->build(
			'critical',
			[ 'items' => [] ],
			[
				'scans'       => [],
				'maintenance' => [],
			]
		);
		$groups = [];
		foreach ( $this->flattenSections( $data[ 'healthy_sections' ] ) as $group ) {
			$groups[ $group[ 'key' ] ] = $group;
		}

		$this->assertSame( [], $this->flattenSections( $data[ 'active_sections' ] ) );
		$this->assertSame( [ 'wordpress', 'file_locker', 'vulnerabilities' ], \array_keys( $groups ) );
		$this->assertSame( 'neutral', $groups[ 'wordpress' ][ 'status' ] );
		$this->assertTrue( $groups[ 'wordpress' ][ 'is_interactive' ] );
		$this->assertFalse( $groups[ 'wordpress' ][ 'is_pro_upsell' ] );
		$this->assertSame( 'expandable', $groups[ 'vulnerabilities' ][ 'card_type' ] );
		$this->assertTrue( $groups[ 'vulnerabilities' ][ 'is_pro_upsell' ] );
		$this->assertSame(
			$groups[ 'vulnerabilities' ][ 'status_label' ],
			$groups[ 'vulnerabilities' ][ 'selection' ][ 'header' ][ 'badge' ] ?? ''
		);
		$this->assertSame( 'expandable', $groups[ 'file_locker' ][ 'card_type' ] );
		$this->assertTrue( $groups[ 'file_locker' ][ 'is_pro_upsell' ] );
	}

	public function test_build_surfaces_cloaked_plugin_security_check_as_own_scan_group() :void {
		$builder = $this->createBuilder();

		$payload = $this->buildLayerAndGroup( $builder, 'critical',
			'hidden_plugins',
			[
				'items' => [
					[
						'key'      => 'hidden_plugins',
						'count'    => 2,
						'severity' => 'critical',
						'zone'     => 'scans',
						'source'   => 'security_check',
					],
				],
			],
			[
				'scans'       => [],
				'maintenance' => [],
			]
		);

		$this->assertSame( [ [ 'hidden_plugins' ] ], $this->sectionGroupKeys( $payload[ 'layer' ][ 'active_sections' ] ) );
		$group = $payload[ 'selected_group' ];
		$this->assertSame( 'hidden_plugins', $group[ 'key' ] );
		$this->assertSame( 2, $group[ 'item_count' ] );
		$this->assertSame( 'critical', $group[ 'status' ] );
		$this->assertSame( 'direct_table', $group[ 'detail_shell' ] );
		$this->assertSame( 'expandable', $group[ 'card_type' ] );
		$this->assertCount( 2, $group[ 'maintenance_rows' ] );
		$this->assertSame( 'Cloaked Two', $group[ 'maintenance_rows' ][ 1 ][ 'title' ] );
		$this->assertCount( 1, $group[ 'ignored_rows' ] );
		$this->assertFalse( $group[ 'is_interactive' ] );
		$this->assertSame( [], $group[ 'selection' ][ 'detail_render_action' ] );
		$this->assertSame( [], $group[ 'render_action_data' ] );
		$this->assertSame( [], $group[ 'selection' ][ 'detail_render_action' ] );
		$this->assertSame( '', $group[ 'drill_hint' ] );
	}

	public function test_build_keeps_file_integrity_together_before_other_healthy_sections() :void {
		$builder = $this->createBuilder(
			[],
			[],
			[],
			[],
			[
				'plugins' => [
					'is_available'     => false,
					'disabled_reason'  => 'upgrade_required',
					'disabled_message' => 'Plugin file scanning requires an upgrade.',
				],
				'themes' => [
					'is_available'     => false,
					'disabled_reason'  => 'upgrade_required',
					'disabled_message' => 'Theme file scanning requires an upgrade.',
				],
				'malware' => [
					'is_available'     => false,
					'disabled_reason'  => 'upgrade_required',
					'disabled_message' => 'Malware scanning requires an upgrade.',
				],
				'file_locker' => [
					'is_available'     => false,
					'disabled_reason'  => 'upgrade_required',
					'disabled_message' => 'File Locker requires an upgrade.',
				],
			]
		);

		$data = $builder->build(
			'critical',
			[ 'items' => [] ],
			[
				'scans'       => [
					[
						'key'               => 'wp_files',
						'label'             => 'WordPress Files',
						'description'       => 'WordPress core files are healthy.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
					[
						'key'               => 'abandoned',
						'label'             => 'Abandoned Assets',
						'description'       => 'Previous scans did not detect any abandoned assets.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
				],
				'maintenance' => [],
			]
		);

		$this->assertSame( [], $data[ 'active_sections' ] );
		$this->assertSame(
			[
				[ 'wordpress', 'plugins', 'themes', 'malware', 'file_locker' ],
				[ 'abandoned' ],
			],
			\array_map(
				static fn( array $section ) :array => \array_column( $section[ 'groups' ], 'key' ),
				$data[ 'healthy_sections' ]
			)
		);
		$this->assertSame(
			[ 'good', 'neutral', 'neutral', 'neutral', 'neutral' ],
			\array_column( $data[ 'healthy_sections' ][ 0 ][ 'groups' ], 'status' )
		);
	}

	public function test_build_with_selected_disabled_scan_group_uses_neutral_header_and_suppresses_result_controls() :void {
		$builder = $this->createBuilder(
			[],
			[],
			[],
			[],
			[
				'vulnerabilities' => [
					'is_available'     => false,
					'disabled_reason'  => 'upgrade_required',
					'disabled_message' => 'Vulnerability scanning requires an upgrade.',
				],
			]
		);

		$payload = $this->buildLayerAndGroup( $builder, 'critical',
			'vulnerabilities',
			[ 'items' => [] ],
			[
				'scans'       => [],
				'maintenance' => [],
			]
		);

		$this->assertSame( 'vulnerabilities', $payload[ 'selected_group' ][ 'key' ] );
		$this->assertSame( 'neutral', $payload[ 'selected_group' ][ 'status' ] );
		$this->assertTrue( $payload[ 'selected_group' ][ 'is_interactive' ] );
		$this->assertSame(
			$payload[ 'selected_group' ][ 'status_label' ],
			$payload[ 'selected_group' ][ 'selection' ][ 'header' ][ 'badge' ] ?? ''
		);
		$this->assertSame( [], $payload[ 'selected_group' ][ 'selection' ][ 'header' ][ 'actions' ] ?? null );
		$this->assertArrayNotHasKey( 'display_options', (array)( $payload[ 'selected_group' ][ 'selection' ][ 'header' ] ?? [] ) );
	}

	public function test_build_review_bucket_groups_requested_system_and_wordpress_items_without_changing_plugin_maintenance_cards() :void {
		$builder = $this->createBuilder(
			[],
			[],
			[],
			[
				[
					'key'           => 'system_ssl_certificate',
					'zone'          => 'maintenance',
					'label'         => 'SSL Certificate',
					'icon_class'    => 'bi bi-shield-lock-fill',
					'count'         => 1,
					'severity'      => 'warning',
					'drill_bucket'  => 'review',
					'description'   => 'The SSL certificate should be reviewed.',
					'href'          => '/wp-admin/site-health.php',
					'action'        => 'Open Site Health',
					'target'        => '',
					'cta'           => [
						'href'   => '/wp-admin/site-health.php',
						'label'  => 'Open Site Health',
						'target' => '',
					],
					'toggle_action' => [],
					'expansion'     => [],
					'drawer_json'   => 'drawer:system_ssl_certificate',
				],
				[
					'key'           => 'system_php_version',
					'zone'          => 'maintenance',
					'label'         => 'PHP Version',
					'icon_class'    => 'bi bi-code-slash',
					'count'         => 0,
					'severity'      => 'good',
					'drill_bucket'  => 'review',
					'description'   => 'This to-do is currently ignored.',
					'href'          => '/wp-admin/site-health.php',
					'action'        => 'Open Site Health',
					'target'        => '',
					'cta'           => [],
					'toggle_action' => [
						'kind'             => 'unignore',
						'label'            => 'Stop ignoring',
						'href'             => '',
						'is_action'        => true,
						'icon'             => 'bi bi-eye-fill',
						'tooltip'          => 'Stop ignoring this to-do',
						'target'           => '',
						'ajax_action_json' => '{"ex":"maintenance_item_unignore"}',
						'maintenance_key'  => 'wp_plugins_updates',
					],
					'expansion'     => [],
					'drawer_json'   => '',
				],
				[
					'key'           => 'wp_updates',
					'zone'          => 'maintenance',
					'label'         => 'WordPress Version',
					'icon_class'    => 'bi bi-wordpress',
					'count'         => 1,
					'severity'      => 'warning',
					'drill_bucket'  => 'review',
					'description'   => 'A WordPress update is available.',
					'href'          => '/wp-admin/update-core.php',
					'action'        => 'Manage Updates',
					'target'        => '',
					'cta'           => [
						'href'   => '/wp-admin/update-core.php',
						'label'  => 'Manage Updates',
						'target' => '',
					],
					'toggle_action' => [],
					'expansion'     => [],
					'drawer_json'   => '',
				],
				[
					'key'           => 'default_admin_user',
					'zone'          => 'maintenance',
					'label'         => 'Default Admin User',
					'icon_class'    => 'bi bi-person-fill-lock',
					'count'         => 0,
					'severity'      => 'good',
					'drill_bucket'  => 'review',
					'description'   => 'The default admin user is no longer available.',
					'href'          => '/wp-admin/users.php',
					'action'        => 'Manage Users',
					'target'        => '',
					'cta'           => [
						'href'   => '/wp-admin/users.php',
						'label'  => 'Manage Users',
						'target' => '',
					],
					'toggle_action' => [],
					'expansion'     => [],
					'drawer_json'   => '',
				],
				[
					'key'           => 'wp_db_password',
					'zone'          => 'maintenance',
					'label'         => 'MySQL DB Password',
					'icon_class'    => 'bi bi-database-fill-lock',
					'count'         => 0,
					'severity'      => 'good',
					'drill_bucket'  => 'review',
					'description'   => 'The database password is strong.',
					'href'          => '',
					'action'        => '',
					'target'        => '',
					'cta'           => [],
					'toggle_action' => [],
					'expansion'     => [],
					'drawer_json'   => '',
				],
				[
					'key'           => 'wp_plugins_updates',
					'zone'          => 'maintenance',
					'label'         => 'Plugin Updates',
					'icon_class'    => 'bi bi-plug-fill',
					'count'         => 1,
					'severity'      => 'warning',
					'drill_bucket'  => 'review',
					'description'   => 'There is 1 plugin update waiting to be applied.',
					'href'          => '/wp-admin/update-core.php',
					'action'        => 'Update now',
					'target'        => '',
					'cta'           => [
						'href'   => '/wp-admin/update-core.php',
						'label'  => 'Manage Plugins',
						'target' => '',
					],
					'toggle_action' => [],
					'expansion'     => [
						'table' => [
							'rows' => [
								[
									'icon_class'        => 'bi bi-plug-fill',
									'inline_meta'       => 'Version 5.3.0',
									'title'             => 'Akismet Anti-Spam',
									'subtitle'          => 'Plugin update available',
									'context'           => 'Current: 5.3.0 | Available: 5.4.0',
									'identifier'        => 'akismet/akismet.php',
									'action'            => [
										'href'  => '/wp-admin/update.php?action=upgrade-plugin&plugin=akismet/akismet.php',
										'label' => 'Update',
									],
									'is_ignored'        => false,
									'ignored_label'     => '',
									'secondary_actions' => [
										[
											'kind'             => 'ignore',
											'label'            => 'Ignore',
											'href'             => '',
											'is_action'        => true,
											'icon'             => 'bi bi-eye-slash-fill',
											'tooltip'          => 'Ignore this to-do',
											'target'           => '',
											'ajax_action_json' => '{"ex":"maintenance_item_ignore"}',
											'maintenance_key'  => 'wp_plugins_updates',
										],
									],
								],
							],
						],
					],
					'drawer_json'   => 'drawer:wp_plugins_updates',
				],
			]
		);

		$data = $builder->build(
			'review',
			[
				'items' => [
					[
						'key'      => 'system_ssl_certificate',
						'count'    => 1,
						'severity' => 'warning',
						'zone'     => 'maintenance',
					],
					[
						'key'      => 'wp_updates',
						'count'    => 1,
						'severity' => 'warning',
						'zone'     => 'maintenance',
					],
					[
						'key'      => 'wp_plugins_updates',
						'count'    => 1,
						'severity' => 'warning',
						'zone'     => 'maintenance',
					],
				],
			],
			[
				'scans'       => [],
				'maintenance' => [
					[
						'key'               => 'system_php_version',
						'label'             => 'PHP Version',
						'description'       => 'This to-do is currently ignored.',
						'drill_bucket'      => 'review',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-check-circle-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
					[
						'key'               => 'default_admin_user',
						'label'             => 'Default Admin User',
						'description'       => 'The default admin user is no longer available.',
						'drill_bucket'      => 'review',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-check-circle-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
					[
						'key'               => 'wp_db_password',
						'label'             => 'MySQL DB Password',
						'description'       => 'The database password is strong.',
						'drill_bucket'      => 'review',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-check-circle-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
				],
			]
		);

		$activeGroups = [];
		foreach ( $this->flattenSections( $data[ 'active_sections' ] ) as $group ) {
			$activeGroups[ $group[ 'key' ] ] = $group;
		}
		$healthyGroups = [];
		foreach ( $this->flattenSections( $data[ 'healthy_sections' ] ) as $group ) {
			$healthyGroups[ $group[ 'key' ] ] = $group;
		}

		$activeGroupKeys = \array_keys( $activeGroups );
		\sort( $activeGroupKeys );
		$this->assertSame(
			[ 'maintenance_system', 'maintenance_wordpress', 'wp_plugins_updates' ],
			$activeGroupKeys
		);
		$this->assertNotContains( 'maintenance', \array_keys( $activeGroups ) );
		$healthyGroupKeys = \array_keys( $healthyGroups );
		\sort( $healthyGroupKeys );
		// System's only passing item is ignored, so it has no passing companion: the ignored item sits in the
		// System group that needs review, not in a second System group.
		$this->assertSame( [ 'maintenance_wordpress:healthy' ], $healthyGroupKeys );

		$systemGroup = $activeGroups[ 'maintenance_system' ];
		$this->assertArrayHasKey( 'icon_class', $systemGroup );
		$this->assertSame( [], $systemGroup[ 'management_links' ] );
		$this->assertSame( 'warning', $systemGroup[ 'status' ] );
		$this->assertSame( 1, $systemGroup[ 'item_count' ] );
		$systemRows = \array_values( $systemGroup[ 'maintenance_rows' ] );
		$this->assertCount( 2, $systemRows );
		$this->assertSame( 'SSL Certificate', $systemRows[ 0 ][ 'title' ] );
		// A to-do's row has only what's done to it there and then, and this one can't be ignored: where it's put right is
		// linked from its drawer, not from the row.
		$this->assertSame( [], $systemRows[ 0 ][ 'actions' ] );
		$this->assertFalse( $systemRows[ 0 ][ 'is_ignored' ] );
		// A to-do's row opens that to-do's drawer, and the group of several to-dos has none of its own.
		$this->assertSame( 'drawer:system_ssl_certificate', $systemRows[ 0 ][ 'drawer_json' ] );
		$this->assertSame( '', $systemGroup[ 'heading_drawer_json' ] );
		$this->assertSame( [], $systemGroup[ 'ignored_rows' ] );

		// The ignored item comes last, faded, and can be restored.
		$this->assertSame( 'PHP Version', $systemRows[ 1 ][ 'title' ] );
		$this->assertTrue( $systemRows[ 1 ][ 'is_ignored' ] );
		$this->assertSame( '', $systemRows[ 1 ][ 'actions' ][ 0 ][ 'href' ] );
		$this->assertTrue( $systemRows[ 1 ][ 'actions' ][ 0 ][ 'is_action' ] );
		$this->assertSame(
			'maintenance_item_unignore',
			$this->decodeAjaxAction( $systemRows[ 1 ][ 'actions' ][ 0 ][ 'ajax_action_json' ] )[ 'ex' ]
		);

		$wordpressGroup = $activeGroups[ 'maintenance_wordpress' ];
		$this->assertSame( [], $wordpressGroup[ 'management_links' ] );
		$this->assertSame( 'warning', $wordpressGroup[ 'status' ] );
		$this->assertSame( 1, $wordpressGroup[ 'item_count' ] );
		$wordpressRows = \array_values( $wordpressGroup[ 'maintenance_rows' ] );
		$this->assertCount( 1, $wordpressRows );
		$this->assertSame( 'WordPress Version', $wordpressRows[ 0 ][ 'title' ] );
		$this->assertSame( [], $this->linkActions( $wordpressRows[ 0 ] ) );

		$wordpressHealthyGroup = $healthyGroups[ 'maintenance_wordpress:healthy' ];
		$this->assertSame( 'WordPress', $wordpressHealthyGroup[ 'label' ] );
		$this->assertSame( 'good', $wordpressHealthyGroup[ 'status' ] );
		$this->assertSame( 2, $wordpressHealthyGroup[ 'item_count' ] );
		$wordpressHealthyRows = \array_values( $wordpressHealthyGroup[ 'maintenance_rows' ] );
		$this->assertCount( 2, $wordpressHealthyRows );
		$this->assertSame( [ 'Default Admin User', 'MySQL DB Password' ], \array_column( $wordpressHealthyRows, 'title' ) );
		$this->assertSame( [], $this->linkActions( $wordpressHealthyRows[ 0 ] ) );
		$this->assertSame( [], $wordpressHealthyRows[ 1 ][ 'actions' ] );

		$pluginUpdatesGroup = $activeGroups[ 'wp_plugins_updates' ];
		$this->assertSame(
			[
				'href'       => '/wp-admin/update-core.php',
				'target'     => '',
				'rel'        => '',
				// The link shows as an icon of what it manages: the to-do's own icon.
				'icon_class' => $pluginUpdatesGroup[ 'icon_class' ],
			],
			\array_intersect_key(
				$pluginUpdatesGroup[ 'management_links' ][ 0 ],
				\array_flip( [ 'href', 'target', 'rel', 'icon_class' ] )
			)
		);
		$this->assertCount( 1, $pluginUpdatesGroup[ 'management_links' ] );
		$this->assertNotEmpty( $pluginUpdatesGroup[ 'maintenance_rows' ] );
		$this->assertSame(
			'maintenance_item_ignore',
			$this->decodeAjaxAction( $pluginUpdatesGroup[ 'maintenance_rows' ][ 0 ][ 'actions' ][ 0 ][ 'ajax_action_json' ] )[ 'ex' ] ?? ''
		);
		$this->assertTrue( $pluginUpdatesGroup[ 'maintenance_rows' ][ 0 ][ 'actions' ][ 0 ][ 'is_action' ] ?? false );
		// The plugins all share the to-do's drawer, so the group's heading opens it and no plugin's row does.
		$this->assertSame( 'drawer:wp_plugins_updates', $pluginUpdatesGroup[ 'heading_drawer_json' ] );
		$this->assertSame( '', $pluginUpdatesGroup[ 'maintenance_rows' ][ 0 ][ 'drawer_json' ] );
		$this->assertSame( '', $pluginUpdatesGroup[ 'drill_hint' ] );
		$this->assertSame( 'maintenance', $pluginUpdatesGroup[ 'detail_shell' ] );
	}

	public function test_vulnerability_group_counts_assets_instead_of_individual_vulnerabilities() :void {
		$builder = $this->createBuilder( [], [], [
			'count' => 2,
			'status' => 'critical',
			'sections' => [
				'vulnerable' => [
					'ignored_items' => [],
					'label' => 'Known Vulnerabilities',
					'count' => 2,
					'status' => 'critical',
					'items' => [
						[ 'key' => 'vulnerability-plugin-example', 'asset_key' => 'example/example.php', 'asset_type' => 'plugin', 'label' => 'Example Plugin', 'description' => '3 known vulnerabilities', 'count' => 3, 'severity' => 'critical', 'actions' => [] ],
						[ 'key' => 'vulnerability-theme-example', 'asset_key' => 'example', 'asset_type' => 'theme', 'label' => 'Example Theme', 'description' => '2 known vulnerabilities', 'count' => 2, 'severity' => 'critical', 'actions' => [] ],
					],
				],
			],
		] );
		$payload = $this->buildLayerAndGroup( $builder, 'critical', 'vulnerabilities', [
			'items' => [ [ 'key' => 'vulnerable_assets', 'count' => 2, 'severity' => 'critical', 'zone' => 'scans' ] ],
		], [ 'scans' => [], 'maintenance' => [] ] );

		$this->assertSame( [ [ 'vulnerabilities' ] ], $this->sectionGroupKeys( $payload[ 'layer' ][ 'active_sections' ] ) );
		$group = $payload[ 'selected_group' ];
		$this->assertSame( 2, $group[ 'item_count' ] );
		$this->assertSame( '2 plugins/themes contain known vulnerabilities.', $group[ 'narrative' ] );
		// A vulnerable plugin puts the Plugins screen's Vulnerable view in the group's heading, and a vulnerable theme the
		// Themes screen, each in a new tab.
		$this->assertSame(
			[
				[ '/wp-admin/plugins.php?plugin_status=vulnerable', '_blank' ],
				[ '/wp-admin/themes.php', '_blank' ],
			],
			\array_map(
				static fn( array $link ) :array => [ $link[ 'href' ], $link[ 'target' ] ],
				$group[ 'management_links' ]
			)
		);
		$this->assertFalse( $group[ 'is_interactive' ] );
		$this->assertSame( [], $group[ 'selection' ][ 'detail_render_action' ] );
		$this->assertSame( [], $group[ 'render_action_data' ] );
		$this->assertSame( [], $group[ 'selection' ][ 'detail_render_action' ] );
	}

	public function test_build_reads_vulnerabilities_payload_once_when_expanding_both_sections() :void {
		$builder = $this->createBuilder(
			[],
			[],
			[
				'count'    => 2,
				'status'   => 'critical',
				'sections' => [
					'vulnerable' => [
						'ignored_items' => [],
						'label' => 'Known Vulnerabilities',
						'count' => 1,
						'status' => 'critical',
						'items' => [
							[
								'key'         => 'vulnerability-plugin-example-plugin',
								'asset_key'   => 'example-plugin',
								'asset_type'  => 'plugin',
								'label'       => 'Example Plugin',
								'description' => '1 known vulnerability needs review.',
								'count'       => 1,
								'severity'    => 'critical',
								'actions'     => [],
							],
						],
					],
					'abandoned'  => [
						'ignored_items' => [],
						'label' => 'Abandoned Assets',
						'count' => 1,
						'status' => 'critical',
						'items' => [
							[
								'key'         => 'abandoned-theme-example-theme',
								'asset_key'   => 'example-theme',
								'asset_type'  => 'theme',
								'label'       => 'Example Theme',
								'description' => 'This asset appears to be abandoned and should be reviewed.',
								'count'       => 1,
								'severity'    => 'critical',
								'actions'     => [],
							],
						],
					],
				],
			]
		);

		$data = $builder->build(
			'critical',
			[
				'items' => [
					[
						'key'      => 'vulnerable_assets',
						'count'    => 1,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
					[
						'key'      => 'abandoned',
						'count'    => 1,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
				],
			],
			[
				'scans'       => [],
				'maintenance' => [],
			]
		);

		$this->assertSame(
			[ 'vulnerabilities', 'abandoned' ],
			\array_column( $this->flattenLayerGroups( $data ), 'key' )
		);
		$this->assertSame( 1, $builder->getVulnerabilitiesPayloadCalls() );
	}

	public function test_build_review_bucket_keeps_grouped_healthy_maintenance_groups_resolvable() :void {
		$builder = $this->createBuilder(
			[],
			[],
			[],
			[
				[
					'key'           => 'wp_updates',
					'zone'          => 'maintenance',
					'label'         => 'WordPress Version',
					'icon_class'    => 'bi bi-wordpress',
					'count'         => 0,
					'severity'      => 'good',
					'drill_bucket'  => 'review',
					'description'   => 'WordPress is up to date.',
					'href'          => '/wp-admin/update-core.php',
					'action'        => 'Manage Updates',
					'target'        => '',
					'cta'           => [
						'href'   => '/wp-admin/update-core.php',
						'label'  => 'Manage Updates',
						'target' => '',
					],
					'toggle_action' => [],
					'expansion'     => [],
					'drawer_json'   => '',
				],
				[
					'key'           => 'default_admin_user',
					'zone'          => 'maintenance',
					'label'         => 'Default Admin User',
					'icon_class'    => 'bi bi-person-fill-lock',
					'count'         => 0,
					'severity'      => 'good',
					'drill_bucket'  => 'review',
					'description'   => 'This to-do is currently ignored.',
					'href'          => '/wp-admin/users.php',
					'action'        => 'Manage Users',
					'target'        => '',
					'cta'           => [
						'href'   => '/wp-admin/users.php',
						'label'  => 'Manage Users',
						'target' => '',
					],
					'toggle_action' => [
						'kind'             => 'unignore',
						'label'            => 'Stop ignoring',
						'href'             => '',
						'is_action'        => true,
						'icon'             => 'bi bi-eye-fill',
						'tooltip'          => 'Stop ignoring this to-do',
						'target'           => '',
						'ajax_action_json' => '{"ex":"maintenance_item_unignore"}',
						'maintenance_key'  => 'wp_plugins_updates',
					],
					'expansion'     => [],
					'drawer_json'   => '',
				],
			]
		);

		$payload = $this->buildLayerAndGroup( $builder, 'review',
			'maintenance_wordpress',
			[
				'items' => [
				],
			],
			[
				'scans'       => [],
				'maintenance' => [
					[
						'key'               => 'wp_updates',
						'label'             => 'WordPress Version',
						'description'       => 'WordPress is up to date.',
						'drill_bucket'      => 'review',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-check-circle-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
					[
						'key'               => 'default_admin_user',
						'label'             => 'Default Admin User',
						'description'       => 'This to-do is currently ignored.',
						'drill_bucket'      => 'review',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
				],
			]
		);

		$this->assertSame( [], $this->flattenSections( $payload[ 'layer' ][ 'active_sections' ] ) );
		$this->assertSame( [ 'maintenance_wordpress' ], \array_column( $this->flattenSections( $payload[ 'layer' ][ 'healthy_sections' ] ), 'key' ) );
		$this->assertSame( 'good', $this->flattenSections( $payload[ 'layer' ][ 'healthy_sections' ] )[ 0 ][ 'status' ] );
		$this->assertSame( '', $this->flattenSections( $payload[ 'layer' ][ 'healthy_sections' ] )[ 0 ][ 'drill_hint' ] );
		$this->assertArrayNotHasKey( 'next_move', $payload[ 'selected_group' ] );
		$this->assertSame( 'maintenance_wordpress', $payload[ 'selected_group' ][ 'key' ] );
		$this->assertSame( 2, $payload[ 'selected_group' ][ 'item_count' ] );
		$this->assertSame( [], $payload[ 'selected_group' ][ 'management_links' ] );
		$selectedRows = \array_values( $payload[ 'selected_group' ][ 'maintenance_rows' ] );
		$this->assertCount( 1, $selectedRows );
		$this->assertSame( [], $this->linkActions( $selectedRows[ 0 ] ) );
		// The ignored item is listed apart, so it can be restored, and restoring is all its row offers.
		$ignoredRows = \array_values( $payload[ 'selected_group' ][ 'ignored_rows' ] );
		$this->assertCount( 1, $ignoredRows );
		$this->assertCount( 1, $ignoredRows[ 0 ][ 'actions' ] );
		$this->assertSame(
			'maintenance_item_unignore',
			$this->decodeAjaxAction( $ignoredRows[ 0 ][ 'actions' ][ 0 ][ 'ajax_action_json' ] )[ 'ex' ] ?? ''
		);
	}

	public function test_abandoned_rows_offer_ignore_and_list_ignored_rows_while_vulnerable_rows_do_not() :void {
		$vulnerable = $this->assetItem( 'vulnerability', 'Vulnerable Plugin' );
		$active = $this->assetItem( 'abandoned', 'Active Plugin', 'ignore' );
		$ignored = $this->assetItem( 'abandoned', 'Ignored Plugin', 'unignore' );
		$builder = $this->createBuilder( [], [], [
			'count'    => 2,
			'status'   => 'critical',
			'sections' => [
				'vulnerable' => [ 'label' => 'Known Vulnerabilities', 'count' => 1, 'status' => 'critical', 'items' => [ $vulnerable ], 'ignored_items' => [] ],
				'abandoned'  => [ 'label' => 'Abandoned Assets', 'count' => 1, 'status' => 'critical', 'items' => [ $active ], 'ignored_items' => [ $ignored ] ],
			],
		] );

		$data = $builder->build(
			'critical',
			[
				'items' => [
					[ 'key' => 'vulnerable_assets', 'count' => 1, 'severity' => 'critical', 'zone' => 'scans' ],
					[ 'key' => 'abandoned', 'count' => 1, 'severity' => 'critical', 'zone' => 'scans' ],
				],
			],
			[ 'scans' => [], 'maintenance' => [] ]
		);
		$groups = \array_column( $this->flattenLayerGroups( $data ), null, 'key' );

		$this->assertSame( [ false ], \array_column( $groups[ 'vulnerabilities' ][ 'maintenance_rows' ][ 0 ][ 'actions' ], 'is_action' ) );
		$this->assertSame( [], $groups[ 'vulnerabilities' ][ 'ignored_rows' ] );

		$this->assertSame( 1, $groups[ 'abandoned' ][ 'item_count' ] );
		$activeRow = $groups[ 'abandoned' ][ 'maintenance_rows' ][ 0 ];
		$this->assertFalse( $activeRow[ 'is_ignored' ] );
		$this->assertSame( 'ignore', $activeRow[ 'actions' ][ 0 ][ 'kind' ] );
		$this->assertSame( [ 'sub_action' => 'ignore' ], \json_decode( $activeRow[ 'actions' ][ 0 ][ 'ajax_action_json' ], true ) );

		$ignoredRow = $groups[ 'abandoned' ][ 'ignored_rows' ][ 0 ];
		$this->assertTrue( $ignoredRow[ 'is_ignored' ] );
		$this->assertSame( 'Ignored Plugin', $ignoredRow[ 'title' ] );
		$this->assertSame( 'unignore', $ignoredRow[ 'actions' ][ 0 ][ 'kind' ] );
	}

	public function test_every_abandoned_plugin_ignored_is_a_passing_group_that_still_lists_them() :void {
		$builder = $this->createBuilder( [], [], [
			'count'    => 0,
			'status'   => 'good',
			'sections' => [
				'vulnerable' => [ 'label' => 'Known Vulnerabilities', 'count' => 0, 'status' => 'good', 'items' => [], 'ignored_items' => [] ],
				'abandoned'  => [
					'label'         => 'Abandoned Assets',
					'count'         => 0,
					'status'        => 'good',
					'items'         => [],
					'ignored_items' => [ $this->assetItem( 'abandoned', 'Ignored Plugin', 'unignore' ) ],
				],
			],
		] );

		$data = $builder->build(
			'critical',
			[ 'items' => [] ],
			[
				'scans'       => [
					[
						'key'               => 'abandoned',
						'label'             => 'Abandoned Assets',
						'description'       => 'Previous scans did not detect any abandoned assets.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
				],
				'maintenance' => [],
			]
		);

		$this->assertSame( [], $data[ 'active_sections' ] );
		$group = \array_column( $this->flattenSections( $data[ 'healthy_sections' ] ), null, 'key' )[ 'abandoned' ];
		$this->assertSame( 0, $group[ 'item_count' ] );
		$this->assertSame( 'good', $group[ 'status' ] );
		$this->assertSame( [], $group[ 'maintenance_rows' ] );
		$this->assertSame( 'Ignored Plugin', $group[ 'ignored_rows' ][ 0 ][ 'title' ] );
		// Its heading still links to where its plugins are managed, as its rows don't.
		$this->assertSame( [ '/wp-admin/plugins.php' ], \array_column( $group[ 'management_links' ], 'href' ) );
	}

	private function assetItem( string $prefix, string $label, string $ignoreKind = '' ) :array {
		$item = [
			'key'         => $prefix.'-plugin-'.$label,
			'asset_key'   => $label,
			'asset_type'  => 'plugin',
			'label'       => $label,
			'description' => 'Needs review.',
			'count'       => 1,
			'severity'    => 'critical',
			'actions'     => $ignoreKind === '' ? [
				[ 'href' => '/wp-admin/plugins.php', 'label' => 'Go to plugin', 'type' => 'navigate' ],
			] : [],
		];
		if ( $ignoreKind !== '' ) {
			$item[ 'ignore_action' ] = [
				'kind'        => $ignoreKind,
				'label'       => 'Toggle',
				'icon'        => 'bi bi-eye',
				'tooltip'     => 'Toggle',
				'ajax_action' => [ 'sub_action' => $ignoreKind ],
			];
		}
		return $item;
	}

	public function test_build_critical_bucket_keeps_healthy_vulnerability_and_abandoned_groups_together() :void {
		$builder = $this->createBuilder();

		$payload = $this->buildLayerAndGroup( $builder, 'critical',
			'vulnerabilities',
			[
				'items' => [],
			],
			[
				'scans'       => [
					[
						'key'               => 'vulnerable_assets',
						'label'             => 'Known Vulnerabilities',
						'description'       => 'Previous scans did not detect any vulnerable assets.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
					[
						'key'               => 'abandoned',
						'label'             => 'Abandoned Assets',
						'description'       => 'Previous scans did not detect any abandoned assets.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
				],
				'maintenance' => [],
			]
		);

		$this->assertSame( [ [ 'vulnerabilities', 'abandoned' ] ], $this->sectionGroupKeys( $payload[ 'layer' ][ 'healthy_sections' ] ) );
		$healthyGroups = $this->flattenSections( $payload[ 'layer' ][ 'healthy_sections' ] );
		$this->assertSame( [ 'vulnerabilities', 'abandoned' ], \array_column( $healthyGroups, 'key' ) );
		$this->assertSame( 'expandable', $healthyGroups[ 0 ][ 'card_type' ] );
		$this->assertSame( 'expandable', $healthyGroups[ 1 ][ 'card_type' ] );
		$this->assertFalse( $healthyGroups[ 0 ][ 'is_interactive' ] );
		$this->assertFalse( $healthyGroups[ 1 ][ 'is_interactive' ] );
		$this->assertSame( [], $healthyGroups[ 0 ][ 'render_action_data' ] );
		$this->assertSame( [], $healthyGroups[ 1 ][ 'render_action_data' ] );
		$this->assertSame( 'vulnerabilities', $payload[ 'selected_group' ][ 'key' ] );
		$this->assertSame( 'expandable', $payload[ 'selected_group' ][ 'card_type' ] );
		$this->assertFalse( $payload[ 'selected_group' ][ 'is_interactive' ] );
		$this->assertSame( [], $payload[ 'selected_group' ][ 'render_action_data' ] );
		$this->assertSame( '', $payload[ 'selected_group' ][ 'drill_hint' ] );
	}

	public function test_build_critical_bucket_includes_healthy_cloaked_plugins_group() :void {
		$builder = $this->createBuilder();

		$payload = $this->buildLayerAndGroup( $builder, 'critical',
			'hidden_plugins',
			[
				'items' => [],
			],
			[
				'scans'       => [
					[
						'key'               => 'hidden_plugins',
						'label'             => 'Cloaked Plugins',
						'description'       => 'No cloaked plugins detected.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => 'bi bi-eye-slash-fill',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
				],
				'maintenance' => [],
			]
		);

		$this->assertSame( [ [ 'hidden_plugins' ] ], $this->sectionGroupKeys( $payload[ 'layer' ][ 'healthy_sections' ] ) );
		$this->assertSame( 'hidden_plugins', $payload[ 'selected_group' ][ 'key' ] );
		$this->assertSame( 'good', $payload[ 'selected_group' ][ 'status' ] );
		$this->assertSame( 'expandable', $payload[ 'selected_group' ][ 'card_type' ] );
		$this->assertFalse( $payload[ 'selected_group' ][ 'is_interactive' ] );
		$this->assertSame( [], $payload[ 'selected_group' ][ 'render_action_data' ] );
		$this->assertSame( [], $payload[ 'selected_group' ][ 'selection' ][ 'detail_render_action' ] );
		$this->assertCount( 1, $payload[ 'selected_group' ][ 'ignored_rows' ] );
		$this->assertSame( [], $payload[ 'selected_group' ][ 'selection' ][ 'header' ][ 'actions' ] );
	}

	public function test_build_critical_bucket_keeps_empty_cloaked_plugins_noninteractive_without_a_detail_action() :void {
		$payload = $this->buildLayerAndGroup( $this->createBuilder(), 'critical',
			'hidden_plugins',
			[ 'items' => [] ],
			[
				'scans' => [ [
					'key'               => 'hidden_plugins',
					'label'             => 'Cloaked Plugins',
					'description'       => 'No cloaked plugins detected.',
					'drill_bucket'      => 'critical',
					'item_icon_class'   => 'bi bi-eye-slash-fill',
					'status'            => 'good',
					'status_label'      => 'Good',
					'status_icon_class' => 'bi bi-patch-check-fill',
					'is_ignored'        => false,
					'is_waiting'        => false,
				] ],
				'maintenance' => [],
			]
		);
		$group = $payload[ 'selected_group' ];

		$this->assertFalse( $group[ 'is_interactive' ] );
		$this->assertSame( [], $group[ 'render_action_data' ] );
		$this->assertSame( [], $group[ 'selection' ][ 'detail_render_action' ] );
	}

	public function test_build_critical_bucket_includes_clickable_healthy_direct_scan_group_for_ignored_only_results() :void {
		$builder = $this->createBuilder(
			[],
			[],
			[],
			[],
			[
				'malware' => [
					'is_available'          => true,
					'show_in_actions_queue' => true,
				],
			],
			[
				'malware:malware' => [
					'active_count'  => 0,
					'ignored_count' => 2,
				],
			]
		);

		$payload = $this->buildLayerAndGroup( $builder, 'critical',
			'malware',
			[
				'items' => [],
			],
			[
				'scans'       => [],
				'maintenance' => [],
			]
		);

		$this->assertSame( [ [ 'malware' ] ], $this->sectionGroupKeys( $payload[ 'layer' ][ 'healthy_sections' ] ) );
		$this->assertSame( 'malware', $payload[ 'selected_group' ][ 'key' ] );
		$this->assertSame( 'good', $payload[ 'selected_group' ][ 'status' ] );
		$this->assertTrue( $payload[ 'selected_group' ][ 'is_interactive' ] );
		$this->assertSame(
			'scanresults_malware',
			$payload[ 'selected_group' ][ 'selection' ][ 'detail_render_action' ][ 'render_slug' ] ?? ''
		);
		$this->assertSame( [], $payload[ 'selected_group' ][ 'selection' ][ 'header' ][ 'actions' ] );
	}

	public function test_build_with_selected_group_resolves_healthy_abandoned_group_without_falling_back_to_vulnerabilities() :void {
		$builder = $this->createBuilder();

		$payload = $this->buildLayerAndGroup( $builder, 'critical',
			'abandoned',
			[
				'items' => [],
			],
			[
				'scans'       => [
					[
						'key'               => 'vulnerable_assets',
						'label'             => 'Known Vulnerabilities',
						'description'       => 'Previous scans did not detect any vulnerable assets.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
					[
						'key'               => 'abandoned',
						'label'             => 'Abandoned Assets',
						'description'       => 'Previous scans did not detect any abandoned assets.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
				],
				'maintenance' => [],
			]
		);

		$this->assertSame( 'abandoned', $payload[ 'selected_group' ][ 'key' ] );
		$this->assertSame( [], $payload[ 'selected_group' ][ 'render_action_data' ] );
		$this->assertFalse( $payload[ 'selected_group' ][ 'is_interactive' ] );
	}

	public function test_build_keeps_healthy_scan_sections_visible_after_active_vulnerability_section() :void {
		$builder = $this->createBuilder(
			[],
			[],
			[
				'count'    => 1,
				'status'   => 'critical',
				'sections' => [
					'vulnerable' => [
						'ignored_items' => [],
						'label' => 'Known Vulnerabilities',
						'count' => 1,
						'status' => 'critical',
						'items' => [
							[
								'key'         => 'vulnerability-plugin-example-plugin',
								'asset_key'   => 'example-plugin',
								'asset_type'  => 'plugin',
								'label'       => 'Example Plugin',
								'description' => '1 known vulnerability needs review.',
								'count'       => 1,
								'severity'    => 'critical',
								'actions'     => [],
							],
						],
					],
					'abandoned'  => [
						'ignored_items' => [],
						'label' => 'Abandoned Assets',
						'count' => 0,
						'status' => 'good',
						'items' => [],
					],
				],
			]
		);

		$data = $builder->build(
			'critical',
			[
				'items' => [
					[
						'key'      => 'vulnerable_assets',
						'count'    => 1,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
				],
			],
			[
				'scans'       => [
					[
						'key'               => 'theme_files',
						'label'             => 'Theme Files',
						'description'       => 'All theme files appear to be valid.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
					[
						'key'               => 'abandoned',
						'label'             => 'Abandoned Assets',
						'description'       => 'Previous scans did not detect any abandoned assets.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
				],
				'maintenance' => [],
			]
		);

		$this->assertSame( [ [ 'vulnerabilities', 'abandoned' ] ], $this->sectionGroupKeys( $data[ 'active_sections' ] ) );
		$this->assertSame( [ [ 'themes' ] ], $this->sectionGroupKeys( $data[ 'healthy_sections' ] ) );
		$this->assertSame(
			[ 'vulnerabilities', 'abandoned' ],
			\array_column( $data[ 'active_sections' ][ 0 ][ 'groups' ], 'key' )
		);
		$this->assertSame(
			[ 'themes' ],
			\array_column( $this->flattenSections( $data[ 'healthy_sections' ] ), 'key' )
		);
	}

	public function test_build_review_bucket_lists_unlocked_critical_files_as_the_file_locker_group() :void {
		$payload = $this->buildLayerAndGroup( $this->createBuilder(), 'review',
			'file_locker',
			[
				'items' => [
					[
						'key'         => 'file_locker_unlocked',
						'label'       => 'File Locker',
						'description' => 'unlocked-sentinel',
						'count'       => 3,
						'severity'    => 'warning',
						'zone'        => 'scans',
						'source'      => 'scan',
					],
				],
			],
			[
				'scans'       => [],
				'maintenance' => [],
			]
		);

		$this->assertSame( [ [ 'file_locker' ] ], $this->sectionGroupKeys( $payload[ 'layer' ][ 'active_sections' ] ) );
		$group = $payload[ 'selected_group' ];
		$this->assertSame( 3, $group[ 'item_count' ] );
		$this->assertSame( 'warning', $group[ 'status' ] );
		$this->assertSame( 'unlocked-sentinel', $group[ 'narrative' ] );
		$this->assertSame( 'bi bi-file-lock2', $group[ 'drill_icon' ] );
		$this->assertSame( 'scanresults_filelocker', $group[ 'selection' ][ 'detail_render_action' ][ 'render_slug' ] ?? '' );
	}

	public function test_build_with_selected_group_keeps_healthy_file_locker_interactive_at_zero_items() :void {
		$builder = $this->createBuilder();

		$payload = $this->buildLayerAndGroup( $builder, 'critical',
			'file_locker',
			[
				'items' => [],
			],
			[
				'scans'       => [
					[
						'key'               => 'file_locker',
						'label'             => 'File Locker',
						'description'       => 'Locked files are healthy.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
				],
				'maintenance' => [],
			]
		);

		$healthyGroups = $this->flattenSections( $payload[ 'layer' ][ 'healthy_sections' ] );

		$this->assertSame( [ 'file_locker' ], \array_column( $healthyGroups, 'key' ) );
		$this->assertSame( 'asset_cards', $healthyGroups[ 0 ][ 'detail_shell' ] );
		$this->assertTrue( $healthyGroups[ 0 ][ 'is_interactive' ] );
		$this->assertSame( 0, $healthyGroups[ 0 ][ 'item_count' ] );
		$this->assertSame( 'actions_queue', $healthyGroups[ 0 ][ 'render_action_data' ][ 'display_context' ] ?? '' );
		$this->assertSame( 'file_locker', $payload[ 'selected_group' ][ 'key' ] );
		$this->assertSame( 'asset_cards', $payload[ 'selected_group' ][ 'detail_shell' ] );
		$this->assertTrue( $payload[ 'selected_group' ][ 'is_interactive' ] );
		$this->assertSame( 0, $payload[ 'selected_group' ][ 'item_count' ] );
		$this->assertSame( 'actions_queue', $payload[ 'selected_group' ][ 'render_action_data' ][ 'display_context' ] ?? '' );
		$this->assertSame( 'scanresults_filelocker', $payload[ 'selected_group' ][ 'selection' ][ 'detail_render_action' ][ 'render_slug' ] ?? '' );
	}

	public function test_build_critical_bucket_does_not_load_asset_sources_for_healthy_scan_rows() :void {
		$builder = $this->createBuilder();

		$data = $builder->build(
			'critical',
			[ 'items' => [] ],
			[
				'scans'       => [
					[
						'key'               => 'wp_files',
						'label'             => 'scan-label-wp',
						'description'       => 'scan-description-wp',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'status-label-good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
					[
						'key'               => 'plugin_files',
						'label'             => 'scan-label-plugin',
						'description'       => 'scan-description-plugin',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'status-label-good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
					[
						'key'               => 'theme_files',
						'label'             => 'scan-label-theme',
						'description'       => 'scan-description-theme',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'status-label-good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
				],
				'maintenance' => [],
			]
		);

		$this->assertSame( [], $data[ 'active_sections' ] );
		$this->assertSame( [ [ 'wordpress', 'plugins', 'themes' ] ], $this->sectionGroupKeys( $data[ 'healthy_sections' ] ) );
		$this->assertSame( [], $builder->getPluginPaneCalls() );
		$this->assertSame( [], $builder->getThemePaneCalls() );
	}

	public function test_build_reuses_shared_active_pane_options_for_scan_groups() :void {
		$builder = $this->createBuilder(
			[
				$this->makeQueueAssetSummary( 'example-plugin', 'Example Plugin', 3, 'plugin', 'example-plugin/example-plugin.php' ),
			],
			[
				$this->makeQueueAssetSummary( 'example-theme', 'Example Theme', 1, 'theme', 'example-theme' ),
			],
			[]
		);

		$builder->build(
			'critical',
			[
				'items' => [
					[
						'key'      => 'plugin_files',
						'count'    => 3,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
					[
						'key'      => 'theme_files',
						'count'    => 1,
						'severity' => 'critical',
						'zone'     => 'scans',
					],
				],
			],
			[
				'scans'       => [
					[
						'key'               => 'plugin_files',
						'label'             => 'Plugin Files',
						'description'       => 'All plugin files appear to be valid.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
					[
						'key'               => 'theme_files',
						'label'             => 'Theme Files',
						'description'       => 'All theme files appear to be valid.',
						'drill_bucket'      => 'critical',
						'item_icon_class'   => '',
						'status'            => 'good',
						'status_label'      => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored'        => false,
						'is_waiting'        => false,
					],
				],
				'maintenance' => [],
			]
		);

		$this->assertSame(
			[
				[ 'include_ignored' => false, 'include_repaired' => false, 'include_deleted' => false, 'ignored_only' => false ],
			],
			$builder->getPluginPaneCalls()
		);
		$this->assertSame(
			[
				[ 'include_ignored' => false, 'include_repaired' => false, 'include_deleted' => false, 'ignored_only' => false ],
			],
			$builder->getThemePaneCalls()
		);
	}

	/**
	 * @param list<GroupSectionData> $sections
	 * @return list<array<string,mixed>>
	 */
	private function flattenSections( array $sections ) :array {
		return \array_merge( [], ...\array_map(
			static fn( array $section ) :array => $section[ 'groups' ],
			$sections
		) );
	}

	private function assertGroupDetailRenderActionsAllowedByPolicy( array $groups, string $context ) :void {
		foreach ( $groups as $group ) {
			$detailRenderAction = $group[ 'selection' ][ 'detail_render_action' ] ?? [];
			if ( \is_array( $detailRenderAction ) && !empty( $detailRenderAction ) ) {
				$this->assertAjaxRenderPayloadAllowedByPolicy(
					$detailRenderAction,
					$context.':'.(string)( $group[ 'key' ] ?? '' )
				);
			}
		}
	}

	/**
	 * @param list<GroupSectionData> $sections
	 * @return list<list<string>>
	 */
	private function sectionGroupKeys( array $sections ) :array {
		return \array_map(
			static fn( array $section ) :array => \array_column( $section[ 'groups' ], 'key' ),
			$sections
		);
	}

	/**
	 * @param array{active_sections:list<GroupSectionData>,healthy_sections:list<GroupSectionData>} $layer
	 * @return list<array<string,mixed>>
	 */
	private function flattenLayerGroups( array $layer ) :array {
		return \array_merge(
			$this->flattenSections( $layer[ 'active_sections' ] ),
			$this->flattenSections( $layer[ 'healthy_sections' ] )
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function decodeAjaxAction( string $ajaxActionJson ) :array {
		$decoded = \json_decode( $ajaxActionJson, true );
		return \is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * A row's actions that take you somewhere else, rather than acting on the item there and then.
	 * @return list<array<string,mixed>>
	 */
	private function linkActions( array $row ) :array {
		return \array_values( \array_filter( $row[ 'actions' ], static fn( array $action ) :bool => !$action[ 'is_action' ] ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function makeQueueAssetSummary( string $key, string $title, int $count, string $subjectType, string $subjectId ) :array {
		return [
			'key'          => $key,
			'status'       => 'warning',
			'icon_class'   => $subjectType === 'plugin' ? 'bi bi-plug-fill' : 'bi bi-palette-fill',
			'title'        => $title,
			'stat_text'    => \sprintf( $count === 1 ? '%s file needs review' : '%s files need review', $count ),
			'meta_text'    => $subjectId,
			'count_badge'  => $count,
			'subject_type' => $subjectType,
			'subject_id'   => $subjectId,
			'has_update'   => false,
		];
	}

	private function buildLayerAndGroup(
		ActionsQueueGroupsBuilder $builder,
		string $bucketKey,
		string $groupKey,
		array $attentionQuery,
		array $assessmentRowsByZone
	) :array {
		return [
			'layer'          => $builder->build( $bucketKey, $attentionQuery, $assessmentRowsByZone ),
			'selected_group' => $builder->buildGroup( $bucketKey, $groupKey, $attentionQuery, $assessmentRowsByZone ),
		];
	}

	private function createBuilder(
		array $pluginCards = [],
		array $themeCards = [],
		array $vulnerabilities = [],
		array $maintenanceItems = [],
		array $tabAvailability = [],
		array $scopeCountsByActionScope = []
	) :ActionsQueueGroupsBuilder {
		return new class(
			$pluginCards,
			$themeCards,
			$vulnerabilities,
			$maintenanceItems,
			$tabAvailability,
			$scopeCountsByActionScope
		) extends ActionsQueueGroupsBuilder {

			private ?ActionsQueueGroupScanSource $scanSource = null;
			private ?ActionsQueueGroupMaintenanceSource $maintenanceSource = null;
			private array $pluginCards;
			private array $themeCards;
			private array $vulnerabilities;
			private array $maintenanceItems;
			private array $tabAvailability;
			private array $scopeCountsByActionScope;

			public function __construct(
				array $pluginCards,
				array $themeCards,
				array $vulnerabilities,
				array $maintenanceItems,
				array $tabAvailability,
				array $scopeCountsByActionScope
			) {
				$this->pluginCards = $pluginCards;
				$this->themeCards = $themeCards;
				$this->vulnerabilities = $vulnerabilities;
				$this->maintenanceItems = $maintenanceItems;
				$this->tabAvailability = $tabAvailability;
				$this->scopeCountsByActionScope = $scopeCountsByActionScope;
			}

			protected function buildBucketsBuilder() :ActionsQueueBucketsBuilder {
				return new ActionsQueueBucketsBuilder( $this->buildRailTabAvailability() );
			}

			protected function buildRailTabAvailability() :ScansResultsRailTabAvailability {
				return new class( $this->tabAvailability ) extends ScansResultsRailTabAvailability {

					private array $states;

					public function __construct( array $states ) {
						$this->states = $states;
					}

					public function build( string $tabKey ) :array {
						$state = $this->states[ $tabKey ] ?? [];
						$isAvailable = (bool)( $state[ 'is_available' ] ?? true );

						return \array_merge( [
							'is_available'          => $isAvailable,
							'show_in_actions_queue' => true,
							'show_in_fix_now'       => true,
							'disabled_reason'       => '',
							'disabled_message'      => '',
							'disabled_status'       => 'neutral',
							'disabled_actions'      => [],
						], $state );
					}
				};
			}

			protected function buildContractBuilder() :ActionsQueueGroupContractBuilder {
				return new ActionsQueueGroupContractBuilder(
					new ActionsQueueGroupDefinitions( new ScanResultsDisplayOptions() ),
					new ActionsQueueDrillDownPresentationBuilder(),
					null,
					null,
					$this->buildScanResultScopeStateBuilder()
				);
			}

			protected function buildScanResultScopeStateBuilder() :ActionsQueueScanResultScopeStateBuilder {
				return new class( $this->scopeCountsByActionScope ) extends ActionsQueueScanResultScopeStateBuilder {

					private array $scopeCountsByActionScope;

					public function __construct( array $scopeCountsByActionScope ) {
						$this->scopeCountsByActionScope = $scopeCountsByActionScope;
					}

					public function buildCountsForActionScope( string $type, string $file ) :array {
						$scopeKey = $type.':'.$file;
						$counts = $this->scopeCountsByActionScope[ $scopeKey ] ?? [];

						return [
							'scope'         => [
								'type' => $type,
								'file' => $file,
							],
							'active_count'  => (int)( $counts[ 'active_count' ] ?? 0 ),
							'ignored_count' => (int)( $counts[ 'ignored_count' ] ?? 0 ),
						];
					}
				};
			}

			protected function buildGroupScanSource() :ActionsQueueGroupScanSource {
				if ( $this->scanSource === null ) {
					$this->scanSource = new class(
						$this->pluginCards,
						$this->themeCards,
						$this->vulnerabilities
					) extends ActionsQueueGroupScanSource {

						private int $vulnerabilitiesPayloadCalls = 0;
						private array $pluginPaneCalls = [];
						private array $themePaneCalls = [];
						private ?array $vulnerabilitiesPayload = null;
						private array $pluginCards;
						private array $themeCards;
						private array $vulnerabilities;

						public function __construct(
							array $pluginCards,
							array $themeCards,
							array $vulnerabilities
						) {
							$this->pluginCards = $pluginCards;
							$this->themeCards = $themeCards;
							$this->vulnerabilities = $vulnerabilities;
						}

						public function activeAssetSummariesForSource( string $assetSource ) :array {
							if ( $assetSource === 'plugins' ) {
								$this->pluginPaneCalls[] = [
									'include_ignored'  => false,
									'include_repaired' => false,
									'include_deleted'  => false,
									'ignored_only'     => false,
								];
								return $this->pluginCards;
							}

							if ( $assetSource === 'themes' ) {
								$this->themePaneCalls[] = [
									'include_ignored'  => false,
									'include_repaired' => false,
									'include_deleted'  => false,
									'ignored_only'     => false,
								];
								return $this->themeCards;
							}

							return [];
						}

						public function vulnerabilitySection( string $sectionKey ) :array {
							if ( $this->vulnerabilitiesPayload === null ) {
								$this->vulnerabilitiesPayloadCalls++;
								$this->vulnerabilitiesPayload = $this->vulnerabilities !== []
									? $this->vulnerabilities
									: [
										'count'    => 0,
										'status'   => 'good',
										'sections' => [
											'vulnerable' => [
												'ignored_items' => [],
												'label' => 'Known Vulnerabilities',
												'count' => 0,
												'status' => 'good',
												'items' => [],
											],
											'abandoned'  => [
												'ignored_items' => [],
												'label' => 'Abandoned Assets',
												'count' => 0,
												'status' => 'good',
												'items' => [],
											],
										],
									];
							}
							return $this->vulnerabilitiesPayload[ 'sections' ][ $sectionKey ];
						}

						public function cloakedPluginRows() :array {
							$rows = new ActionsQueueCompactSummaryRowBuilder();
							return [
								'active'  => [
									$rows->build( 'bi bi-plug', 'Cloaked One', 'Hidden' ),
									$rows->build( 'bi bi-plug', 'Cloaked Two', 'Hidden' ),
								],
								'ignored' => [ $rows->build( 'bi bi-plug', 'Cloaked Three', 'Hidden', 'Ignored', true ) ],
							];
						}

						public function wordpressFileCount() :int {
							return 40;
						}

						public function getVulnerabilitiesPayloadCalls() :int {
							return $this->vulnerabilitiesPayloadCalls;
						}

						public function getPluginPaneCalls() :array {
							return $this->pluginPaneCalls;
						}

						public function getThemePaneCalls() :array {
							return $this->themePaneCalls;
						}
					};
				}

				return $this->scanSource;
			}

			protected function buildGroupMaintenanceSource() :ActionsQueueGroupMaintenanceSource {
				if ( $this->maintenanceSource === null ) {
					$this->maintenanceSource = new class( $this->maintenanceItems ) extends ActionsQueueGroupMaintenanceSource {

						private array $maintenanceItems;

						public function __construct( array $maintenanceItems ) {
							$this->maintenanceItems = $maintenanceItems;
						}

						public function itemsForBucket( array $bucketSource, string $bucketKey ) :array {
							return $this->maintenanceItems;
						}
					};
				}

				return $this->maintenanceSource;
			}

			public function getVulnerabilitiesPayloadCalls() :int {
				return $this->buildGroupScanSource()->getVulnerabilitiesPayloadCalls();
			}

			public function getPluginPaneCalls() :array {
				return $this->buildGroupScanSource()->getPluginPaneCalls();
			}

			public function getThemePaneCalls() :array {
				return $this->buildGroupScanSource()->getThemePaneCalls();
			}
		};
	}
}
