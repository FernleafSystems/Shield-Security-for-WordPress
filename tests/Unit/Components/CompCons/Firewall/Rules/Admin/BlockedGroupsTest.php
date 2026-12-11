<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Components\CompCons\Firewall\Rules\Admin;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\BlockedGroups;
use PHPUnit\Framework\TestCase;

/**
 * The Blocked requests tab's groups: one per rule, page and parameter, with likely false positives first and IPs that
 * already had offenses last.
 */
class BlockedGroupsTest extends TestCase {

	private int $id = 0;

	public function test_rows_group_by_rule_page_and_parameter() :void {
		$groups = BlockedGroups::group( [
			$this->row( 101, '/a', 'p', [ 'created_at' => 30 ] ),
			$this->row( 101, '/a', 'p', [ 'created_at' => 20, 'visitor' => 'anon' ] ),
			$this->row( 101, '/a', 'q' ),
			$this->row( 101, '/b', 'p' ),
			$this->row( 102, '/a', 'p' ),
		] );
		$this->assertCount( 4, $groups );
		$first = $this->find( $groups, 101, '/a', 'p' );
		$this->assertSame( 2, $first[ 'count' ] );
		$this->assertSame( 30, $first[ 'last_at' ] );
	}

	public function test_a_group_counts_levels_and_silent_captcha_passes() :void {
		$group = BlockedGroups::group( [
			$this->row( 101, '/a', 'p', [ 'visitor' => 'author' ] ),
			$this->row( 101, '/a', 'p', [ 'captcha' => 'passed' ] ),
			$this->row( 101, '/a', 'p', [ 'captcha' => 'passed' ] ),
			$this->row( 101, '/a', 'p', [ 'visitor' => 'unknown-level' ] ),
		] )[ 0 ];
		$this->assertSame( [ 'anon' => 3, 'author' => 1 ], $group[ 'levels' ], 'Most first; an unknown level counts as anonymous.' );
		$this->assertSame( 2, $group[ 'captcha' ] );
		$this->assertSame( 3, $group[ 'likely' ] );
	}

	public function test_the_newest_row_sets_the_fix_row_and_action() :void {
		$older = $this->row( 101, '/a', 'p', [ 'action' => 'offense' ] );
		$newer = $this->row( 101, '/a', 'p', [ 'action' => 'block' ] );
		$group = BlockedGroups::group( [ $newer, $older ] )[ 0 ];
		$this->assertSame( $newer[ 'id' ], $group[ 'newest_id' ] );
		$this->assertSame( 'block', $group[ 'action' ] );
	}

	public function test_rows_without_a_rule_id_are_left_out() :void {
		$this->assertSame( [], BlockedGroups::group( [
			$this->row( 0, '/a', 'p', [ 'rule_id' => '' ] ),
			$this->row( 0, '/a', 'p', [ 'rule_id' => 'old' ] ),
		] ) );
	}

	public function test_likely_false_positives_first_then_by_count_and_offenders_last() :void {
		$rows = \array_merge(
			// Anonymous, 3 requests.
			$this->rows( 3, 201, '/anon', 'p' ),
			// Anonymous, 5 requests.
			$this->rows( 5, 202, '/anon-more', 'p' ),
			// Every request from an IP with offenses, 9 requests: last despite the count.
			$this->rows( 9, 203, '/offenders', 'p', [ 'standing' => 'offenses' ] ),
			// One logged-in visitor among anonymous ones, 2 requests: first despite the count.
			$this->rows( 1, 204, '/likely', 'p' ),
			$this->rows( 1, 204, '/likely', 'p', [ 'visitor' => 'editor' ] ),
			// One request from an IP without offenses keeps a group out of the last band.
			$this->rows( 1, 205, '/mixed', 'p', [ 'standing' => 'offenses' ] ),
			$this->rows( 1, 205, '/mixed', 'p', [ 'standing' => 'normal' ] )
		);
		$this->assertSame(
			[ '/likely', '/anon-more', '/anon', '/mixed', '/offenders' ],
			\array_column( BlockedGroups::group( $rows ), 'path' )
		);
	}

	public function test_equal_counts_sort_by_the_latest_request() :void {
		$groups = BlockedGroups::group( [
			$this->row( 101, '/old', 'p', [ 'created_at' => 10 ] ),
			$this->row( 101, '/new', 'p', [ 'created_at' => 90 ] ),
		] );
		$this->assertSame( [ '/new', '/old' ], \array_column( $groups, 'path' ) );
	}

	private function find( array $groups, int $rule, string $path, string $arg ) :array {
		foreach ( $groups as $group ) {
			if ( $group[ 'rule' ] === $rule && $group[ 'path' ] === $path && $group[ 'arg' ] === $arg ) {
				return $group;
			}
		}
		$this->fail( 'No such group.' );
	}

	private function rows( int $count, int $rule, string $path, string $arg, array $extra = [] ) :array {
		$rows = [];
		for ( $i = 0 ; $i < $count ; $i++ ) {
			$rows[] = $this->row( $rule, $path, $arg, $extra );
		}
		return $rows;
	}

	private function row( int $rule, string $path, string $arg, array $extra = [] ) :array {
		return \array_merge( [
			'id'         => ++$this->id,
			'created_at' => 100,
			'rule_id'    => (string)$rule,
			'action'     => 'block',
			'path'       => $path,
			'arg'        => $arg,
			'visitor'    => 'anon',
			'captcha'    => 'none',
			'standing'   => 'normal',
		], $extra );
	}
}
