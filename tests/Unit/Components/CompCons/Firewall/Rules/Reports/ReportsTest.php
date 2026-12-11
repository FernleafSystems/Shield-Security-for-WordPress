<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Components\CompCons\Firewall\Rules\Reports;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Reports\{
	DayReport,
	Reduce,
	Sender
};
use PHPUnit\Framework\TestCase;

class ReportsTest extends TestCase {

	public function test_only_wordpress_entry_points_are_named_and_every_other_path_is_a_page() :void {
		$this->assertSame( '/wp-login.php', Reduce::path( '/wp-login.php' ) );
		$this->assertSame( '/xmlrpc.php', Reduce::path( '/xmlrpc.php' ) );
		$this->assertSame( '/wp-admin/post.php', Reduce::path( '/wp-admin/post.php' ) );
		$this->assertSame( '/wp-admin/network/sites.php', Reduce::path( '/wp-admin/network/sites.php' ) );
		$this->assertSame( '/wp-admin/admin-ajax.php?action=wpforms_submit', Reduce::path( '/wp-admin/admin-ajax.php?action=wpforms_submit' ) );
		$this->assertSame( Reduce::PAGE, Reduce::path( '/shop/order-received/{n}' ) );
		$this->assertSame( Reduce::PAGE, Reduce::path( '/author/jane-smith' ) );
		$this->assertSame( Reduce::PAGE, Reduce::path( '/wp-content/plugins/some-plugin/handler.php' ) );
		$this->assertSame( Reduce::PAGE, Reduce::path( '/wp-admin/../secret.php' ) );
	}

	public function test_core_rest_routes_keep_their_resource_and_other_namespaces_only_their_first_segment() :void {
		$this->assertSame( '/wp-json/wp/v2/posts/{n}', Reduce::path( '/wp-json/wp/v2/posts/{n}' ) );
		$this->assertSame( '/wp-json/wp/v2/posts/{n}/{x}', Reduce::path( '/wp-json/wp/v2/posts/{n}/revisions' ) );
		$this->assertSame( '/wp-json/oembed/1.0/embed', Reduce::path( '/wp-json/oembed/1.0/embed' ) );
		$this->assertSame( '/wp-json/wp/v2/users/{x}', Reduce::path( '/wp-json/wp/v2/users/jane-smith' ) );
		$this->assertSame( '/wp-json/wp/{route}', Reduce::path( '/wp-json/wp/custom/private-order' ) );
		$this->assertSame( '/wp-json/wc/{route}', Reduce::path( '/wp-json/wc/store/v1/cart' ) );
	}

	public function test_names_lose_any_part_that_could_carry_a_token_or_personal_detail() :void {
		$this->assertSame( 'json.post.title', Reduce::name( 'json.post.title' ) );
		$this->assertSame( 'items.{n}.qty', Reduce::name( 'items.{n}.qty' ) );
		$this->assertSame( 'json.{n}.{n}.{n}.{n}', Reduce::name( 'json.203.0.113.9' ) );
		$this->assertSame( 'orders.{n}', Reduce::name( 'orders.48213' ) );
		$this->assertSame( '{x}', Reduce::name( 'reset_9f86d081884c7d659a2feaa0' ) );
		$this->assertSame( '{x}', Reduce::name( 'order_12345678901234567' ) );
		$this->assertSame( '{x}.com', Reduce::name( 'jane@example.com' ) );
		$this->assertSame( '{x}', Reduce::name( \str_repeat( 'a', 41 ) ) );
		$this->assertSame( '{x}', Reduce::name( '3f1c2a9e-0d4b-4b8e-9a51-2c7d9b0e6f13' ) );
		$this->assertSame( '{x}', Reduce::name( \implode( '.', \array_fill( 0, 30, 'field' ) ) ) );
		$this->assertSame( '{x}', Reduce::name( \implode( '.', \array_fill( 0, 40, '@' ) ) ) );
		$this->assertSame( '/wp-json/wp/v2/posts/{route}', Reduce::path( '/wp-json/wp/v2/posts'.\str_repeat( '/a', 60 ) ) );
		$this->assertSame( '/wp-admin/admin-ajax.php?action={x}', Reduce::path( '/wp-admin/admin-ajax.php?action=dl_0123456789abcdef0123' ) );
	}

