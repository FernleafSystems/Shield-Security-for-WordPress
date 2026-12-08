<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	Admin\FixButton,
	NetworkOption,
	Schema
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\{
	FirewallRulesFixture,
	RuntimeTestState,
	TestDataFactory
};

/**
 * The Firewall Rules page and the activity log's Fix button: the fixture rule set stands in for a downloaded one, with
 * no choices made, and one Block row in the activity log for its SQLi rule.
 * @phpstan-type FixtureState array{
 *   options_snapshot:array<string,mixed>,
 *   download:mixed,
 *   activity_log_ids:list<int>,
 *   request_log_ids:list<int>,
 *   created_ip_ids:list<int>
 * }
 */
class FirewallRulesFixtureBuilder {

	private const OPTION_KEYS = [
		'fw_rule_overrides',
		'fw_rule_allows',
		'fw_rules_state',
	];

	private const REQUIRED_DB_KEYS = [
		'ips',
		'req_logs',
		'activity_logs',
		'activity_logs_meta',
	];

	private const IP = '203.0.113.77';

	private const PATH = '/fixture/firewall-form';

	private const ARG = 'fixture_field';

	/**
	 * The rule name the Block row recorded, a sentinel the spec finds the row by.
	 */
	private const NAME = 'fwrfixture-sqli-rule';

	/**
	 * @return array{contract:array<string,mixed>,state:FixtureState}
	 */
	public function seed() :array {
		RuntimeTestState::loginAsSecurityAdmin();
		RuntimeTestState::ensureDb( self::REQUIRED_DB_KEYS );
		$con = RuntimeTestState::controller();
		$downloadKey = $con->prefix( 'fw_rules_download' );

		$state = [
			'options_snapshot' => RuntimeTestState::snapshotOptions( self::OPTION_KEYS ),
			'download'         => NetworkOption::get( $downloadKey ),
			'activity_log_ids' => [],
			'request_log_ids'  => [],
			'created_ip_ids'   => [],
		];

		try {
			$con->opts
				->optSet( 'fw_rule_overrides', [] )
				->optSet( 'fw_rule_allows', [] )
				->optSet( 'fw_rules_state', [] )
				->store();
			NetworkOption::set( $downloadKey, [
				'schema'  => Schema::VERSION,
				'payload' => (string)\wp_json_encode( FirewallRulesFixture::payload() ),
			] );

			$ipExisted = $this->findIpId() > 0;
			$logId = TestDataFactory::insertActivityLog( 'firewall_block', self::IP );
			$state[ 'activity_log_ids' ][] = $logId;
			$log = $con->db_con->activity_logs->getQuerySelector()->byId( $logId );
			$state[ 'request_log_ids' ][] = (int)( $log->req_ref ?? 0 );
			if ( !$ipExisted && $this->findIpId() > 0 ) {
				$state[ 'created_ip_ids' ][] = $this->findIpId();
			}
			foreach ( [
				'name'     => self::NAME,
				'term'     => FirewallRulesFixture::SQLI_SENTINEL,
				'param'    => self::ARG,
				'arg'      => self::ARG,
				'value'    => FirewallRulesFixture::SQLI_SENTINEL,
				'scan'     => 'sqli',
				'type'     => 'regex',
				'rule_id'  => (string)FirewallRulesFixture::SQLI,
				'action'   => 'block',
				'visitor'  => 'anon',
				'path'     => self::PATH,
				'others'   => '',
				'captcha'  => 'none',
				'standing' => 'normal',
			] as $key => $value ) {
				TestDataFactory::insertActivityLogMeta( $logId, $key, $value );
			}

			return [
				'contract' => [
					'route'     => [
						'nav'     => PluginNavs::NAV_RULES,
						'nav_sub' => PluginNavs::SUBNAV_RULES_FIREWALL,
					],
					'log_route' => [
						'nav'     => PluginNavs::NAV_ACTIVITY,
						'nav_sub' => PluginNavs::SUBNAV_LOGS,
					],
					'rule_id'   => FirewallRulesFixture::SQLI,
					'log_id'    => $logId,
					'path'      => self::PATH,
					'arg'       => self::ARG,
					'name'      => self::NAME,
					'badges'    => FixButton::badges(),
				],
				'state'    => $state,
			];
		}
		catch ( \Throwable $throwable ) {
			$this->cleanup( $state );
			throw $throwable;
		}
	}

	/**
	 * @param array<string,mixed> $state
	 */
	public function inspect( array $state ) :array {
		$opts = RuntimeTestState::controller()->opts;
		return [
			'overrides' => \array_map( 'strval', $opts->optGet( 'fw_rule_overrides' ) ),
			'allows'    => \array_map( fn( array $allow ) => \array_diff_key( $allow, [ 'at' => 1, 'by' => 1 ] ),
				\array_values( \array_filter( $opts->optGet( 'fw_rule_allows' ), 'is_array' ) ) ),
		];
	}

	/**
	 * @param array<string,mixed> $state
	 */
	public function cleanup( array $state ) :void {
		RuntimeTestState::ensureDb( self::REQUIRED_DB_KEYS );
		$con = RuntimeTestState::controller();

		foreach ( $state[ 'activity_log_ids' ] ?? [] as $id ) {
			if ( (int)$id > 0 ) {
				$con->db_con->activity_logs->getQueryDeleter()->deleteById( (int)$id );
			}
		}
		foreach ( $state[ 'request_log_ids' ] ?? [] as $id ) {
			if ( (int)$id > 0 ) {
				$con->db_con->req_logs->getQueryDeleter()->deleteById( (int)$id );
			}
		}
		foreach ( $state[ 'created_ip_ids' ] ?? [] as $id ) {
			if ( (int)$id > 0 ) {
				$con->db_con->ips->getQueryDeleter()->deleteById( (int)$id );
			}
		}

		$downloadKey = $con->prefix( 'fw_rules_download' );
		$download = $state[ 'download' ] ?? false;
		$download === false ? NetworkOption::delete( $downloadKey ) : NetworkOption::set( $downloadKey, $download );
		RuntimeTestState::restoreOptions( \is_array( $state[ 'options_snapshot' ] ?? null ) ? $state[ 'options_snapshot' ] : [] );

		\wp_set_current_user( 0 );
		$con->this_req->is_security_admin = false;
	}

	private function findIpId() :int {
		$record = RuntimeTestState::controller()->db_con->ips
			->getQuerySelector()
			->filterByIPHuman( self::IP )
			->setNoOrderBy()
			->first();
		return $record === null ? 0 : (int)$record->id;
	}
}
