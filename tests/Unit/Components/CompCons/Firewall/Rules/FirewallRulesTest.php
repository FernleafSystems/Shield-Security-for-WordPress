<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Components\CompCons\Firewall\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\FirewallRulesCon;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	Compiler,
	Inspector,
	PathNormaliser,
	RuleSet
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\FirewallRulesFixture;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles\SignedFileRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The firewall rules from rule set to verdict: reading a set, compiling it with a site's choices, and inspecting
 * requests. The fixture's rules look for sentinel words, so nothing here depends on CRS's own patterns.
 */
class FirewallRulesTest extends TestCase {

	private const SQLI = FirewallRulesFixture::SQLI;

	private const XSS = FirewallRulesFixture::XSS;

	public function test_a_set_of_another_schema_is_refused() :void {
		$this->assertRefused( 'schema_mismatch', \array_merge( $this->payload(), [ 'schema' => 2 ] ) );
	}

	public function test_a_set_with_an_unreadable_rule_is_refused_whole() :void {
		$payload = $this->payload();
		$payload[ 'rules' ][ 1 ][ 'action' ] = 'explode';
		$this->assertRefused( 'invalid_payload', $payload );

		$payload = $this->payload();
		$payload[ 'rules' ][ 1 ][ 'id' ] = 0;
		$payload[ 'rules' ][ 1 ][ 'engine' ][ 'id' ] = 0;
		$this->assertRefused( 'invalid_payload', $payload );
	}

	/**
	 * Every rule that hit is counted, with the action it took for this visitor: here the XSS rule's audience leaves out
	 * admins, so it only logs.
	 */
	public function test_each_rule_hit_is_counted_with_the_action_taken_and_the_visitor_level() :void {
		$outcome = $this->inspect( [], [], [ 'a' => 'sqlisentinel', 'b' => 'xsssentinel' ], '/', 'admin' );

		$this->assertSame(
			[ 'fwr:'.self::SQLI.':block:admin', 'fwr:'.self::XSS.':log:admin' ],
			FirewallRulesCon::counterKeys( $outcome )
		);
	}

	public function test_markers_are_kept_as_support_entries() :void {
		$set = RuleSet::fromPayload( (string)\json_encode( $this->payload() ) );

		$this->assertCount( 3, $set->rules );
		$this->assertSame( [ self::SQLI, self::XSS ], \array_keys( $set->detectionRules() ) );
	}

	public function test_a_benign_request_has_no_hits() :void {
		$this->assertSame( '', $this->inspect( [], [], [ 'q' => 'garden chairs' ] )->action );
	}

	public function test_hits_take_their_rule_action_and_the_strongest_wins() :void {
		$outcome = $this->inspect( [], [], [ 'a' => 'sqlisentinel', 'b' => 'xsssentinel' ] );

		$this->assertSame( 'block', $outcome->action );
		$this->assertSame( [ self::SQLI, self::XSS ], \array_column( $outcome->hits, 'id' ) );
		$this->assertSame( 'a', $outcome->hits[ 0 ][ 'param' ] );
		$this->assertSame( 'sqlisentinel', $outcome->hits[ 0 ][ 'value' ] );
	}

	public function test_nested_arguments_report_their_top_level_name() :void {
		$outcome = $this->inspect( [], [], [ 'a' => [ 'b' => 'sqlisentinel' ] ] );

		$this->assertSame( 'block', $outcome->action );
		$this->assertSame( 'a', $outcome->hits[ 0 ][ 'param' ] );
	}

