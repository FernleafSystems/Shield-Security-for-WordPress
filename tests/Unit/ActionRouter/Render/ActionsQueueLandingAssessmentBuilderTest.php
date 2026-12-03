<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ActionsQueueLandingAssessmentBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	UnitTestMaintenanceIssueStateProvider
};

class ActionsQueueLandingAssessmentBuilderTest extends BaseUnitTest {

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
	}

	public function test_build_groups_rows_by_zone() :void {
		$builder = new ActionsQueueLandingAssessmentBuilderTestDouble(
			[
				$this->scanRow( 'wp_files', 'clean' ),
			],
			[
				'wp_updates' => [
					'label'       => 'WordPress Version',
					'description' => 'There is an upgrade available for WordPress.',
					'severity'    => 'warning',
				],
			]
		);

		$rows = $builder->build();

		$this->assertSame( [ 'scans', 'maintenance' ], \array_keys( $rows ) );
		$this->assertSame( [ 'wp_files' ], \array_column( $rows[ 'scans' ], 'key' ) );
		$this->assertSame( [ 'wp_updates' ], \array_column( $rows[ 'maintenance' ], 'key' ) );
		$this->assertSame( 'critical', $rows[ 'scans' ][ 0 ][ 'drill_bucket' ] ?? '' );
		$this->assertSame( 'review', $rows[ 'maintenance' ][ 0 ][ 'drill_bucket' ] ?? '' );
		$this->assertSame( 'good', $rows[ 'scans' ][ 0 ][ 'status' ] ?? '' );
		$this->assertSame( 'warning', $rows[ 'maintenance' ][ 0 ][ 'status' ] ?? '' );
		$this->assertSame( 'bi bi-wordpress', $rows[ 'scans' ][ 0 ][ 'item_icon_class' ] ?? '' );
		$this->assertSame( 'bi bi-wordpress', $rows[ 'maintenance' ][ 0 ][ 'item_icon_class' ] ?? '' );
		$this->assertNotEmpty( $rows[ 'scans' ][ 0 ][ 'status_label' ] ?? '' );
		$this->assertNotEmpty( $rows[ 'scans' ][ 0 ][ 'status_icon_class' ] ?? '' );
		$this->assertNotEmpty( $rows[ 'maintenance' ][ 0 ][ 'status_label' ] ?? '' );
		$this->assertNotEmpty( $rows[ 'maintenance' ][ 0 ][ 'status_icon_class' ] ?? '' );
	}

	/**
	 * Each kind of scan is a row with its state from the scan state: clean and waiting pass, and a kind that needs
	 * attention keeps its severity. A kind with no row isn't scanned.
	 */
	public function test_scan_rows_are_the_scan_states_kinds() :void {
		$builder = new ActionsQueueLandingAssessmentBuilderTestDouble( [
			$this->scanRow( 'plugin_files', 'clean', 'text-sentinel' ),
			$this->scanRow( 'theme_files', 'needs_attention' ),
			$this->scanRow( 'file_locker', 'waiting' ),
			$this->scanRow( 'file_locker_unlocked', 'needs_attention', '', 'warning' ),
		] );

		$rows = $builder->build()[ 'scans' ];

		$this->assertSame( [ 'plugin_files', 'theme_files', 'file_locker', 'file_locker_unlocked' ], \array_column( $rows, 'key' ) );
		$this->assertSame( [ 'good', 'critical', 'good', 'warning' ], \array_column( $rows, 'status' ) );
		$this->assertSame( [ false, false, true, false ], \array_column( $rows, 'is_waiting' ) );
		$this->assertSame( [ false, false, false, false ], \array_column( $rows, 'is_ignored' ) );
		$this->assertSame( 'text-sentinel', $rows[ 0 ][ 'description' ] );
	}

	public function test_build_marks_fully_ignored_maintenance_items_as_ignored_and_no_others() :void {
		$builder = new ActionsQueueLandingAssessmentBuilderTestDouble(
			[],
			[
				'system_php_version'  => [
					'label'         => 'PHP Version',
					'description'   => 'This to-do is currently ignored.',
					'severity'      => 'good',
					'ignored_count' => 1,
				],
				// Some ignored, some still to do: it needs attention, so it isn't an ignored to-do.
				'wp_plugins_inactive' => [
					'label'         => 'Inactive Plugins',
					'severity'      => 'warning',
					'count'         => 2,
					'ignored_count' => 1,
				],
				'system_lib_openssl'  => [
					'label'    => 'OpenSSL',
					'severity' => 'good',
				],
			]
		);

		$rows = $builder->build();

		$this->assertSame( [ 'scans', 'maintenance' ], \array_keys( $rows ) );
		$this->assertSame( 'system_php_version', $rows[ 'maintenance' ][ 0 ][ 'key' ] ?? '' );
		$this->assertSame( 'review', $rows[ 'maintenance' ][ 0 ][ 'drill_bucket' ] ?? '' );
		$this->assertSame( 'good', $rows[ 'maintenance' ][ 0 ][ 'status' ] ?? '' );
		$this->assertArrayNotHasKey( 'count', $rows[ 'maintenance' ][ 0 ] );
		$this->assertArrayNotHasKey( 'ignored_count', $rows[ 'maintenance' ][ 0 ] );
		$this->assertSame( [ true, false, false ], \array_column( $rows[ 'maintenance' ], 'is_ignored' ) );
	}

	public function test_build_appends_security_check_rows_to_scan_assessment() :void {
		$builder = new ActionsQueueLandingAssessmentBuilderTestDouble(
			[ $this->scanRow( 'malware', 'clean' ) ],
			[],
			[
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
			]
		);

		$scanRows = $builder->build()[ 'scans' ];

		$this->assertSame( [ 'malware', 'hidden_plugins' ], \array_column( $scanRows, 'key' ) );
		$this->assertSame( 'critical', $scanRows[ 1 ][ 'drill_bucket' ] );
		$this->assertSame( 'good', $scanRows[ 1 ][ 'status' ] );
	}

	private function scanRow( string $key, string $state, string $text = '', string $severity = '' ) :array {
		return [
			'key'      => $key,
			'zone'     => 'scans',
			'label'    => $key,
			'text'     => $text,
			'count'    => $state === 'needs_attention' ? 1 : 0,
			'severity' => $severity !== '' ? $severity : ( $state === 'needs_attention' ? 'critical' : 'good' ),
			'state'    => $state,
			'href'     => '',
			'action'   => '',
			'target'   => '',
		];
	}
}

