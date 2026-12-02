<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Reporting;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\ScanResultVO;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\Data\BuildForScans;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\ReportVO;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\ResultItem;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\ServicesState;
use FernleafSystems\Wordpress\Services\Core\{
	Plugins,
	Themes
};

/**
 * Report rows count changed files as the Actions Queue does: each plugin or theme once, WordPress core once, and each
 * malware file. How many files changed is kept for each listed item.
 */
class BuildForScansFileCountsTest extends BaseUnitTest {

	private array $servicesSnapshot = [];

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
		Functions\when( '_n' )->alias(
			static fn( string $single, string $plural, int $count, ...$unused ) :string => $count === 1 ? $single : $plural
		);
		$this->servicesSnapshot = ServicesState::snapshot();
		ServicesState::installItems( [
			'service_wpplugins' => new class extends Plugins {
				public function getPluginAsVo( string $file, bool $reload = false ) :?\FernleafSystems\Wordpress\Services\Core\VOs\Assets\WpPluginVo {
					return null;
				}
			},
			'service_wpthemes'  => new class extends Themes {
				public function getThemeAsVo( string $stylesheet, bool $reload = false ) :?\FernleafSystems\Wordpress\Services\Core\VOs\Assets\WpThemeVo {
					return null;
				}
			},
		] );
	}

	protected function tearDown() :void {
		ServicesState::restore( $this->servicesSnapshot );
		parent::tearDown();
	}

	public function test_plugin_files_count_each_plugin_once_and_keep_its_file_count() :void {
		$row = $this->groupedEntry( [
			$this->item( 1, [ 'is_in_plugin' => true, 'ptg_slug' => 'plugin-a/a.php' ], false ),
			$this->item( 2, [ 'is_in_plugin' => true, 'ptg_slug' => 'plugin-a/a.php' ], true ),
			$this->item( 3, [ 'is_in_plugin' => true, 'ptg_slug' => 'plugin-b/b.php' ], false ),
			$this->item( 4, [ 'is_in_plugin' => true, 'ptg_slug' => 'plugin-c/c.php' ], false ),
			$this->item( 5, [ 'is_in_theme' => true, 'ptg_slug' => 'theme-a' ], true ),
		], 'is_in_plugin' );

		$this->assertSame( 3, $row[ 'count' ] );
		$this->assertSame( 3, $row[ 'items_total' ] );
		$this->assertSame( 1, $row[ 'new_count' ], 'Only plugin A has a new file.' );
		$this->assertSame( [ 2 ], $row[ 'notification_target_ids' ], 'Every new file is still marked as notified.' );
		$this->assertCount( 3, $row[ 'items' ] );
		$this->assertTrue( $row[ 'items' ][ 0 ][ 'is_new' ] );
		$this->assertStringContainsString( 'plugin-a/a.php', $row[ 'items' ][ 0 ][ 'label' ] );
		$this->assertStringContainsString( '2', $row[ 'items' ][ 0 ][ 'label' ] );
	}

	public function test_core_files_count_once_however_many_files_changed() :void {
		$items = [];
		for ( $id = 1; $id <= 40; $id++ ) {
			$items[] = $this->item( $id, [ 'is_in_core' => true ], $id === 7 );
		}

		$row = $this->groupedEntry( $items, 'is_in_core' );

		$this->assertSame( 1, $row[ 'count' ] );
		$this->assertSame( 1, $row[ 'new_count' ] );
		$this->assertCount( 1, $row[ 'items' ] );
		$this->assertStringContainsString( '40', $row[ 'items' ][ 0 ][ 'label' ] );
		$this->assertSame( [ 7 ], $row[ 'notification_target_ids' ] );
	}

	public function test_no_changed_files_counts_nothing() :void {
		$row = $this->groupedEntry( [
			$this->item( 1, [ 'is_mal' => true ], true ),
		], 'is_in_core' );

		$this->assertSame( 0, $row[ 'count' ] );
		$this->assertSame( 0, $row[ 'new_count' ] );
		$this->assertSame( [], $row[ 'items' ] );
	}

	private function groupedEntry( array $items, string $field ) :array {
		$builder = new BuildForScans( new ReportVO() );
		$method = new \ReflectionMethod( $builder, 'buildAfsGroupedEntry' );
		$method->setAccessible( true );
		return $method->invoke( $builder, $items, $field, 'Sentinel Name', true );
	}

	private function item( int $id, array $flags, bool $isNew ) :ResultItem {
		$item = new ResultItem();
		foreach ( [ 'is_in_core', 'is_in_plugin', 'is_in_theme', 'is_mal' ] as $flag ) {
			$item->{$flag} = $flags[ $flag ] ?? false;
		}
		$item->ptg_slug = $flags[ 'ptg_slug' ] ?? '';
		$item->path_fragment = 'file-'.$id.'.php';
		$item->VO = new ScanResultVO();
		$item->VO->resultitem_id = $id;
		$item->VO->notified_at = $isNew ? 0 : 100;
		return $item;
	}
}
