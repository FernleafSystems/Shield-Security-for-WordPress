<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Components\CompCons\Firewall\Rules\Admin;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\{
	PageData,
	PlaceState
};
use PHPUnit\Framework\TestCase;

/**
 * What a blocked place shows in place of its Fix button: allowed, or its rule set to Log or Off.
 */
class PlaceStateTest extends TestCase {

	public function test_a_place_with_no_choices_is_open() :void {
		$this->assertSame( '', $this->state( [], [] ) );
	}

	public function test_a_parameter_allow_covers_its_parameter_only() :void {
		$allows = $this->allows( [ 'rule' => 101, 'path' => '/a', 'param' => 'p' ] );
		$this->assertSame( PlaceState::ALLOWED, $this->state( $allows, [] ) );
		$this->assertSame( '', PlaceState::of( 101, '/a', 'q', $allows, [] )[ 'state' ] );
		$this->assertSame( '', PlaceState::of( 101, '/b', 'p', $allows, [] )[ 'state' ] );
		$this->assertSame( '', PlaceState::of( 102, '/a', 'p', $allows, [] )[ 'state' ] );
	}

	public function test_a_page_allow_covers_every_parameter_on_the_page() :void {
		$allows = $this->allows( [ 'rule' => 101, 'path' => '/a', 'page' => true ] );
		$this->assertSame( PlaceState::ALLOWED, PlaceState::of( 101, '/a', 'anything', $allows, [] )[ 'state' ] );
		$this->assertSame( PlaceState::ALLOWED, PlaceState::of( 101, '/a', '', $allows, [] )[ 'state' ] );
	}

	public function test_a_legacy_allow_is_not_a_fix_for_one_place() :void {
		$this->assertSame( '', $this->state( $this->allows( [ 'rule' => 0, 'path' => '/a', 'param' => 'p', 'legacy' => true ] ), [] ) );
	}

	public function test_log_or_off_from_the_rules_own_choice() :void {
		$this->assertSame( PlaceState::LOG, $this->state( [], [ '101' => 'log' ] ) );
		$this->assertSame( PlaceState::OFF, $this->state( [], [ '101' => 'off' ] ) );
		$this->assertSame( '', $this->state( [], [ '101' => 'offense' ] ) );
		$this->assertSame( '', $this->state( [], [ '102' => 'off' ] ) );
	}

	/**
	 * As PageData gives them.
	 */
	private function allows( array ...$stored ) :array {
		return \array_map( [ PageData::class, 'allow' ], $stored );
	}

	private function state( array $allows, array $overrides ) :string {
		return PlaceState::of( 101, '/a', 'p', $allows, $overrides )[ 'state' ];
	}
}