class ActionsQueueLandingAssessmentBuilderTestDouble extends ActionsQueueLandingAssessmentBuilder {

	private array $scanRows;
	private array $maintenanceStates;
	private array $securityCheckRows;

	public function __construct( array $scanRows, array $maintenanceStates = [], array $securityCheckRows = [] ) {
		$this->scanRows = $scanRows;
		$this->maintenanceStates = $maintenanceStates;
		$this->securityCheckRows = $securityCheckRows;
	}

	protected function buildScanState() :array {
		return [ 'rows' => $this->scanRows ];
	}

	protected function buildSecurityCheckRows() :array {
		return $this->securityCheckRows;
	}

	protected function buildMaintenanceStates() :array {
		return ( new UnitTestMaintenanceIssueStateProvider(
			\array_map(
				static fn( array $state, string $key ) :array => \array_merge(
					[
						'key'                 => $key,
						'label'               => '',
						'description'         => '',
						'count'               => 0,
						'ignored_count'       => 0,
						'drill_bucket'        => 'review',
						'severity'            => 'good',
						'href'                => '',
						'action'              => '',
						'target'              => '',
						'supports_sub_items'  => false,
						'active_identifiers'  => [],
						'ignored_identifiers' => [],
					],
					$state,
					[
						'key' => $key,
					]
				),
				$this->maintenanceStates,
				\array_keys( $this->maintenanceStates )
			)
		) )->buildStates();
	}
}
