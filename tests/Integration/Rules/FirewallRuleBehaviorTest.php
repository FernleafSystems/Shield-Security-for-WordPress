<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	CompiledStore,
	Compiler,
	NetworkOption,
	RuleSet,
	RuleSetStore,
	Schema
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\FirewallRulesCon;
use FernleafSystems\Wordpress\Plugin\Shield\Rules\{
	Build\BuildRuleFromForm,
	Build\Core\Firewall as FirewallRuleBuilder,
	Conditions\MatchRequestPath,
	Conditions\RequestTriggersFirewallRules,
	CustomBuilder\RuleFormBuilderVO,
	Enum\EnumLogic,
	Enum\EnumMatchTypes,
	Enum\EnumParameters,
	Processors\ProcessConditions,
	Processors\ResponseProcessor,
	Responses,
	RuleVO,
	RulesController
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\FirewallRulesFixture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * The firewall rules on a request: the core firewall rule's condition and response, the site's allows and overrides,
 * and carrying the old firewall's settings over. The fixture's rules look for sentinel words, so nothing here
 * depends on CRS's own patterns or on a downloaded rule set.
 */
class FirewallRuleBehaviorTest extends ShieldIntegrationTestCase {

	private array $savedGet = [];

	private array $savedPost = [];

	private array $savedServer = [];

	private array $savedRequest = [];

	private $savedFirewall;

	public function set_up() {
		parent::set_up();
		$this->savedGet = $_GET;
		$this->savedPost = $_POST;
		$this->savedServer = $_SERVER;
		$this->savedRequest = $_REQUEST;

		$con = $this->requireController();
		$this->savedFirewall = $con->comps->firewall_rules;
		$con->opts->optSet( 'fw_rules_enabled', 'Y' );
		$this->installRules();
		$this->resetFirewallRequestState();
	}

	public function tear_down() {
		$_GET = $this->savedGet;
		$_POST = $this->savedPost;
		$_SERVER = $this->savedServer;
		$_REQUEST = $this->savedRequest;
		$con = $this->requireController();
		( new CompiledStore() )->clear();
		( new RuleSetStore() )->clear();
		$con->opts->optSet( 'fw_rule_overrides', [] )->optSet( 'fw_rule_allows', [] );
		$con->comps->firewall_rules = $this->savedFirewall;
		parent::tear_down();
	}

	/**
	 * Compiles the fixture set with the site's overrides and allows, as the hourly cron does with a real set.
	 */
	private function installRules( array $overrides = [], array $allows = [] ) :void {
		$this->requireController()->opts
			->optSet( 'fw_rule_overrides', $overrides )
			->optSet( 'fw_rule_allows', $allows );
		( new CompiledStore() )->write( ( new Compiler() )->compile(
			RuleSet::fromPayload( (string)\wp_json_encode( FirewallRulesFixture::payload() ) ),
			$overrides,
			$allows,
			false
		) );
	}

	private function resetFirewallRequestState( string $path = '/', array $query = [] ) :void {
		$this->resetIpCaches();

		$con = $this->requireController();
		$con->rules = new RulesController();
		$con->rules->setThisRequest( $con->this_req )->execute();
		$con->comps->firewall_rules = new FirewallRulesCon();

		$con->this_req->request_bypasses_all_restrictions = false;
		$con->this_req->request_subject_to_shield_restrictions = true;
		$con->this_req->path = $path;
		$con->this_req->request->query = $query;
		$con->this_req->request->post = [];

		$_GET = $query;
		$_POST = [];
		$_SERVER[ 'QUERY_STRING' ] = \http_build_query( $query );
		$_SERVER[ 'REQUEST_URI' ] = $path.( empty( $query ) ? '' : '?'.$_SERVER[ 'QUERY_STRING' ] );
		unset( $_SERVER[ 'CONTENT_TYPE' ] );
	}

	private function runCondition() :bool {
		$con = $this->requireController();
		return ( new RequestTriggersFirewallRules() )
			->setThisRequest( $con->this_req )
			->setParams( [] )
			->run();
	}

	private function runFirewallRuleConditions() :bool {
		$con = $this->requireController();
		return ( new ProcessConditions( ( new FirewallRuleBuilder() )->build()->conditions ) )
			->setThisRequest( $con->this_req )
			->process();
	}

	private function runFirewallResponse() :void {
		$con = $this->requireController();
		( new Responses\FirewallRulesResponse() )
			->setThisRequest( $con->this_req )
			->execResponse();
	}

	public function test_a_request_triggering_a_rule_records_what_matched() :void {
		$this->resetFirewallRequestState( '/products', [ 'q' => 'x '.FirewallRulesFixture::SQLI_SENTINEL ] );

		$this->assertTrue( $this->runFirewallRuleConditions() );

		$meta = $this->requireController()->rules->getConditionMeta()->getRawData();
		$this->assertSame( 'q', $meta[ 'match_request_param' ] ?? '' );
		$this->assertSame( 'x '.FirewallRulesFixture::SQLI_SENTINEL, $meta[ 'match_request_value' ] ?? '' );
		$this->assertSame( 'sqli', $meta[ 'match_category' ] ?? '' );
		$this->assertSame( FirewallRulesFixture::SQLI, $meta[ 'fw_rule_id' ] ?? 0 );
		$this->assertSame( 'block', $meta[ 'fw_action' ] ?? '' );
		$this->assertSame( 'anon', $meta[ 'fw_level' ] ?? '' );
		$this->assertSame( '/products', $meta[ 'fw_path' ] ?? '' );
	}

	public function test_another_script_carrying_a_rest_route_is_inspected_straight_away() :void {
		$this->resetFirewallRequestState( '/wp-admin/admin-ajax.php', [ 'rest_route' => '/x', 'q' => FirewallRulesFixture::SQLI_SENTINEL ] );
		$_REQUEST = $_GET;
		$_SERVER[ 'SCRIPT_NAME' ] = '/wp-admin/admin-ajax.php';

		$this->assertTrue( $this->runCondition() );
	}

	/**
	 * Only WordPress's REST routes wait for authentication: a page whose path merely starts with the REST prefix is
	 * one WordPress never routes to REST, so it's inspected straight away.
	 */
	public function test_only_the_rest_prefix_itself_waits_for_authentication() :void {
		$this->set_permalink_structure( '/%postname%/' );
		$_SERVER[ 'SCRIPT_NAME' ] = '/index.php';

		$this->resetFirewallRequestState( '/wp-jsonx/', [ 'q' => FirewallRulesFixture::SQLI_SENTINEL ] );
		$this->assertTrue( $this->runCondition() );

		$this->resetFirewallRequestState( '/wp-json/wp/v2/posts', [ 'q' => FirewallRulesFixture::SQLI_SENTINEL ] );
		$this->assertFalse( $this->runCondition() );
	}

	public function test_saving_a_changed_allow_compiles_it_in_the_same_save() :void {
		$con = $this->requireController();
		NetworkOption::set( $con->prefix( 'fw_rules_download' ), [
			'schema'  => Schema::VERSION,
			'payload' => (string)\wp_json_encode( FirewallRulesFixture::payload() ),
		] );

		$con->opts->optSet( 'fw_rule_allows', [ [ 'rule' => FirewallRulesFixture::SQLI, 'path' => '/products', 'param' => 'q' ] ] )->store();

		$this->assertFalse( $con->opts->hasChanges() );
		$this->assertArrayHasKey( '/products', ( new CompiledStore() )->read()[ 'paths' ] );
	}

	public function test_a_benign_request_triggers_nothing() :void {
		$this->resetFirewallRequestState( '/products', [ 'q' => 'garden chairs' ] );

		$this->assertFalse( $this->runCondition() );
	}

	public function test_nothing_is_checked_while_the_firewall_rules_are_off() :void {
		$this->requireController()->opts->optSet( 'fw_rules_enabled', 'N' );
		$this->resetFirewallRequestState( '/products', [ 'q' => FirewallRulesFixture::SQLI_SENTINEL ] );

		$this->assertFalse( $this->runCondition() );
	}

	public function test_a_request_that_bypasses_restrictions_is_not_checked() :void {
		$this->resetFirewallRequestState( '/products', [ 'q' => FirewallRulesFixture::SQLI_SENTINEL ] );
		$this->requireController()->this_req->request_bypasses_all_restrictions = true;

		$this->assertFalse( $this->runFirewallRuleConditions() );
	}

	public function test_an_allow_excludes_its_parameter_on_its_path_only() :void {
		$this->installRules( [], [ [ 'rule' => FirewallRulesFixture::SQLI, 'path' => '/products', 'param' => 'unsafe' ] ] );

		$this->resetFirewallRequestState( '/products', [ 'unsafe' => FirewallRulesFixture::SQLI_SENTINEL ] );
		$this->assertFalse( $this->runCondition() );

		$this->resetFirewallRequestState( '/products', [ 'q' => FirewallRulesFixture::SQLI_SENTINEL ] );
		$this->assertTrue( $this->runCondition() );

		$this->resetFirewallRequestState( '/support', [ 'unsafe' => FirewallRulesFixture::SQLI_SENTINEL ] );
		$this->assertTrue( $this->runCondition() );
	}

	public function test_the_core_firewall_rule_responds_through_the_firewall_rules_response_only() :void {
		$rule = ( new FirewallRuleBuilder() )->build();

		$this->assertSame( FirewallRuleBuilder::SLUG, $rule->slug );
		$this->assertSame( [ Responses\FirewallRulesResponse::class ], \array_column( $rule->responses, 'response' ) );
	}

	public function test_an_offense_fires_one_event_with_one_offense_and_no_block() :void {
		$this->resetFirewallRequestState( '/products', [ 'q' => FirewallRulesFixture::XSS_SENTINEL ] );
		$this->assertTrue( $this->runCondition() );

		$this->captureShieldEvents();
		$this->runFirewallResponse();

		$this->assertSame( [], $this->getCapturedEventsByKey( 'firewall_block' ) );
		$events = $this->getCapturedEventsByKey( 'firewall_offense' );
		$this->assertCount( 1, $events );
		$this->assertSame( 1, (int)( $events[ 0 ][ 'meta' ][ 'offense_count' ] ?? 0 ) );
		$this->assertFalse( (bool)( $events[ 0 ][ 'meta' ][ 'block' ] ?? true ) );

		$audit = $events[ 0 ][ 'meta' ][ 'audit_params' ] ?? [];
		$this->assertSame( (string)FirewallRulesFixture::XSS, $audit[ 'rule_id' ] ?? '' );
		$this->assertSame( 'offense', $audit[ 'action' ] ?? '' );
		$this->assertSame( 'anon', $audit[ 'visitor' ] ?? '' );
		$this->assertSame( '/products', $audit[ 'path' ] ?? '' );
		$this->assertSame( 'q', $audit[ 'param' ] ?? '' );
	}

	public function test_a_nested_match_keeps_its_field_and_names_its_top_level_argument() :void {
		$this->resetFirewallRequestState( '/products', [ 'wpforms' => [ 'fields' => [ 'email' => FirewallRulesFixture::XSS_SENTINEL ] ] ] );
		$this->assertTrue( $this->runCondition() );

		$this->captureShieldEvents();
		$this->runFirewallResponse();

		$audit = $this->getCapturedEventsByKey( 'firewall_offense' )[ 0 ][ 'meta' ][ 'audit_params' ] ?? [];
		// The engine names a field one level into its argument; anything deeper is in that field's value.
		$this->assertSame( 'wpforms.fields', $audit[ 'param' ] ?? '' );
		$this->assertSame( 'wpforms', $audit[ 'arg' ] ?? '' );
	}

	public function test_a_rule_switched_to_log_fires_a_hit_with_no_offense() :void {
		$this->installRules( [ (string)FirewallRulesFixture::XSS => 'log' ] );
		$this->resetFirewallRequestState( '/products', [ 'q' => FirewallRulesFixture::XSS_SENTINEL ] );
		$this->assertTrue( $this->runCondition() );

		$this->captureShieldEvents();
		$this->runFirewallResponse();

		$this->assertSame( [], $this->getCapturedEventsByKey( 'firewall_offense' ) );
		$events = $this->getCapturedEventsByKey( 'firewall_hit' );
		$this->assertCount( 1, $events );
		$this->assertSame( 0, (int)( $events[ 0 ][ 'meta' ][ 'offense_count' ] ?? -1 ) );
	}

	/**
	 * The first compile after the upgrade carries the whitelisted parameters over, so the first request never runs
	 * without them. Nothing else carries over: a category switched off in the old firewall leaves every rule on our
	 * action.
	 */
	public function test_the_old_whitelist_carries_over_once_before_the_first_compile() :void {
		$con = $this->requireController();
		$con->opts
			->optSet( 'fw_rules_state', [] )
			->optSet( 'fw_rule_overrides', [] )
			->optSet( 'fw_rule_allows', [] )
			->optSet( 'block_sql_queries', 'N' )
			->optSet( 'block_dir_traversal', 'Y' )
			->optSet( 'page_params_whitelist', [ '/products,unsafe_param' ] );

		( new FirewallRulesCon() )->compile();
		( new FirewallRulesCon() )->compile();

		$this->assertSame( [], $con->opts->optGet( 'fw_rule_overrides' ) );
		$this->assertSame(
			[ [ 'rule' => 0, 'path' => '/products', 'param' => 'unsafe_param', 'legacy' => true ] ],
			$con->opts->optGet( 'fw_rule_allows' )
		);
	}

	public function test_a_carried_over_allow_matches_as_the_old_firewall_did() :void {
		$this->installRules( [], [ [ 'rule' => 0, 'path' => 'products', 'param' => 'unsafe_param', 'legacy' => true ] ] );

		$this->resetFirewallRequestState( '/shop/products', [ 'Unsafe_Param' => FirewallRulesFixture::SQLI_SENTINEL ] );
		$this->assertFalse( $this->runCondition() );

		$this->resetFirewallRequestState( '/support', [ 'unsafe_param' => FirewallRulesFixture::SQLI_SENTINEL ] );
		$this->assertTrue( $this->runCondition() );
	}

	public function test_custom_path_firewall_composes_one_native_event_with_custom_audit_contract() :void {
		$this->resetFirewallRequestState( '/private-area' );
		$rule = $this->customFirewallRule();

		$this->assertTrue( ( new ProcessConditions( $rule->conditions ) )
			->setThisRequest( $this->requireController()->this_req )
			->process() );

		$eventResponses = \array_values( \array_filter(
			$rule->responses,
			static fn( array $response ) :bool => ( $response[ 'response' ] ?? '' ) === Responses\EventFire::class
				&& ( $response[ 'params' ][ 'event' ] ?? '' ) === 'firewall_block'
		) );
		$this->assertCount( 1, $eventResponses );
		$this->assertNotEmpty( \array_filter(
			$rule->responses,
			static fn( array $response ) :bool => ( $response[ 'response' ] ?? '' ) === Responses\FirewallBlock::class
		) );

		$eventOnlyRule = ( new RuleVO() )->applyFromArray( [
			'slug'                    => 'test_custom_firewall_event_contract',
			'name'                    => 'Test Custom Firewall Event Contract',
			'conditions'              => fn() => true,
			'responses'               => [ $eventResponses[ 0 ] ],
			'immediate_exec_response' => true,
		] );
		$this->captureShieldEvents();
		( new ResponseProcessor( $eventOnlyRule ) )
			->setThisRequest( $this->requireController()->this_req )
			->run();

		$events = $this->getCapturedEventsByKey( 'firewall_block' );
		$this->assertCount( 1, $events );
		$expected = [
			'name'  => 'custom_path_firewall',
			'term'  => '/private-area',
			'param' => 'path',
			'value' => '/private-area',
			'scan'  => 'custom_rule',
			'type'  => EnumMatchTypes::MATCH_TYPE_EQUALS,
		];
		$this->assertEquals( $expected, \array_intersect_key( $events[ 0 ][ 'meta' ][ 'audit_params' ] ?? [], $expected ) );
		$this->assertSame( 1, (int)( $events[ 0 ][ 'meta' ][ 'offense_count' ] ?? 0 ) );
		$this->assertFalse( (bool)( $events[ 0 ][ 'meta' ][ 'block' ] ?? true ) );
	}

	private function customFirewallRule() :RuleVO {
		return ( new BuildRuleFromForm( ( new RuleFormBuilderVO() )->applyFromArray( [
			'name'             => 'custom_path_firewall',
			'description'      => 'Custom path firewall description',
			'conditions_logic' => EnumLogic::LOGIC_AND,
			'conditions'       => [
				[
					'value'  => MatchRequestPath::Slug(),
					'invert' => [ 'value' => EnumLogic::LOGIC_ASIS ],
					'params' => [
						[
							'name'       => 'match_type',
							'value'      => EnumMatchTypes::MATCH_TYPE_EQUALS,
							'param_type' => EnumParameters::TYPE_ENUM,
						],
						[
							'name'       => 'match_path',
							'value'      => '/private-area',
							'param_type' => EnumParameters::TYPE_STRING,
						],
					],
				],
			],
			'checks'           => [
				'checkbox_auto_include_bypass' => [ 'value' => 'Y' ],
			],
			'responses'        => [
				[
					'value'  => Responses\FirewallBlock::Slug(),
					'params' => [],
				],
			],
		] ) ) )->build();
	}
}
