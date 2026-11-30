<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas\MaintenanceItemDetails;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ActionsQueueBucketsBuilder,
	ScansResultsRailTabAvailability
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	ServicesState,
	UnitTestGeneral,
	UnitTestRequest,
	UnitTestUsers
};

class ActionsQueueBucketsBuilderTest extends BaseUnitTest {

	private array $servicesSnapshot = [];

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
		Functions\when( '_n' )->alias(
			static fn( string $single, string $plural, int $count, ...$unused ) :string => $count === 1 ? $single : $plural
		);
		// A passing to-do's row carries the request for its drawer, which is built as any request to the plugin is.
		if ( !\defined( 'HOUR_IN_SECONDS' ) ) {
			\define( 'HOUR_IN_SECONDS', 3600 );
		}
		Functions\when( 'wp_create_nonce' )->alias( static fn( string $action ) :string => 'nonce-'.$action );
		Functions\when( 'wp_hash' )->alias(
			static fn( string $data, string $scheme = 'auth' ) :string => 'hash-'.$scheme.'-'.$data
		);
		Functions\when( 'get_rest_url' )->alias(
			static fn( $blog = null, string $path = '' ) :string => '/wp-json/'.\ltrim( $path, '/' )
		);
		Functions\when( 'rawurlencode_deep' )->alias(
			static fn( $value ) => \is_array( $value ) ? \array_map( 'rawurlencode', $value ) : \rawurlencode( (string)$value )
		);
		Functions\when( 'add_query_arg' )->alias(
			static fn( array $params, string $url ) :string => $url.'?'.\http_build_query( $params )
		);
		$this->servicesSnapshot = ServicesState::snapshot();
		ServicesState::mergeItems( [
			'service_wpgeneral' => new UnitTestGeneral(),
			'service_request'   => new UnitTestRequest(),
			'service_wpusers'   => new UnitTestUsers( 0 ),
		] );
	}

	protected function tearDown() :void {
		ServicesState::restore( $this->servicesSnapshot );
		parent::tearDown();
	}

	public function test_build_returns_only_critical_and_review_buckets() :void {
		$builder = $this->newBuilder();

		$buckets = $builder->build(
			[
				'items' => [
					[
						'key' => 'malware',
						'label' => 'Malware',
						'count' => 2,
						'severity' => 'critical',
					],
					[
						'key' => 'vulnerable_assets',
						'label' => 'Vulnerabilities',
						'count' => 1,
						'severity' => 'warning',
					],
					[
						'key' => 'wp_updates',
						'label' => 'WordPress Version',
						'count' => 1,
						'severity' => 'warning',
					],
				],
			],
			[
				'scans' => [],
				'maintenance' => [
					[
						'key' => 'system_php_version',
						'label' => 'PHP Version',
						'description' => 'Healthy',
						'drill_bucket' => 'review',
						'item_icon_class' => 'bi bi-code-slash',
						'status' => 'good',
						'status_label' => 'Good',
						'status_icon_class' => 'bi bi-check-circle-fill',
						'is_ignored' => false,
					],
					[
						'key' => 'system_lib_openssl',
						'label' => 'OpenSSL',
						'description' => 'Informational',
						'drill_bucket' => 'review',
						'item_icon_class' => 'bi bi-key-fill',
						'status' => 'neutral',
						'status_label' => 'Neutral',
						'status_icon_class' => 'bi bi-info-circle-fill',
						'is_ignored' => false,
					],
				],
			]
		);
		$bucketsByKey = [];
		foreach ( $buckets as $bucket ) {
			$bucketsByKey[ $bucket[ 'key' ] ] = $bucket;
		}

		$this->assertCount( 2, $buckets );
		$this->assertSame( [ 'critical', 'review' ], \array_keys( $bucketsByKey ) );
		$this->assertSame( 'critical', $bucketsByKey[ 'critical' ][ 'status' ] );
		$this->assertTrue( (bool)( $bucketsByKey[ 'critical' ][ 'is_interactive' ] ?? false ) );
		$this->assertSame( 2, $bucketsByKey[ 'critical' ][ 'item_count' ] );
		$this->assertSame( 2, $bucketsByKey[ 'critical' ][ 'display_count' ] );
		$this->assertNotSame( '', (string)( $bucketsByKey[ 'critical' ][ 'summary_text' ] ?? '' ) );
		$this->assertArrayNotHasKey( 'preview_text', $bucketsByKey[ 'critical' ] );
		$this->assertNotSame( '', (string)( $bucketsByKey[ 'critical' ][ 'selection' ][ 'header' ][ 'summary' ] ?? '' ) );
		$this->assertSame( 'critical', $bucketsByKey[ 'critical' ][ 'selection' ][ 'key' ] );
		$criticalSelectionForJson = $bucketsByKey[ 'critical' ][ 'selection' ];
		unset( $criticalSelectionForJson[ 'selection_json' ] );
		$this->assertSame(
			$criticalSelectionForJson,
			\json_decode( $bucketsByKey[ 'critical' ][ 'selection' ][ 'selection_json' ], true )
		);

		$this->assertSame( 'warning', $bucketsByKey[ 'review' ][ 'status' ] );
		$this->assertTrue( (bool)( $bucketsByKey[ 'review' ][ 'is_interactive' ] ?? false ) );
		$this->assertSame( 2, $bucketsByKey[ 'review' ][ 'item_count' ] );
		$this->assertSame( 2, $bucketsByKey[ 'review' ][ 'display_count' ] );
		$this->assertNotSame( '', (string)( $bucketsByKey[ 'review' ][ 'summary_text' ] ?? '' ) );
		$this->assertArrayNotHasKey( 'preview_text', $bucketsByKey[ 'review' ] );
		$this->assertNotSame( '', (string)( $bucketsByKey[ 'review' ][ 'selection' ][ 'header' ][ 'summary' ] ?? '' ) );
		$this->assertSame( 'review', $bucketsByKey[ 'review' ][ 'selection' ][ 'key' ] );
	}

	public function test_build_keeps_healthy_only_bucket_interactive_and_good() :void {
		$builder = $this->newBuilder();

		$buckets = $builder->build(
			[
				'items' => [],
			],
			[
				'scans' => [
					[
						'key' => 'vulnerable_assets',
						'label' => 'Known Vulnerabilities',
						'description' => 'Previous scans did not detect any vulnerable assets.',
						'drill_bucket' => 'critical',
						'item_icon_class' => 'bi bi-shield-exclamation',
						'status' => 'good',
						'status_label' => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored' => false,
					],
				],
				'maintenance' => [
					[
						'key' => 'system_php_version',
						'label' => 'PHP Version',
						'description' => 'Healthy.',
						'drill_bucket' => 'review',
						'item_icon_class' => 'bi bi-code-slash',
						'status' => 'good',
						'status_label' => 'Good',
						'status_icon_class' => 'bi bi-check-circle-fill',
						'is_ignored' => false,
					],
				],
			]
		);
		$bucketsByKey = [];
		foreach ( $buckets as $bucket ) {
			$bucketsByKey[ $bucket[ 'key' ] ] = $bucket;
		}

		$this->assertSame( 'good', $bucketsByKey[ 'critical' ][ 'status' ] );
		$this->assertSame( 0, $bucketsByKey[ 'critical' ][ 'item_count' ] );
		$this->assertTrue( (bool)( $bucketsByKey[ 'critical' ][ 'is_interactive' ] ?? false ) );
		$this->assertNotSame( '', (string)( $bucketsByKey[ 'critical' ][ 'summary_text' ] ?? '' ) );
		$this->assertSame(
			$bucketsByKey[ 'critical' ][ 'summary_text' ],
			$bucketsByKey[ 'critical' ][ 'selection' ][ 'header' ][ 'summary' ] ?? ''
		);
		$this->assertSame( 'good', $bucketsByKey[ 'critical' ][ 'selection' ][ 'header' ][ 'badge_status' ] ?? '' );
		$this->assertSame( 'good', $bucketsByKey[ 'review' ][ 'status' ] );
		$this->assertTrue( (bool)( $bucketsByKey[ 'review' ][ 'is_interactive' ] ?? false ) );
	}

	public function test_build_prefers_good_bucket_state_over_disabled_lane_copy_when_healthy_rows_exist() :void {
		$builder = $this->newBuilder( [
			'plugins' => [
				'is_available'     => false,
				'disabled_reason'  => 'upgrade_required',
				'disabled_message' => 'Plugin file scanning requires an upgrade.',
			],
			'malware' => [
				'is_available'     => false,
				'disabled_reason'  => 'upgrade_required',
				'disabled_message' => 'Malware scanning requires an upgrade.',
			],
		] );

		$buckets = $builder->build(
			[
				'items' => [],
			],
			[
				'scans' => [
					[
						'key' => 'wp_files',
						'label' => 'WordPress Files',
						'description' => 'WordPress core files are healthy.',
						'drill_bucket' => 'critical',
						'item_icon_class' => 'bi bi-wordpress',
						'status' => 'good',
						'status_label' => 'Good',
						'status_icon_class' => 'bi bi-patch-check-fill',
						'is_ignored' => false,
					],
				],
				'maintenance' => [],
			]
		);
		$bucketsByKey = [];
		foreach ( $buckets as $bucket ) {
			$bucketsByKey[ $bucket[ 'key' ] ] = $bucket;
		}

		$this->assertSame( 'good', $bucketsByKey[ 'critical' ][ 'status' ] );
		$this->assertSame( 0, $bucketsByKey[ 'critical' ][ 'display_count' ] );
		$this->assertNotSame( '', (string)( $bucketsByKey[ 'critical' ][ 'summary_text' ] ?? '' ) );
		$this->assertSame(
			$bucketsByKey[ 'critical' ][ 'summary_text' ],
			$bucketsByKey[ 'critical' ][ 'selection' ][ 'header' ][ 'summary' ] ?? ''
		);
		$this->assertSame( 'good', $bucketsByKey[ 'critical' ][ 'selection' ][ 'header' ][ 'badge_status' ] ?? '' );
	}

	public function test_build_healthy_rows_collects_only_good_assessment_rows_that_are_not_ignored() :void {
		$builder = $this->newBuilder();

		$healthyRows = $builder->buildHealthyRows(
			[
				'scans' => [
					[
						'key' => 'malware',
						'label' => 'Malware Scan',
						'description' => 'No malware found.',
						'drill_bucket' => 'critical',
						'item_icon_class' => 'bi bi-bug-fill',
						'status' => 'good',
						'status_label' => 'Good',
						'status_icon_class' => 'bi bi-shield-check',
						'is_ignored' => false,
					],
					[
						'key' => 'themes',
						'label' => 'Themes',
						'description' => 'Needs review.',
						'drill_bucket' => 'critical',
						'item_icon_class' => 'bi bi-palette-fill',
						'status' => 'warning',
						'status_label' => 'Warning',
						'status_icon_class' => 'bi bi-exclamation-circle-fill',
						'is_ignored' => false,
					],
				],
				'maintenance' => [
					[
						'key' => 'system_php_version',
						'label' => 'PHP Version',
						'description' => 'Healthy.',
						'drill_bucket' => 'review',
						'item_icon_class' => 'bi bi-code-slash',
						'status' => 'good',
						'status_label' => 'Good',
						'status_icon_class' => 'bi bi-check-circle-fill',
						'is_ignored' => false,
					],
					[
						'key' => 'system_ssl_certificate',
						'label' => 'SSL Certificate',
						'description' => 'Informational.',
						'drill_bucket' => 'review',
						'item_icon_class' => 'bi bi-shield-lock-fill',
						'status' => 'neutral',
						'status_label' => 'Neutral',
						'status_icon_class' => 'bi bi-info-circle-fill',
						'is_ignored' => false,
					],
					// Ignored, so it no longer needs attention, but nothing about it passes.
					[
						'key' => 'wp_db_password',
						'label' => 'Database Password',
						'description' => 'Ignored.',
						'drill_bucket' => 'review',
						'item_icon_class' => 'bi bi-key-fill',
						'status' => 'good',
						'status_label' => 'Good',
						'status_icon_class' => 'bi bi-check-circle-fill',
						'is_ignored' => true,
					],
				],
			]
		);

		// A passing to-do opens its drawer from its row; a passing scan has none.
		$drawerRequest = \json_decode( $healthyRows[ 1 ][ 'drawer_json' ] ?? '', true );
		$this->assertSame( MaintenanceItemDetails::SLUG, $drawerRequest[ 'render_slug' ] ?? null );
		$this->assertSame( 'system_php_version', $drawerRequest[ 'maintenance_key' ] ?? null );
		$healthyRows[ 1 ][ 'drawer_json' ] = 'the-drawer-request';
		// The drawer is also opened by a button of its own, so a row with a drawer names that button.
		$this->assertNotSame( '', $healthyRows[ 1 ][ 'drawer_label' ] );
		$healthyRows[ 1 ][ 'drawer_label' ] = 'the-drawer-label';

		$this->assertSame(
			[
				[
					'icon_class'  => 'bi bi-bug-fill',
					'title'       => 'Malware Scan',
					'inline_meta' => '',
					'summary'     => 'No malware found.',
					'badge_label' => '',
					'is_ignored'  => false,
					'actions'     => [],
					'drawer_json' => '',
					'drawer_label' => '',
					'group_key'   => 'malware',
					'zone'        => 'scans',
				],
				[
					'icon_class'  => 'bi bi-code-slash',
					'title'       => 'PHP Version',
					'inline_meta' => '',
					'summary'     => 'Healthy.',
					'badge_label' => '',
					'is_ignored'  => false,
					'actions'     => [],
					'drawer_json' => 'the-drawer-request',
					'drawer_label' => 'the-drawer-label',
					'group_key'   => 'system_php_version',
					'zone'        => 'maintenance',
				],
			],
			$healthyRows
		);
	}

	public function test_classify_skips_attention_items_without_supported_bucket_sources() :void {
		$builder = $this->newBuilder();

		$classified = $builder->classify(
			[
				'items' => [
					[
						'key' => 'plugin_files',
						'label' => 'Plugin Files',
						'count' => 3,
						'severity' => 'warning',
					],
					[
						'key' => 'wp_updates',
						'label' => 'WordPress Version',
						'count' => 8,
						'severity' => 'good',
					],
				],
			]
		);

		$this->assertSame( [ 'critical', 'review' ], \array_keys( $classified ) );
		$this->assertSame( 3, $classified[ 'review' ][ 'item_count' ] );
		$this->assertSame( 0, $classified[ 'critical' ][ 'item_count' ] );
	}

	public function test_classify_routes_unsupported_scan_items_to_review_bucket() :void {
		$classified = $this->newBuilder()->classify(
			[
				'items' => [
					[
						'key'      => 'custom_scan_summary',
						'label'    => 'custom scan summary',
						'count'    => 2,
						'severity' => 'warning',
					],
					[
						'key'      => 'custom_scan_summary_two',
						'label'    => 'custom scan summary two',
						'count'    => 3,
						'severity' => 'warning',
					],
				],
			]
		);

		$this->assertSame( 0, $classified[ 'critical' ][ 'item_count' ] );
		$this->assertSame( 5, $classified[ 'review' ][ 'item_count' ] );
		$this->assertCount( 2, $classified[ 'review' ][ 'attention_items' ] );
	}

	public function test_classify_lists_file_locker_as_switched_off_only_when_an_upgrade_is_needed() :void {
		$switchedOff = $this->newBuilder( [
			'file_locker' => [ 'is_available' => false, 'disabled_reason' => 'not_enabled' ],
		] )->classify( [ 'items' => [ $this->unlockedFilesItem( 2 ) ] ] );
		$upgrade = $this->newBuilder( [
			'file_locker' => [ 'is_available' => false, 'disabled_reason' => 'upgrade_required' ],
		] )->classify( [ 'items' => [] ] );

		$this->assertArrayNotHasKey( 'file_locker', $switchedOff[ 'critical' ][ 'disabled_groups' ] );
		$this->assertSame( 0, $switchedOff[ 'critical' ][ 'disabled_item_count' ] );
		$this->assertSame( 2, $switchedOff[ 'review' ][ 'item_count' ] );
		$this->assertArrayHasKey( 'file_locker', $upgrade[ 'critical' ][ 'disabled_groups' ] );
	}

	public function test_review_lane_needs_attention_while_critical_files_are_unlocked_beside_healthy_rows() :void {
		$healthyReviewRow = [
			'key'               => 'system_php_version',
			'label'             => 'PHP Version',
			'description'       => 'Healthy.',
			'drill_bucket'      => 'review',
			'item_icon_class'   => 'bi bi-code-slash',
			'status'            => 'good',
			'status_label'      => 'Good',
			'status_icon_class' => 'bi bi-check-circle-fill',
			'is_ignored'        => false,
		];
		$assessmentRows = [ 'scans' => [], 'maintenance' => [ $healthyReviewRow ] ];

		$withoutUnlocked = $this->reviewBucket( $this->newBuilder()->build( [ 'items' => [] ], $assessmentRows ) );
		$withUnlocked = $this->reviewBucket(
			$this->newBuilder()->build( [ 'items' => [ $this->unlockedFilesItem( 3 ) ] ], $assessmentRows )
		);

		$this->assertSame( 'good', $withoutUnlocked[ 'status' ] );
		$this->assertSame( 0, $withoutUnlocked[ 'display_count' ] );

		// The lane counts the files left unlocked, as the site's attention count does.
		$this->assertSame( 'warning', $withUnlocked[ 'status' ] );
		$this->assertSame( 3, $withUnlocked[ 'display_count' ] );
		$this->assertNotSame( $withoutUnlocked[ 'summary_text' ], $withUnlocked[ 'summary_text' ] );
	}

	private function reviewBucket( array $buckets ) :array {
		foreach ( $buckets as $bucket ) {
			if ( $bucket[ 'key' ] === 'review' ) {
				return $bucket;
			}
		}
		$this->fail( 'The review bucket is missing.' );
	}

	private function unlockedFilesItem( int $count ) :array {
		return [
			'key'      => 'file_locker_unlocked',
			'label'    => 'File Locker',
			'count'    => $count,
			'severity' => 'warning',
		];
	}

	private function newBuilder( array $availability = [] ) :ActionsQueueBucketsBuilder {
		return new ActionsQueueBucketsBuilder(
			new class( $availability ) extends ScansResultsRailTabAvailability {
				private array $availability;

				public function __construct( array $availability ) {
					$this->availability = $availability;
				}

				public function build( string $tabKey ) :array {
					return \array_merge( [
						'is_available'          => true,
						'show_in_actions_queue' => true,
						'show_in_fix_now'       => true,
						'disabled_reason'       => '',
						'disabled_message'      => '',
						'disabled_status'       => '',
						'disabled_actions'      => [],
					], $this->availability[ $tabKey ] ?? [] );
				}
			}
		);
	}
}