	/**
	 * A scanner hitting many parameters can't push out the one place where a trusted visitor was blocked.
	 */
	public function test_a_place_with_a_trusted_visitor_is_kept_ahead_of_many_anonymous_places() :void {
		$rows = [];
		for ( $i = 0 ; $i < 300 ; $i++ ) {
			$rows[] = $this->blockRow( [ 'arg' => 'p'.$i, 'visitor' => 'anon', 'standing' => 'offenses' ] );
			$rows[] = $this->blockRow( [ 'arg' => 'p'.$i, 'visitor' => 'anon', 'standing' => 'offenses' ] );
		}
		$rows[] = $this->blockRow( [ 'arg' => 'post_content', 'visitor' => 'editor' ] );

		$places = \array_slice( DayReport::places( $rows ), 0, DayReport::MAX_PLACES );

		$this->assertCount( DayReport::MAX_PLACES, $places );
		$this->assertSame( [
			'rule'     => 942100,
			'action'   => 'block',
			'path'     => '/wp-admin/post.php',
			'param'    => 'post_content',
			'requests' => 1,
			'trusted'  => 1,
			'attack'   => 0,
		], $places[ 0 ] );
		$this->assertSame( 2, $places[ 1 ][ 'attack' ] );
	}

	public function test_places_that_reduce_to_the_same_key_are_counted_together() :void {
		$places = DayReport::places( [
			$this->blockRow( [ 'path' => '/my-account/jane', 'arg' => 'password' ] ),
			$this->blockRow( [ 'path' => '/my-account/john', 'arg' => 'password', 'captcha' => 'passed' ] ),
			$this->blockRow( [ 'path' => '/my-account/john', 'arg' => 'password', 'action' => 'offense' ] ),
			$this->blockRow( [ 'path' => '/checkout', 'arg' => '' ] ),
		] );

		$this->assertSame( [
			[ 'rule' => 942100, 'action' => 'block', 'path' => Reduce::PAGE, 'param' => 'password', 'requests' => 2, 'trusted' => 1, 'attack' => 0 ],
			[ 'rule' => 942100, 'action' => 'offense', 'path' => Reduce::PAGE, 'param' => 'password', 'requests' => 1, 'trusted' => 0, 'attack' => 0 ],
			[ 'rule' => 942100, 'action' => 'block', 'path' => Reduce::PAGE, 'param' => '', 'requests' => 1, 'trusted' => 0, 'attack' => 0 ],
		], $places );
	}

	public function test_a_passed_captcha_does_not_make_a_visitor_with_offenses_trusted() :void {
		$this->assertTrue( DayReport::isTrusted( [ 'visitor' => 'author' ] ) );
		$this->assertTrue( DayReport::isTrusted( [ 'visitor' => 'anon', 'captcha' => 'passed', 'standing' => 'normal' ] ) );
		$this->assertFalse( DayReport::isTrusted( [ 'visitor' => 'anon', 'captcha' => 'passed', 'standing' => 'offenses' ] ) );
		$this->assertFalse( DayReport::isTrusted( [ 'visitor' => 'user', 'captcha' => 'none', 'standing' => 'normal' ] ) );
	}

	public function test_only_well_formed_rule_counters_are_reported() :void {
		$this->assertSame( [
			[ 'rule' => 942100, 'action' => 'block', 'level' => 'anon', 'hits' => 12 ],
			[ 'rule' => 941100, 'action' => 'log', 'level' => 'admin', 'hits' => 3 ],
		], DayReport::rules( [
			'fwr:942100:block:anon'  => '12',
			'fwr:941100:log:admin'   => 3,
			'fwr:941100:off:admin'   => 1,
			'fwr:abc:block:anon'     => 1,
			'fwr:941100:block:guest' => 1,
			'firewall_block'         => 9,
		] ) );
	}

	public function test_changes_are_reported_without_report_only_entries_and_with_reduced_places() :void {
		$this->assertSame( [
			[ 'id' => 7, 'rule' => 942100, 'change' => 'allow_param', 'path' => Reduce::PAGE, 'param' => 'password', 'action' => null ],
			[ 'id' => 9, 'rule' => 941100, 'change' => 'action', 'path' => '/wp-login.php', 'param' => '', 'action' => 'log' ],
		], DayReport::changes( [
			[ 'id' => 7, 'rule_id' => '942100', 'change' => 'allow_param', 'path' => '/my-account/jane', 'param' => 'password', 'action' => 'block' ],
			[ 'id' => 8, 'rule_id' => '942100', 'change' => 'none', 'path' => '/my-account/jane', 'param' => 'password', 'action' => '' ],
			[ 'id' => 9, 'rule_id' => '941100', 'change' => 'action', 'path' => '/wp-login.php', 'param' => '', 'action' => 'log' ],
			[ 'id' => 10, 'rule_id' => '0', 'change' => 'allow_removed', 'path' => '/old', 'param' => 'p', 'action' => '' ],
		] ) );
	}

