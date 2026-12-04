<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Components\CompCons\SiteQuery;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildAttentionItems;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\ServicesState;
use FernleafSystems\Wordpress\Services\Core\Request;

class BuildAttentionItemsTest extends BaseUnitTest {

	private array $servicesSnapshot = [];

	protected function setUp() :void {
		parent::setUp();
		$this->servicesSnapshot = ServicesState::snapshot();
		ServicesState::installItems( [
			'service_request' => new class extends Request {
				public function ts( bool $update = true ) :int {
					return 1700000000;
				}
			},
		] );
	}

	protected function tearDown() :void {
		ServicesState::restore( $this->servicesSnapshot );
		parent::tearDown();
	}

	public function test_build_preserves_machine_contract_fields() :void {
		$query = ( new BuildAttentionItemsTestDouble(
			[],
			[
				[
					'key'                => 'system_ssl_certificate',
					'zone'               => 'maintenance',
					'source'             => 'maintenance',
					'label'              => 'SSL Certificate',
					'description'        => 'SSL certificate requires review.',
					'count'              => 1,
					'ignored_count'      => 2,
					'severity'           => 'warning',
					'href'               => 'https://example.com/ssl',
					'action'             => 'Review',
					'target'             => '_blank',
					'supports_sub_items' => false,
				],
			]
		) )->build();

		$this->assertSame( 1700000000, $query[ 'generated_at' ] );
		$this->assertSame( 'SSL Certificate', $query[ 'items' ][ 0 ][ 'label' ] );
		$this->assertSame( 'SSL certificate requires review.', $query[ 'items' ][ 0 ][ 'description' ] );
		$this->assertSame( 2, $query[ 'items' ][ 0 ][ 'ignored_count' ] );
		$this->assertSame( '_blank', $query[ 'items' ][ 0 ][ 'target' ] );
		$this->assertFalse( $query[ 'items' ][ 0 ][ 'supports_sub_items' ] );
	}

	public function test_empty_items_are_all_clear() :void {
		$query = ( new BuildAttentionItemsTestDouble( [], [] ) )->build();

		$this->assertSame( 0, $query[ 'summary' ][ 'total' ] );
		$this->assertSame( 'good', $query[ 'summary' ][ 'severity' ] );
		$this->assertTrue( $query[ 'summary' ][ 'is_all_clear' ] );
		$this->assertSame( 0, $query[ 'groups' ][ 'scans' ][ 'total' ] );
		$this->assertSame( 0, $query[ 'groups' ][ 'maintenance' ][ 'total' ] );
	}

	public function test_counts_split_critical_items_from_the_rest() :void {
		$this->assertSame(
			[ 'critical' => 5, 'todo' => 4 ],
			BuildAttentionItems::countsOf( [
				[ 'count' => 3, 'severity' => 'critical' ],
				[ 'count' => 2, 'severity' => 'critical' ],
				[ 'count' => 3, 'severity' => 'warning' ],
				[ 'count' => 1, 'severity' => 'good' ],
			] )
		);
		$this->assertSame( [ 'critical' => 0, 'todo' => 0 ], BuildAttentionItems::countsOf( [] ) );
	}

	public function test_items_are_sorted_by_severity_count_and_key_priority() :void {
		$query = ( new BuildAttentionItemsTestDouble(
			[
				[
					'key'                => 'plugin_files',
					'zone'               => 'scans',
					'source'             => 'scan',
					'label'              => 'Plugins',
					'description'        => 'Plugin files need review.',
					'count'              => 4,
					'ignored_count'      => 0,
					'severity'           => 'warning',
					'href'               => '/plugins',
					'action'             => 'Open',
					'target'             => '',
					'supports_sub_items' => false,
				],
				[
					'key'                => 'malware',
					'zone'               => 'scans',
					'source'             => 'scan',
					'label'              => 'Malware',
					'description'        => 'Malware found.',
					'count'              => 1,
					'ignored_count'      => 0,
					'severity'           => 'critical',
					'href'               => '/malware',
					'action'             => 'Open',
					'target'             => '',
					'supports_sub_items' => false,
				],
			],
			[
				[
					'key'                => 'default_admin_user',
					'zone'               => 'maintenance',
					'source'             => 'maintenance',
					'label'              => 'Default Admin User',
					'description'        => 'The default admin user should be renamed or removed.',
					'count'              => 1,
					'ignored_count'      => 0,
					'severity'           => 'warning',
					'href'               => '/users',
					'action'             => 'Manage Users',
					'target'             => '_blank',
					'supports_sub_items' => false,
				],
				[
					'key'                => 'wp_updates',
					'zone'               => 'maintenance',
					'source'             => 'maintenance',
					'label'              => 'WordPress Version',
					'description'        => 'Updates available.',
					'count'              => 1,
					'ignored_count'      => 0,
					'severity'           => 'warning',
					'href'               => '/updates',
					'action'             => 'Open',
					'target'             => '',
					'supports_sub_items' => false,
				],
			]
		) )->build();

		$this->assertSame( [ 'malware', 'plugin_files', 'default_admin_user', 'wp_updates' ], \array_column( $query[ 'items' ], 'key' ) );
		$this->assertSame( 'critical', $query[ 'summary' ][ 'severity' ] );
		$this->assertSame( 7, $query[ 'summary' ][ 'total' ] );
	}

