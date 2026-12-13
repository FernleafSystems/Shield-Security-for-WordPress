<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Components\CompCons\SiteQuery;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\ScanResultVO;
use FernleafSystems\Wordpress\Plugin\Shield\Scans;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildScanFindings;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\ServicesState;
use FernleafSystems\Wordpress\Services\Core\Request;

class BuildScanFindingsTest extends BaseUnitTest {

	private array $servicesSnapshot = [];

	private BuildScanFindingsTestDouble $builder;

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		$this->servicesSnapshot = ServicesState::snapshot();
		ServicesState::installItems( [
			'service_request' => new class extends Request {
				public function ts( bool $update = true ) :int {
					return 1700000000;
				}
			},
		] );
		$this->builder = new BuildScanFindingsTestDouble();
	}

	protected function tearDown() :void {
		ServicesState::restore( $this->servicesSnapshot );
		parent::tearDown();
	}

	public function test_build_filters_items_and_defaults_to_all_scan_slugs() :void {
		$query = $this->builder->build( [], [ 'is_vulnerable' ] );

		$this->assertSame( 1700000000, $query[ 'generated_at' ] );
		$this->assertTrue( $query[ 'is_available' ] );
		$this->assertSame( '', $query[ 'message' ] );
		$this->assertSame( [ 'afs', 'wpv' ], $query[ 'filters' ][ 'scan_slugs' ] );
		$this->assertSame( [ 'is_vulnerable' ], $query[ 'filters' ][ 'states' ] );

		$this->assertSame( 0, $query[ 'results' ][ 'afs' ][ 'total' ] );
		$this->assertSame( [], $query[ 'results' ][ 'afs' ][ 'items' ] );
		$this->assertSame( 1, $query[ 'results' ][ 'wpv' ][ 'total' ] );
		$this->assertSame( [
			'item_id'            => 'plugin-one',
			'states'             => [ 'is_vulnerable' ],
			'is_ignored'         => false,
			'is_predicted_clean' => false,
		], $query[ 'results' ][ 'wpv' ][ 'items' ][ 0 ] );
		$this->assertSame( [
			'afs' => [ 'is_vulnerable' ],
			'wpv' => [ 'is_vulnerable' ],
		], $this->builder->statesRequestedByScanSlug );
	}

	public function test_build_limits_file_findings_to_public_fields() :void {
		$query = $this->builder->build( [ 'afs' ], [ 'is_checksumfail' ] );

		$this->assertSame( [
			'item_id'            => 'wp-admin/admin.php',
			'states'             => [ 'is_checksumfail' ],
			'is_ignored'         => false,
			'is_predicted_clean' => false,
			'scope'              => 'core',
		], $query[ 'results' ][ 'afs' ][ 'items' ][ 0 ] );
	}

	public function test_build_rejects_invalid_supplied_scan_slugs() :void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid scan slugs provided.' );

		$this->builder->build( [ 'bad-scan' ], [] );
	}

	public function test_build_rejects_invalid_supplied_states() :void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Invalid scan item states provided.' );

		$this->builder->build( [ 'wpv' ], [ 'bad-state' ] );
	}
}

class BuildScanFindingsTestDouble extends BuildScanFindings {

	public array $statesRequestedByScanSlug = [];

	protected function getScanSlugs() :array {
		return [ 'afs', 'wpv' ];
	}

	protected function getScanItems( string $scanSlug, array $statesToInclude = [] ) :array {
		$this->statesRequestedByScanSlug[ $scanSlug ] = $statesToInclude;
		if ( $scanSlug === 'afs' ) {
			$file = new Scans\Afs\ResultItem();
			$file->VO = new ScanResultVO();
			$file->VO->item_id = 'wp-admin/admin.php';
			$file->VO->asset_type = 'core';
			$file->is_checksumfail = true;
			return [ $file ];
		}

		$plugin = new Scans\Wpv\ResultItem();
		$plugin->VO = new ScanResultVO();
		$plugin->VO->item_id = 'plugin-one';
		$plugin->is_vulnerable = true;
		return [ $plugin ];
	}
}