	public function test_a_json_field_is_named_by_its_full_path_and_an_allow_excludes_only_that_field() :void {
		$body = [ 'post' => [ 'title' => 'sqlisentinel' ] ];
		$outcome = ( new Inspector( $this->compile(), fn() => 'anon' ) )->inspect( $this->jsonRequest( $body, '/wp-json/x' ) );
		$this->assertSame( 'json.post.title', $outcome->hits[ 0 ][ 'param' ] );

		$allows = [ [ 'rule' => self::SQLI, 'path' => '/wp-json/x', 'param' => 'json.post.title' ] ];
		$inspector = new Inspector( $this->compile( [], $allows ), fn() => 'anon' );
		$this->assertSame( '', $inspector->inspect( $this->jsonRequest( $body, '/wp-json/x' ) )->action );
		$body[ 'post' ][ 'content' ] = 'sqlisentinel';
		$this->assertSame( 'block', $inspector->inspect( $this->jsonRequest( $body, '/wp-json/x' ) )->action );
	}

	public function test_no_value_is_given_when_query_and_form_both_send_the_argument() :void {
		$request = $this->request( [ 'q' => 'sqlisentinel' ], '/' );
		$request[ 'args_post' ] = [ 'q' => 'garden chairs' ];
		$outcome = ( new Inspector( $this->compile(), fn() => 'anon' ) )->inspect( $request );

		$this->assertSame( 'q', $outcome->hits[ 0 ][ 'param' ] );
		$this->assertSame( '', $outcome->hits[ 0 ][ 'value' ] );
	}

	public function test_a_rule_override_replaces_its_action() :void {
		$this->assertSame( 'offense', $this->inspect( [ (string)self::SQLI => 'offense' ], [], [ 'a' => 'sqlisentinel' ] )->action );
	}

	public function test_a_rule_switched_off_is_dropped() :void {
		$compiled = $this->compile( [ (string)self::SQLI => 'off' ] );

		$this->assertNotContains( self::SQLI, \array_column( $compiled[ 'rules' ], 'id' ) );
		$this->assertSame( '', $this->inspect( [ (string)self::SQLI => 'off' ], [], [ 'a' => 'sqlisentinel' ] )->action );
	}

	public function test_pro_rules_run_only_on_plans_with_them() :void {
		$payload = $this->payload();
		$payload[ 'rules' ][ 1 ][ 'plan' ] = 'pro';
		$set = RuleSet::fromPayload( (string)\json_encode( $payload ) );

		$this->assertNotContains( self::SQLI, \array_column( ( new Compiler() )->compile( $set, [], [], false )[ 'rules' ], 'id' ) );
		$this->assertContains( self::SQLI, \array_column( ( new Compiler() )->compile( $set, [], [], true )[ 'rules' ], 'id' ) );
	}

	public function test_an_allow_excludes_only_its_parameter_on_its_path() :void {
		$allows = [ [ 'rule' => self::SQLI, 'path' => '/search', 'param' => 'q' ] ];

		$this->assertSame( '', $this->inspect( [], $allows, [ 'q' => 'sqlisentinel' ], '/search' )->action );
		$this->assertSame( 'block', $this->inspect( [], $allows, [ 'q' => 'sqlisentinel' ], '/other' )->action );
		$this->assertSame( 'block', $this->inspect( [], $allows, [ 'q' => 'sqlisentinel', 'x' => 'sqlisentinel' ], '/search' )->action );
		$this->assertSame( 'offense', $this->inspect( [], $allows, [ 'q' => 'xsssentinel' ], '/search' )->action );
	}

	public function test_an_exclusion_for_every_rule_on_every_path_is_kept_once_not_in_each_rule() :void {
		$payload = \array_merge( $this->payload(), [ 'excludes' => [ [ 'path' => '*', 'param' => 'et_builder' ] ] ] );
		$compiled = ( new Compiler() )->compile( RuleSet::fromPayload( (string)\json_encode( $payload ) ), [], [], false );

		$this->assertSame( [], $compiled[ 'paths' ] );
		$this->assertSame( [ [ 'et_builder', false ] ], $compiled[ 'everywhere' ] );
		$this->assertSame( $this->compile()[ 'rules' ], \json_decode( (string)\json_encode( $compiled[ 'rules' ] ), true ) );
	}

