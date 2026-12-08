<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Components\CompCons;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	Inspector,
	NetworkOption,
	RuleChange,
	RuleSetStore,
	Schema
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\FirewallRulesCon;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\{
	FirewallRulesFixture,
	TestDataFactory
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * A site admin's changes to the firewall rules: each is saved so the next request runs with it, written to the
 * activity log, and, when ticked as a false positive, queued for the Shield team.
 */
class FirewallRuleChangeIntegrationTest extends ShieldIntegrationTestCase {

	private const SQLI = FirewallRulesFixture::SQLI;

	private array $events = [];

	private array $originalOptions = [];

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'ips' );
		$this->requireDb( 'req_logs' );
		$this->requireDb( 'activity_logs' );
		$this->requireDb( 'activity_logs_meta' );
		$this->originalOptions = $this->snapshotSelectedOptions( [ 'fw_rule_overrides', 'fw_rule_allows', 'fw_rules_state' ] );
		$this->requireController()->opts
			->optSet( 'fw_rule_overrides', [] )
			->optSet( 'fw_rule_allows', [] )
			->optSet( 'fw_rules_state', [] );
		// The fixture set stands in for a downloaded one.
		NetworkOption::set( self::con()->prefix( 'fw_rules_download' ), [
			'schema'  => Schema::VERSION,
			'payload' => (string)\wp_json_encode( FirewallRulesFixture::payload() ),
		] );
		$this->events = [];
		add_action( 'shield/event', [ $this, 'captureEvent' ], 10, 2 );
	}

	public function tear_down() {
		remove_action( 'shield/event', [ $this, 'captureEvent' ], 10 );
		( new RuleSetStore() )->clear();
		$this->restoreSelectedOptions( $this->originalOptions );
		parent::tear_down();
	}

	public function captureEvent( string $event, array $meta ) :void {
		if ( $event === 'firewall_rule_changed' ) {
			$this->events[] = $meta[ 'audit_params' ];
		}
	}

	public function test_a_parameter_allow_stops_the_rule_for_that_parameter_on_that_page_only() :void {
		$logId = $this->blockRow( '/search', 'q' );

		( new RuleChange() )->fixFromLog( $logId, 'allow_param', false );

		$this->assertSame( [ [ 'rule' => self::SQLI, 'path' => '/search', 'param' => 'q' ] ], $this->allows() );
		$this->assertSame( 'allow_param', $this->events[ 0 ][ 'change' ] );
		$this->assertSame( 'N', $this->events[ 0 ][ 'false_positive' ] );
		$this->assertSame( '', $this->inspect( '/search', [ 'q' => 'sqlisentinel' ] ) );
		$this->assertSame( 'block', $this->inspect( '/search', [ 'x' => 'sqlisentinel' ] ) );
		$this->assertSame( 'block', $this->inspect( '/other', [ 'q' => 'sqlisentinel' ] ) );

		( new RuleChange() )->fixFromLog( $logId, 'allow_param', false );
		$this->assertCount( 1, self::con()->opts->optGet( 'fw_rule_allows' ) );
	}

	public function test_a_page_allow_stops_the_rule_on_that_page_and_can_be_removed() :void {
		( new RuleChange() )->fixFromLog( $this->blockRow( '/search', 'q' ), 'allow_page', false );

		$allow = [ 'rule' => self::SQLI, 'path' => '/search', 'page' => true ];
		$this->assertSame( [ $allow ], $this->allows() );
		$this->assertSame( '', $this->inspect( '/search', [ 'x' => 'sqlisentinel' ] ) );

		( new RuleChange() )->removeAllow( $allow );
		$this->assertSame( [], self::con()->opts->optGet( 'fw_rule_allows' ) );
		$this->assertSame( 'allow_removed', $this->events[ 1 ][ 'change' ] );
		$this->assertSame( 'block', $this->inspect( '/search', [ 'x' => 'sqlisentinel' ] ) );
	}

	public function test_a_rule_set_to_log_or_back_to_its_default() :void {
		( new RuleChange() )->fixFromLog( $this->blockRow( '/search', 'q' ), 'log', false );
		$this->assertSame( [ (string)self::SQLI => 'log' ], \array_map( 'strval', self::con()->opts->optGet( 'fw_rule_overrides' ) ) );
		$this->assertSame( 'log', $this->inspect( '/any', [ 'q' => 'sqlisentinel' ] ) );
		$this->assertSame( [ 'action', 'log' ], [ $this->events[ 0 ][ 'change' ], $this->events[ 0 ][ 'action' ] ] );

		( new RuleChange() )->setAction( self::SQLI, '' );
		$this->assertSame( [], self::con()->opts->optGet( 'fw_rule_overrides' ) );
		$this->assertSame( 'action_reset', $this->events[ 1 ][ 'change' ] );
		$this->assertSame( 'block', $this->inspect( '/any', [ 'q' => 'sqlisentinel' ] ) );
	}

	/**
	 * A tick is the consent for that one report, whatever the Firewall Rule Reports setting. The report names the place as day
	 * reports do, with its last 30 days.
	 */
	public function test_a_false_positive_is_queued_with_the_place_reduced() :void {
		$this->blockRow( '/my-account/jane', 'password', 'editor' );
		$logId = $this->blockRow( '/my-account/jane', 'password' );
		// Other places, newer, aren't counted.
		$this->blockRow( '/my-account/jane', 'email', 'editor' );
		$this->blockRow( '/checkout', 'password', 'editor' );

		( new RuleChange() )->fixFromLog( $logId, 'none', true );

		$pending = self::con()->opts->optGet( 'fw_rules_state' )[ 'fp_pending' ];
		$this->assertCount( 1, $pending );
		$this->assertSame( [ 1, self::con()->cfg->version(), FirewallRulesFixture::payload()[ 'sequence' ] ],
			[ $pending[ 0 ][ 'format' ], $pending[ 0 ][ 'plugin' ], $pending[ 0 ][ 'sequence' ] ] );
		$report = $pending[ 0 ][ 'report' ];
		$this->assertMatchesRegularExpression( '#^[0-9a-f]{16}$#', $report[ 'id' ] );
		unset( $report[ 'id' ], $report[ 'at' ] );
		$this->assertSame( [
			'rule'        => self::SQLI,
			'change'      => 'none',
			'action'      => null,
			'path'        => '{page}',
			'param'       => 'password',
			'requests30d' => 2,
			'trusted30d'  => 1,
		], $report );
		$this->assertSame( [], self::con()->opts->optGet( 'fw_rule_allows' ) );
		$this->assertSame( [ 'none', 'Y' ], [ $this->events[ 0 ][ 'change' ], $this->events[ 0 ][ 'false_positive' ] ] );
	}

	public function test_changes_that_cannot_apply_are_refused_and_change_nothing() :void {
		$change = new RuleChange();
		$refused = [
			fn() => $change->fixFromLog( TestDataFactory::insertActivityLog( 'login_success' ), 'allow_page', false ),
			fn() => $change->fixFromLog( $this->blockRow( '/search', 'q', 'anon', '123' ), 'allow_page', false ),
			fn() => $change->fixFromLog( $this->blockRow( '/search', '' ), 'allow_param', false ),
			fn() => $change->fixFromLog( $this->blockRow( '/search', 'q' ), 'none', false ),
			fn() => $change->setAction( self::SQLI, 'explode' ),
			fn() => $change->removeAllow( [ 'rule' => self::SQLI, 'path' => '/nowhere', 'param' => 'q' ] ),
		];
		foreach ( $refused as $i => $attempt ) {
			try {
				$attempt();
				$this->fail( 'Expected change '.$i.' to be refused.' );
			}
			catch ( \InvalidArgumentException $e ) {
			}
		}
		$this->assertSame( [], self::con()->opts->optGet( 'fw_rule_allows' ) );
		$this->assertSame( [], self::con()->opts->optGet( 'fw_rule_overrides' ) );
		$this->assertSame( [], $this->events );
	}

	/**
	 * The site's allows, each checked for when and by whom it was made, and shown without those.
	 */
	private function allows() :array {
		return \array_map( function ( array $allow ) {
			$this->assertIsInt( $allow[ 'at' ] );
			$this->assertIsString( $allow[ 'by' ] );
			unset( $allow[ 'at' ], $allow[ 'by' ] );
			return $allow;
		}, self::con()->opts->optGet( 'fw_rule_allows' ) );
	}

	private function blockRow( string $path, string $arg, string $visitor = 'anon', ?string $rule = null ) :int {
		$logId = TestDataFactory::insertActivityLog( 'firewall_block' );
		$meta = [
			'rule_id'  => $rule ?? (string)self::SQLI,
			'action'   => 'block',
			'path'     => $path,
			'param'    => $arg,
			'arg'      => $arg,
			'visitor'  => $visitor,
			'captcha'  => 'none',
			'standing' => 'normal',
		];
		foreach ( $meta as $key => $value ) {
			TestDataFactory::insertActivityLogMeta( $logId, $key, $value );
		}
		return $logId;
	}

	private function inspect( string $path, array $args ) :string {
		$request = [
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
		return ( new Inspector( ( new FirewallRulesCon() )->compile(), fn() => 'anon' ) )->inspect( $request )->action;
	}
}
