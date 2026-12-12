<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\DBs;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\ReqLogs\LoadRequestLogs;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class LoadRequestLogsPagingTest extends ShieldIntegrationTestCase {

	private const IP_A = '203.0.113.71';
	private const IP_B = '203.0.113.72';

	/**
	 * @var array<int, array{ip:string, created_at:int}> request ID => what was logged
	 */
	private array $logged = [];

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'req_logs' );
		$this->requireDb( 'ips' );

		// Several requests share each timestamp, so only the ID tie-break gives one stable order.
		$ts = \time() - 1000;
		foreach ( [ 0, 0, 0, 5, 5, 9, 9, 9, 9, 12 ] as $i => $secondsLater ) {
			$ip = $i%3 === 0 ? self::IP_B : self::IP_A;
			$id = TestDataFactory::insertRequestLog( $ip, [ 'created_at' => $ts + $secondsLater, 'code' => $i%2 === 0 ? 404 : 200 ] );
			$this->logged[ $id ] = [ 'ip' => $ip, 'created_at' => $ts + $secondsLater ];
		}
	}

	public function test_pages_cover_every_request_once_newest_first() :void {
		$expected = $this->expectedOrder( \array_keys( $this->logged ) );

		$seen = [];
		for ( $offset = 0 ; $offset < \count( $expected ) + 3 ; $offset += 3 ) {
			$loader = $this->loaderForTheseLogs();
			$loader->limit = 3;
			$loader->offset = $offset;
			$loader->order_by = 'created_at';
			$loader->order_dir = 'DESC';
			foreach ( $loader->select() as $id => $record ) {
				$seen[] = $id;
				$this->assertSame( $this->logged[ $id ][ 'ip' ], $record->ip );
			}
		}

		$this->assertSame( $expected, $seen );
	}

	public function test_count_matches_rows_with_and_without_ip_and_column_filters() :void {
		$loader = $this->loaderForTheseLogs();
		$this->assertSame( \count( $this->logged ), $loader->countAll() );

		$loader = $this->loaderForTheseLogs();
		$loader->setIP( self::IP_B );
		$expectedB = \array_keys( \array_filter( $this->logged, fn( $l ) => $l[ 'ip' ] === self::IP_B ) );
		$this->assertSame( \count( $expectedB ), $loader->countAll() );
		$loader->order_by = 'created_at';
		$loader->limit = 100;
		$this->assertSame( $this->expectedOrder( $expectedB ), \array_keys( $loader->select() ) );

		$loader = $this->loaderForTheseLogs();
		$loader->wheres = \array_merge( $loader->wheres, [ '`req`.`code` IN (404)' ] );
		$loader->order_by = 'created_at';
		$loader->limit = 100;
		$this->assertSame( 5, $loader->countAll() );
		$this->assertCount( 5, $loader->select() );
	}

	private function loaderForTheseLogs() :LoadRequestLogs {
		$loader = new LoadRequestLogs();
		$loader->wheres = [ \sprintf( '`req`.`id` IN (%s)', \implode( ',', \array_keys( $this->logged ) ) ) ];
		return $loader;
	}

	/**
	 * @param int[] $ids
	 * @return int[]
	 */
	private function expectedOrder( array $ids ) :array {
		\usort( $ids, fn( int $a, int $b ) => [ $this->logged[ $b ][ 'created_at' ], $b ] <=> [ $this->logged[ $a ][ 'created_at' ], $a ] );
		return $ids;
	}
}