	public function test_only_an_allow_from_the_old_firewall_is_for_every_rule() :void {
		$allow = [ 'rule' => 0, 'path' => '*', 'param' => 'et_builder' ];

		$this->assertSame( $this->compile(), $this->compile( [], [ $allow ] ) );
		$this->assertSame( 'block', $this->inspect( [], [ $allow ], [ 'et_builder' => 'sqlisentinel' ], '/any' )->action );
		$this->assertSame( '', $this->inspect( [], [ $allow + [ 'legacy' => true ] ], [ 'et_builder' => 'sqlisentinel' ], '/any' )->action );
	}

	/**
	 * Only the rule set's own exclusions are patterns. A site's allow names one argument, whatever characters it holds.
	 */
	public function test_a_sites_allow_wrapped_in_slashes_names_that_exact_argument() :void {
		$allows = [ [ 'rule' => self::SQLI, 'path' => '/search', 'param' => '/^q/' ] ];

		$this->assertSame( '', $this->inspect( [], $allows, [ '/^q/' => 'sqlisentinel' ], '/search' )->action );
		$this->assertSame( 'block', $this->inspect( [], $allows, [ 'query' => 'sqlisentinel' ], '/search' )->action );
	}

	/**
	 * The old firewall matched an allowed name exactly, ignoring case, so a migrated name in slashes is still a name.
	 */
	public function test_a_legacy_allow_wrapped_in_slashes_is_still_one_exact_name() :void {
		$allows = [ [ 'rule' => 0, 'path' => '/search', 'param' => '/q/', 'legacy' => true ] ];

		$this->assertSame( '', $this->inspect( [], $allows, [ '/Q/' => 'sqlisentinel' ], '/search' )->action );
		$this->assertSame( 'block', $this->inspect( [], $allows, [ 'query' => 'sqlisentinel' ], '/search' )->action );
	}

	public function test_an_allow_damaged_on_import_is_ignored_not_read_as_one_for_every_rule() :void {
		$allows = [ 'q', [ 'rule' => 'abc', 'path' => '*', 'param' => 'q' ], [ 'rule' => [ 1 ], 'path' => '*', 'param' => 'q' ] ];

		$this->assertSame( $this->compile(), $this->compile( [], $allows ) );
	}

	public function test_a_page_allow_stops_its_rule_on_that_path_only() :void {
		$allows = [ [ 'rule' => self::SQLI, 'path' => '/search', 'page' => true ] ];

		$this->assertSame( '', $this->inspect( [], $allows, [ 'q' => 'sqlisentinel', 'x' => 'sqlisentinel' ], '/search' )->action );
		$this->assertSame( 'offense', $this->inspect( [], $allows, [ 'q' => 'xsssentinel' ], '/search' )->action );
		$this->assertSame( 'block', $this->inspect( [], $allows, [ 'q' => 'sqlisentinel' ], '/other' )->action );
		$this->assertSame( [], $this->compile( [], $allows )[ 'paths' ] );
	}

	public function test_an_allow_for_one_rule_on_every_path_is_compiled_into_that_rule() :void {
		$allows = [ [ 'rule' => self::SQLI, 'path' => '*', 'param' => 'q' ] ];

		$this->assertSame( [], $this->compile( [], $allows )[ 'everywhere' ] );
		$this->assertSame( '', $this->inspect( [], $allows, [ 'q' => 'sqlisentinel' ], '/any' )->action );
		$this->assertSame( 'offense', $this->inspect( [], $allows, [ 'q' => 'xsssentinel' ], '/any' )->action );
	}

