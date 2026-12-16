<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\IPs;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Decisions\ImportDecisions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

class CrowdSecImportDecisionsTest extends ShieldIntegrationTestCase {

	private const LAST_SUCCESS = 12345;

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

	/** @dataProvider failedStreams */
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

	public function test_success_records_the_import_and_counts_the_inserted_rule() :void {
		$this->captureShieldEvents();
		$start = Services::Request()->ts();
		( new ImportDecisions() )->execute();

		$cfg = $this->requireController()->comps->crowdsec->cfg();
		$this->assertGreaterThanOrEqual( $start, $cfg->decisions_updated_at );
		$events = $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' );
		$this->assertCount( 1, $events );
		$this->assertSame( 1, $events[ 0 ][ 'meta' ][ 'audit_params' ][ 'count_new' ] );
	}

	public function test_direct_debug_import_does_not_write_cron_timestamps() :void {
		$this->assertTrue( ( new ImportDecisions() )->runImport() );

		$cfg = $this->requireController()->comps->crowdsec->cfg();
		$this->assertSame( 0, $cfg->decisions_update_attempt_at );
		$this->assertSame( self::LAST_SUCCESS, $cfg->decisions_updated_at );
	}

	/** @dataProvider emptyStreams */
	public function test_successful_no_op_advances_last_success_without_an_event( string $body ) :void {
		$this->body = $body;
		$this->captureShieldEvents();
		$start = Services::Request()->ts();
		( new ImportDecisions() )->execute();

		$this->assertGreaterThanOrEqual( $start, $this->requireController()->comps->crowdsec->cfg()->decisions_updated_at );
		$this->assertEmpty( $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' ) );
	}

	public static function emptyStreams() :array {
		return [
			'null groups'           => [ '{"new":null,"deleted":null}' ],
			'empty groups'          => [ '{"new":[],"deleted":[]}' ],
			'rejected decision'     => [ '{"new":[{"scope":"ip","decisions":[{"value":"192.0.2.1","duration":"1h"}]}]}' ],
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
		$this->assertSame( self::LAST_SUCCESS, $this->requireController()->comps->crowdsec->cfg()->decisions_updated_at );
		$this->assertEmpty( $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' ) );
	}

	public function test_deleting_an_ip_without_a_crowdsec_rule_is_a_successful_no_op() :void {
		TestDataFactory::insertManualBlock( '11.0.0.1' );
		$this->body = '{"deleted":[{"scope":"ip","decisions":["11.0.0.1"]}]}';
		$this->captureShieldEvents();
		$start = Services::Request()->ts();
		( new ImportDecisions() )->execute();

		$this->assertGreaterThanOrEqual( $start, $this->requireController()->comps->crowdsec->cfg()->decisions_updated_at );
		$this->assertEmpty( $this->getCapturedEventsByKey( 'crowdsec_decisions_acquired' ) );
	}
}
