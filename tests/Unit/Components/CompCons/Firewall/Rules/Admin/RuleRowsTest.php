<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Components\CompCons\Firewall\Rules\Admin;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\RuleRows;
use PHPUnit\Framework\TestCase;

/**
 * The Rules tab's rows: the action each rule takes after the site's own choice, what's in force when the firewall
 * rules are off or paused, Pro gating, and the order by hits.
 */
class RuleRowsTest extends TestCase {

	public function test_a_rule_without_choices_takes_its_default() :void {
		$row = $this->row( 101 );
		$this->assertSame( 'block', $row[ 'action' ] );
		$this->assertSame( 'block', $row[ 'in_force' ] );
	}

	public function test_a_rules_own_choice_replaces_its_default() :void {
		$rows = $this->rows( [ '101' => 'log' ] );
		$this->assertSame( 'log', $rows[ 101 ][ 'action' ] );
		$this->assertSame( 'offense', $rows[ 102 ][ 'action' ], 'Other rules keep their defaults.' );
	}

	public function test_an_unknown_action_falls_back_to_the_default() :void {
		$this->assertSame( 'offense', $this->rows( [ '102' => 'explode' ] )[ 102 ][ 'action' ] );
	}

	public function test_pro_rules_are_off_and_locked_without_pro() :void {
		$free = $this->rows( [ '301' => 'block' ], false );
		$this->assertSame( 'off', $free[ 301 ][ 'action' ] );
		$this->assertTrue( $free[ 301 ][ 'pro_locked' ] );

		$pro = $this->rows( [ '301' => 'log' ], true );
		$this->assertSame( 'log', $pro[ 301 ][ 'action' ] );
		$this->assertFalse( $pro[ 301 ][ 'pro_locked' ] );
	}

	public function test_with_the_rules_switched_off_nothing_is_in_force() :void {
		foreach ( $this->rows( [ '201' => 'log' ], true, false ) as $row ) {
			$this->assertSame( RuleRows::IN_FORCE_DISABLED, $row[ 'in_force' ] );
		}
	}

	public function test_the_kill_switch_pauses_block_and_offense_only() :void {
		$rows = $this->rows( [ '201' => 'log', '202' => 'off' ], true, true, true );
		$this->assertSame( RuleRows::IN_FORCE_PAUSED, $rows[ 101 ][ 'in_force' ] );
		$this->assertSame( RuleRows::IN_FORCE_PAUSED, $rows[ 102 ][ 'in_force' ] );
		$this->assertSame( 'log', $rows[ 201 ][ 'in_force' ] );
		$this->assertSame( 'off', $rows[ 202 ][ 'in_force' ] );
		$this->assertSame( 'block', $rows[ 101 ][ 'action' ], 'The chosen action stays as chosen.' );
	}

	public function test_rows_sort_by_hits_then_keep_the_set_order() :void {
		$hits = [
			202 => [ 'hits' => 3, 'split' => [ 'block' => 3 ], 'last_at' => 50 ],
			102 => [ 'hits' => 9, 'split' => [ 'offense' => 9 ], 'last_at' => 70 ],
		];
		$rows = RuleRows::build( $this->rules(), [], true, true, false, $hits );
		$this->assertSame( [ 102, 202, 101, 201, 301 ], \array_column( $rows, 'id' ) );
		$this->assertSame( 9, $rows[ 0 ][ 'hits' ] );
		$this->assertSame( [ 'offense' => 9 ], $rows[ 0 ][ 'split' ] );
		$this->assertSame( 70, $rows[ 0 ][ 'last_at' ] );
		$this->assertSame( 0, $rows[ 2 ][ 'hits' ] );
	}

	private function row( int $id ) :array {
		return $this->rows()[ $id ];
	}

	/**
	 * @return array<int, array> keyed by rule ID
	 */
	private function rows( array $overrides = [], bool $hasPro = true, bool $enabled = true, bool $killSwitch = false ) :array {
		$rows = RuleRows::build( $this->rules(), $overrides, $hasPro, $enabled, $killSwitch, [] );
		return \array_column( $rows, null, 'id' );
	}

	private function rules() :array {
		$rule = fn( int $id, string $family, string $action, string $plan = 'free' ) => [
			'id'     => $id,
			'role'   => 'detect',
			'name'   => 'sentinel-'.$id,
			'family' => $family,
			'plan'   => $plan,
			'action' => $action,
		];
		return [
			101 => $rule( 101, 'sqli', 'block' ),
			102 => $rule( 102, 'sqli', 'offense' ),
			201 => $rule( 201, 'xss', 'block' ),
			202 => $rule( 202, 'xss', 'block' ),
			301 => $rule( 301, 'java', 'block', 'pro' ),
		];
	}
}