	public function test_the_sets_own_exclusions_apply_to_every_rule_including_json_fields() :void {
		$payload = \array_merge( $this->payload(), [ 'excludes' => [
			[ 'path' => '*', 'param' => 'q' ],
			[ 'path' => '*', 'param' => 'json.post.title' ],
			[ 'path' => '/search', 'param' => 's' ],
		] ] );
		$compiled = ( new Compiler() )->compile( RuleSet::fromPayload( (string)\json_encode( $payload ) ), [], [], false );
		$inspector = new Inspector( $compiled, fn() => 'anon' );

		$this->assertSame( '', $inspector->inspect( $this->request( [ 'q' => 'sqlisentinel xsssentinel' ], '/any' ) )->action );
		$this->assertSame( '', $inspector->inspect( $this->request( [ 's' => 'sqlisentinel' ], '/search' ) )->action );
		$this->assertSame( 'block', $inspector->inspect( $this->request( [ 's' => 'sqlisentinel' ], '/other' ) )->action );
		$this->assertSame( '', $inspector->inspect( $this->jsonRequest( [ 'post' => [ 'title' => 'sqlisentinel' ] ], '/wp-json/x' ) )->action );
		$this->assertSame( 'block', $inspector->inspect( $this->jsonRequest( [ 'post' => [ 'content' => 'sqlisentinel' ] ], '/wp-json/x' ) )->action );
	}

	public function test_a_set_without_its_exclusions_list_is_refused() :void {
		$payload = $this->payload();
		unset( $payload[ 'excludes' ] );
		$this->assertRefused( 'invalid_payload', $payload );
	}

	public function test_legacy_allows_match_paths_containing_theirs_and_ignore_case() :void {
		$allows = [ [ 'rule' => 0, 'path' => 'admin.php', 'param' => 'mytext', 'legacy' => true ] ];

		$this->assertSame( '', $this->inspect( [], $allows, [ 'MyText' => 'sqlisentinel' ], '/wp-admin/admin.php' )->action );
		$this->assertSame( 'block', $this->inspect( [], $allows, [ 'MyText' => 'sqlisentinel' ], '/wp-admin/post.php' )->action );
	}

	public function test_legacy_allows_match_the_request_path_with_the_install_folder() :void {
		$allows = [ [ 'rule' => 0, 'path' => '/blog/wp-admin/admin.php', 'param' => 'mytext', 'legacy' => true ] ];
		$request = $this->request( [ 'mytext' => 'sqlisentinel' ], '/wp-admin/admin.php' );
		$request[ 'uri' ] = '/blog/wp-admin/admin.php?page=x';

		$this->assertSame( '', ( new Inspector( $this->compile( [], $allows ), fn() => 'anon' ) )->inspect( $request )->action );
	}

	public function test_a_visitor_outside_the_rule_audience_is_only_logged() :void {
		$outcome = $this->inspect( [], [], [ 'b' => 'xsssentinel' ], '/', 'admin' );

		$this->assertSame( 'log', $outcome->action );
		$this->assertSame( 'admin', $outcome->level );
	}

	public function test_the_kill_switch_logs_every_hit() :void {
		$payload = \array_merge( $this->payload(), [ 'killSwitch' => true ] );
		$compiled = ( new Compiler() )->compile( RuleSet::fromPayload( (string)\json_encode( $payload ) ), [], [], false );

		$this->assertSame( 'log', ( new Inspector( $compiled, fn() => 'anon' ) )->inspect( $this->request( [ 'a' => 'sqlisentinel' ], '/' ) )->action );
	}

	public function test_the_visitor_level_is_only_asked_for_once_there_are_hits() :void {
		$asked = false;
		$level = function () use ( &$asked ) {
			$asked = true;
			return 'anon';
		};
		( new Inspector( $this->compile(), $level ) )->inspect( $this->request( [ 'q' => 'fine' ], '/' ) );

		$this->assertFalse( $asked );
	}

	public function test_exclusions_reach_rules_in_a_chain() :void {
		$rule = $this->engineRule( self::SQLI, 'sqlisentinel' );
		$rule[ 'chain' ] = [ $this->engineRule( 0, 'other' ) ];

		$excluded = Compiler::excludeParams( $rule, [ [ 'q', false ] ] );

		$this->assertContains( [ 'collection' => 'ARGS', 'selector' => 'q', 'negated' => true, 'count' => false, 'regex' => false ], $excluded[ 'targets' ] );
		$this->assertContains( [ 'collection' => 'ARGS', 'selector' => 'q', 'negated' => true, 'count' => false, 'regex' => false ], $excluded[ 'chain' ][ 0 ][ 'targets' ] );
	}