	public function test_days_due_start_after_the_first_run_and_go_back_no_more_than_a_week() :void {
		$this->assertSame( [], Sender::dueDays( '', '2026-12-10' ) );
		$this->assertSame( [], Sender::dueDays( '2026-12-10', '2026-12-10' ) );
		$this->assertSame( [ '2026-12-09', '2026-12-10' ], Sender::dueDays( '2026-12-08', '2026-12-10' ) );
		$this->assertSame(
			[ '2026-12-04', '2026-12-05', '2026-12-06', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10' ],
			Sender::dueDays( '2026-11-30', '2026-12-10' )
		);
	}

	public function test_a_refused_day_is_passed_over_and_a_failed_day_is_tried_again() :void {
		$sender = new ReportsTestSender( [ 200, 400, 503 ] );

		$this->assertSame( '2026-12-09', $sender->sendDays( '2026-12-07', '2026-12-11', true ) );
		$this->assertSame( [ 'day:2026-12-08', 'day:2026-12-09', 'day:2026-12-10' ], $sender->posted );
	}

	public function test_without_consent_or_on_the_first_run_nothing_is_sent_and_the_days_are_passed_over() :void {
		$sender = new ReportsTestSender( [] );

		$this->assertSame( '2026-12-12', $sender->sendDays( '2026-12-07', '2026-12-11', false ) );
		$this->assertSame( '2026-12-11', $sender->sendDays( '', '2026-12-11', true ) );
		$this->assertSame( [], $sender->posted );
	}

	/**
	 * The day a site opts in was only partly shared, so the first day sent is the next one.
	 */
	public function test_the_day_of_opting_in_is_not_sent() :void {
		$sender = new ReportsTestSender( [ 200 ] );

		$cursor = $sender->sendDays( '2026-12-07', '2026-12-11', false );
		$cursor = $sender->sendDays( $cursor, '2026-12-12', true );
		$this->assertSame( '2026-12-12', $cursor );
		$this->assertSame( [], $sender->posted );

		$this->assertSame( '2026-12-13', $sender->sendDays( $cursor, '2026-12-13', true ) );
		$this->assertSame( [ 'day:2026-12-13' ], $sender->posted );
	}

	public function test_a_day_that_cannot_be_read_is_tried_again() :void {
		$sender = new ReportsTestSender( [ 200 ] );
		$sender->unreadable = '2026-12-09';

		$this->assertSame( '2026-12-08', $sender->sendDays( '2026-12-07', '2026-12-10', true ) );
		$this->assertSame( [ 'day:2026-12-08' ], $sender->posted );
	}

	public function test_false_positive_reports_stay_queued_until_the_api_accepts_or_refuses_them() :void {
		$sender = new ReportsTestSender( [ 200, 503, 400, 0 ] );

		$this->assertSame( [ 'a', 'c' ], $sender->sendFalsePositives( \array_map( fn( string $id ) => [ 'report' => [ 'id' => $id ] ], [ 'a', 'b', 'c', 'd' ] ) ) );
		$this->assertSame( [ 'false-positive:a', 'false-positive:b', 'false-positive:c', 'false-positive:d' ], $sender->posted );
	}

	public function test_the_queue_drops_the_oldest_report_beyond_its_limit() :void {
		$pending = [];
		for ( $i = 1 ; $i <= Sender::MAX_PENDING + 1 ; $i++ ) {
			$pending = Sender::queued( $pending, [ 'id' => 'r'.$i ] );
		}
		$this->assertCount( Sender::MAX_PENDING, $pending );
		$this->assertSame( 'r2', $pending[ 0 ][ 'id' ] );
		$this->assertSame( 'r21', $pending[ Sender::MAX_PENDING - 1 ][ 'id' ] );
	}

	private function blockRow( array $row ) :array {
		return \array_merge( [
			'rule_id'  => '942100',
			'action'   => 'block',
			'path'     => '/wp-admin/post.php',
			'arg'      => '',
			'visitor'  => 'anon',
			'captcha'  => 'none',
			'standing' => 'normal',
		], $row );
	}
}

class ReportsTestSender extends Sender {

	public array $posted = [];

	public string $unreadable = '';

	/**
	 * @param int[] $statuses answered in turn
	 */
	public function __construct( private array $statuses ) {
	}

	protected function dayReport( string $day ) :array {
		if ( $day === $this->unreadable ) {
			throw new \RuntimeException( 'unreadable' );
		}
		return [ 'date' => $day ];
	}

	protected function post( string $report, array $body ) :int {
		$this->posted[] = $report.':'.( $body[ 'date' ] ?? $body[ 'report' ][ 'id' ] );
		return (int)\array_shift( $this->statuses );
	}
}
