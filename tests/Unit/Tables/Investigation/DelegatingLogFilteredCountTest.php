<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Tables\Investigation;

use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\Investigation\BaseDelegatingLogData;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class DelegatingLogFilteredCountTest extends BaseUnitTest {

	public function test_subject_alone_needs_no_filtered_count() :void {
		$builder = $this->builder( [] );

		$this->assertNotEmpty( $builder->exposeBuildWheresFromSearchParams() );
		$this->assertFalse( $builder->exposeHasActiveFiltersForFilteredCount() );
	}

	public function test_search_wheres_need_a_filtered_count() :void {
		$this->assertTrue(
			$this->builder( [ '`log`.`created_at`>1000' ] )->exposeHasActiveFiltersForFilteredCount()
		);
	}

	public function test_empty_search_wheres_are_ignored() :void {
		$this->assertFalse( $this->builder( [ '', '' ] )->exposeHasActiveFiltersForFilteredCount() );
	}

	private function builder( array $searchWheres ) :object {
		$source = new class( $searchWheres ) {

			private array $wheres;

			public function __construct( array $wheres ) {
				$this->wheres = $wheres;
			}

			public function exportBuildWheresFromSearchParams() :array {
				return $this->wheres;
			}
		};

		$builder = new class( $source ) extends BaseDelegatingLogData {

			private object $source;

			public function __construct( object $source ) {
				$this->source = $source;
			}

			protected function getSource() {
				return $this->source;
			}

			public function exposeBuildWheresFromSearchParams() :array {
				return $this->buildWheresFromSearchParams();
			}

			public function exposeHasActiveFiltersForFilteredCount() :bool {
				return $this->hasActiveFiltersForFilteredCount();
			}
		};
		$builder->setSubject( 'user', 1 );
		return $builder;
	}
}