	#[DataProvider( 'providerPaths' )]
	public function test_paths_are_normalised( string $path, string $action, string $route, string $expected, string $base = '' ) :void {
		$this->assertSame( $expected, PathNormaliser::normalise( $path, $action, $route, $base ) );
	}

	public static function providerPaths() :array {
		return [
			'query string dropped'      => [ '/shop/?x=1', '', '', '/shop/' ],
			'digit segments'            => [ '/2024/05/post-12', '', '', '/{n}/{n}/post-12' ],
			'repeated slashes'          => [ '//a///b', '', '', '/a/b' ],
			'ajax action'               => [ '/wp-admin/admin-ajax.php', 'save', '', '/wp-admin/admin-ajax.php?action=save' ],
			'action ignored elsewhere'  => [ '/page', 'save', '', '/page' ],
			'rest route'                => [ '/index.php', '', '/wp/v2/posts/12', '/wp-json/wp/v2/posts/{n}' ],
			'install folder dropped'    => [ '/blog/wp-login.php', '', '', '/wp-login.php', '/blog/' ],
			'install folder with ajax'  => [ '/blog/wp-admin/admin-ajax.php', 'save', '', '/wp-admin/admin-ajax.php?action=save', '/blog' ],
			'install folder itself'     => [ '/blog', '', '', '/', '/blog' ],
			'other folder kept'         => [ '/blogs/x', '', '', '/blogs/x', '/blog' ],
			'rest route in a folder'    => [ '/blog/index.php', '', '/wp/v2/posts', '/wp-json/wp/v2/posts', '/blog' ],
		];
	}

	private function inspect( array $overrides, array $allows, array $args, string $path = '/', string $level = 'anon' ) {
		return ( new Inspector( $this->compile( $overrides, $allows ), fn() => $level ) )->inspect( $this->request( $args, $path ) );
	}

	private function compile( array $overrides = [], array $allows = [] ) :array {
		$compiled = ( new Compiler() )->compile( RuleSet::fromPayload( (string)\json_encode( $this->payload() ) ), $overrides, $allows, false );
		// As the compiled store keeps it.
		return \json_decode( (string)\json_encode( $compiled ), true );
	}

	private function request( array $args, string $path ) :array {
		return [
			'method'         => 'GET',
			'uri'            => $path,
			'query'          => \http_build_query( $args ),
			'path'           => $path,
			'args_get'       => $args,
			'args_post'      => [],
			'headers'        => [ 'Host' => 'example.com', 'User-Agent' => 'Mozilla/5.0' ],
			'body'           => '',
			'body_processor' => null,
			'ip'             => '203.0.113.9',
		];
	}

	private function jsonRequest( array $body, string $path ) :array {
		$request = $this->request( [], $path );
		$request[ 'method' ] = 'POST';
		$request[ 'headers' ][ 'Content-Type' ] = 'application/json';
		$request[ 'body' ] = (string)\json_encode( $body );
		$request[ 'body_processor' ] = 'JSON';
		return $request;
	}

	private function payload() :array {
		return FirewallRulesFixture::payload();
	}

	private function engineRule( int $id, string $sentinel ) :array {
		return FirewallRulesFixture::engineRule( $id, $sentinel );
	}

	private function assertRefused( string $reason, array $payload ) :void {
		try {
			RuleSet::fromPayload( (string)\json_encode( $payload ) );
			$this->fail( 'Expected the set to be refused: '.$reason );
		}
		catch ( SignedFileRefused $e ) {
			$this->assertSame( $reason, $e->reason );
		}
	}
}