	public function test_security_check_items_are_counted_with_scan_attention_items() :void {
		$query = ( new BuildAttentionItemsTestDouble(
			[],
			[],
			[
				[
					'key'                => 'hidden_plugins',
					'zone'               => 'scans',
					'source'             => 'security_check',
					'label'              => 'Cloaked Plugins',
					'description'        => 'Cloaked plugins need review.',
					'count'              => 2,
					'ignored_count'      => 0,
					'severity'           => 'critical',
					'href'               => '/cloaked-plugins',
					'action'             => 'Review',
					'target'             => '',
					'supports_sub_items' => false,
				],
			]
		) )->build();

		$scanItems = $query[ 'groups' ][ 'scans' ][ 'items' ];
		$this->assertSame( [ 'hidden_plugins' ], \array_column( $scanItems, 'key' ) );
		$this->assertSame( 'security_check', $scanItems[ 0 ][ 'source' ] );
		$this->assertSame( 2, $query[ 'groups' ][ 'scans' ][ 'total' ] );
		$this->assertSame( 2, $query[ 'summary' ][ 'total' ] );
		$this->assertSame( 'critical', $query[ 'summary' ][ 'severity' ] );
	}

	public function test_build_excludes_zero_count_scan_rows_from_attention_payload() :void {
		$query = ( new BuildAttentionItemsScanStateTestDouble(
			[
				'rows' => [
					[
						'key'      => 'plugin_files',
						'zone'     => 'scans',
						'label'    => 'Plugin Files',
						'text'     => 'Plugin files need review.',
						'count'    => 2,
						'severity' => 'warning',
						'href'     => '/plugins',
						'action'   => 'Open',
						'target'   => '',
					],
					[
						'key'      => 'file_locker',
						'zone'     => 'scans',
						'label'    => 'File Locker',
						'text'     => 'Locked files are healthy.',
						'count'    => 0,
						'severity' => 'good',
						'href'     => '/locker',
						'action'   => 'Review',
						'target'   => '',
					],
				],
			]
		) )->build();

		$this->assertSame( [ 'plugin_files' ], \array_column( $query[ 'items' ], 'key' ) );
		$this->assertSame( 2, $query[ 'summary' ][ 'total' ] );
		$this->assertFalse( $query[ 'summary' ][ 'is_all_clear' ] );
		$this->assertSame( 2, $query[ 'groups' ][ 'scans' ][ 'total' ] );
	}
}

class BuildAttentionItemsTestDouble extends BuildAttentionItems {

	private array $scanItems;
	private array $maintenanceItems;
	private array $securityCheckItems;

	public function __construct( array $scanItems, array $maintenanceItems, array $securityCheckItems = [] ) {
		$this->scanItems = $scanItems;
		$this->maintenanceItems = $maintenanceItems;
		$this->securityCheckItems = $securityCheckItems;
	}

	protected function isSiteQueryCurrent() :bool {
		return true;
	}

	protected function buildScanItems() :array {
		return $this->scanItems;
	}

	protected function buildSecurityCheckItems() :array {
		return $this->securityCheckItems;
	}

	protected function buildMaintenanceItems() :array {
		return $this->maintenanceItems;
	}
}

class BuildAttentionItemsScanStateTestDouble extends BuildAttentionItems {

	private array $scanState;

	public function __construct( array $scanState ) {
		$this->scanState = $scanState;
	}

	protected function isSiteQueryCurrent() :bool {
		return true;
	}

	protected function buildScanState() :array {
		return $this->scanState;
	}

	protected function buildSecurityCheckItems() :array {
		return [];
	}

	protected function buildMaintenanceItems() :array {
		return [];
	}
}
