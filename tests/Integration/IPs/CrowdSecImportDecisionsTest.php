<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\IPs;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Decisions\ImportDecisions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

class CrowdSecImportDecisionsTest extends ShieldIntegrationTestCase {

	private const LAST_SUCCESS = 12345;

	private const LAST_COUNTS = [
		'received'   => 10,
		'rejected'   => 1,
		'duplicates' => 2,
		'existing'   => 4,
		'renewed'    => 1,
		'inserted'   => 3,
		'removed'    => 2,
	];

	private array $options;

	private array $attempts = [];

	private string $body = '{"new":[{"scope":"ip","decisions":[{"value":"192.0.2.1","duration":"166h"}]}]}';

	private int $status = 200;

	public function set_up() {
		parent::set_up();
		$this->options = $this->snapshotSelectedOptions( [ 'crowdsec_cfg' ] );
		$this->requireDb( 'ips' );
		$this->requireDb( 'ip_rules' );
		$cs = $this->requireController()->comps->crowdsec;
		$cfg = $cs->cfg();
		$cfg->decisions_updated_at = self::LAST_SUCCESS;
		$cfg->decisions_ip_counts = self::LAST_COUNTS;
		$cfg->decisions_update_attempt_at = 0;
		$cs->storeCfg( $cfg );

		add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $cs ) {
			$response = new \WpOrg\Requests\Response();
			$response->status_code = 200;
			switch ( wp_parse_url( $url, PHP_URL_PATH ) ) {
				case '/v3/watchers':
				case '/v3/metrics':
					$response->body = '{}';
					break;
				case '/v3/watchers/login':
					$response->body = '{"token":"test-token"}';
					break;
				case '/v3/decisions/stream':
					$this->attempts[] = $cs->cfg()->decisions_update_attempt_at;
					$response->status_code = $this->status;
					$response->body = $this->body;
					break;
				default:
					return new \WP_Error( 'unexpected_request' );
			}
			return [ 'http_response' => new \WP_HTTP_Requests_Response( $response ) ];
		}, 10, 3 );
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->options );
		parent::tear_down();
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'failedStreams' )]
	public function test_failure_records_attempt_before_download_and_gates_retry( int $status, string $body ) :void {
		$this->status = $status;
		$this->body = $body;
		$start = Services::Request()->ts();
		( new ImportDecisions() )->execute();
		( new ImportDecisions() )->execute();

		$cfg = $this->requireController()->comps->crowdsec->cfg();
		$this->assertGreaterThanOrEqual( $start, $cfg->decisions_update_attempt_at );
		$this->assertSame( [ $cfg->decisions_update_attempt_at ], $this->attempts );
		$this->assertSame( self::LAST_SUCCESS, $cfg->decisions_updated_at );
		$this->assertSame( self::LAST_COUNTS, $cfg->decisions_ip_counts );
	}

	public static function failedStreams() :array {
		return [
			'client exception' => [ 503, '{"message":"unavailable"}' ],
			'muted HTTP error' => [ 404, '' ],
			'empty body'       => [ 200, '' ],
			'null body'        => [ 200, 'null' ],
			'scalar JSON'      => [ 200, 'true' ],
			'zero body'        => [ 200, '0' ],
			'wrong envelope'   => [ 200, '{"message":"unavailable"}' ],
			'processor error'  => [ 200, '{"new":"invalid"}' ],
		];
	}

	public function test_success_counts_ip_decisions_and_affected_rules_separately() :void {
		$rules = $this->requireDb( 'ip_rules' );
		foreach ( [ '11.0.0.1', '192.0.2.2', '192.0.2.3' ] as $ip ) {
			$rules->getQueryUpdater()->updateById( TestDataFactory::insertCrowdsecBlock( $ip ), [
				'expires_at' => Services::Request()->ts() + 4*DAY_IN_SECONDS,
			] );
		}
		TestDataFactory::insertBypass( '192.0.2.3' );
		$this->body = \json_encode( [
			'new'     => [
				[ 'scope' => 'range', 'decisions' => [ [ 'value' => '11.0.0.0/24', 'duration' => '166h' ] ] ],
				[ 'scope' => 'ip', 'decisions' => [
					[ 'value' => '2001:db8::1', 'duration' => '120h' ],
					[ 'value' => '192.0.2.2', 'duration' => '166h' ],
					[ 'value' => '192.0.2.3', 'duration' => '166h' ],
					[ 'value' => '192.0.2.4', 'duration' => '1h' ],
					null,
				] ],
				[ 'scope' => 'ip', 'decisions' => [
					[ 'value' => '2001:0DB8:0:0:0:0:0:1', 'duration' => '166h' ],
				] ],
			],
			'deleted' => [ [ 'scope' => 'ip', 'decisions' => [ '11.0.0.1', '11.0.0.2' ] ] ],
		] );
		$this->captureShieldEvents();
		$start = Services::Request()->ts();
		( new ImportDecisions() )->execute();

		$cfg = $this->requireController()->comps->crowdsec->cfg();
		$this->assertGreaterThanOrEqual( $start, $cfg->decisions_updated_at );
		$this->assertSame( [
			'received'   => 6,
			'rejected'   => 2,
			'duplicates' => 1,
			'existing'   => 2,
			'renewed'    => 1,
			'inserted'   => 1,
			'removed'    => 1,
		], $cfg->decisions_ip_counts );
		$events = $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' );
		$this->assertCount( 1, $events );
		$params = $events[ 0 ][ 'meta' ][ 'audit_params' ];
		$this->assertSame( 1, $params[ 'count_new' ] );
		$this->assertSame( 1, $params[ 'count_deleted' ] );
	}

	public function test_direct_debug_import_does_not_write_cron_timestamps() :void {
		$this->assertTrue( ( new ImportDecisions() )->runImport() );

		$cfg = $this->requireController()->comps->crowdsec->cfg();
		$this->assertSame( 0, $cfg->decisions_update_attempt_at );
		$this->assertSame( self::LAST_SUCCESS, $cfg->decisions_updated_at );
		$this->assertSame( self::LAST_COUNTS, $cfg->decisions_ip_counts );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'emptyStreams' )]
	public function test_successful_no_op_advances_last_success_without_an_event( string $body, int $rejected ) :void {
		$this->body = $body;
		$this->captureShieldEvents();
		$start = Services::Request()->ts();
		( new ImportDecisions() )->execute();

		$cfg = $this->requireController()->comps->crowdsec->cfg();
		$this->assertGreaterThanOrEqual( $start, $cfg->decisions_updated_at );
		$expected = \array_fill_keys( \array_keys( self::LAST_COUNTS ), 0 );
		$expected[ 'received' ] = $expected[ 'rejected' ] = $rejected;
		$this->assertSame( $expected, $cfg->decisions_ip_counts );
		$this->assertEmpty( $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' ) );
	}

	public static function emptyStreams() :array {
		return [
			'null groups'           => [ '{"new":null,"deleted":null}', 0 ],
			'empty groups'          => [ '{"new":[],"deleted":[]}', 0 ],
			'rejected decision'     => [ '{"new":[{"scope":"ip","decisions":[{"value":"192.0.2.1","duration":"1h"}]}]}', 1 ],
		];
	}

	public function test_failed_rule_insert_preserves_success_and_does_not_report_new_rules() :void {
		$table = $this->requireDb( 'ip_rules' )->getTable();
		$this->captureShieldEvents();
		$blocked = false;
		add_filter( 'query', static function ( $sql ) use ( $table, &$blocked ) {
			if ( \stripos( $sql, "INSERT INTO `{$table}`" ) === 0 ) {
				$blocked = true;
				return '';
			}
			return $sql;
		} );
		( new ImportDecisions() )->execute();

		$this->assertTrue( $blocked );
		$cfg = $this->requireController()->comps->crowdsec->cfg();
		$this->assertSame( self::LAST_SUCCESS, $cfg->decisions_updated_at );
		$this->assertSame( self::LAST_COUNTS, $cfg->decisions_ip_counts );
		$this->assertEmpty( $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' ) );
	}

	public function test_deleting_an_ip_without_a_crowdsec_rule_is_a_successful_no_op() :void {
		TestDataFactory::insertManualBlock( '11.0.0.1' );
		$this->body = '{"deleted":[{"scope":"ip","decisions":["11.0.0.1"]}]}';
		$this->captureShieldEvents();
		$start = Services::Request()->ts();
		( new ImportDecisions() )->execute();

		$cfg = $this->requireController()->comps->crowdsec->cfg();
		$this->assertGreaterThanOrEqual( $start, $cfg->decisions_updated_at );
		$this->assertSame( 0, $cfg->decisions_ip_counts[ 'removed' ] );
		$this->assertEmpty( $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' ) );
	}
}
