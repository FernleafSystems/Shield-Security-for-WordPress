<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\DBs;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\BotSignal\Ops\Handler;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

class BotSignalCrudTest extends ShieldIntegrationTestCase {

	public static function upgradeScenarios() :array {
		return [
			'normal'                         => [ '', '', true ],
			'columns in a different order'   => [ '', 'MODIFY auth_at INT UNSIGNED NOT NULL DEFAULT 0 AFTER bypass_at', true ],
			'column removal blocked'         => [ 'alter', '', true ],
			'required column missing'        => [ 'alter', 'DROP COLUMN notbot_at', false ],
			'unexpected extra column'        => [ 'alter', 'ADD COLUMN unexpected INT DEFAULT 0', false ],
			'unreadable schema'              => [ 'describe', '', false ],
			'failed verification after drop' => [ 'recheck', '', false ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'upgradeScenarios' )]
	#[\PHPUnit\Framework\Attributes\Group( 'database-transaction-exception' )]
	public function test_upgrade_preserves_signal_history( string $failure, string $otherChange, bool $expectedReady ) :void {
		$this->requireDb( 'bot_signals' );
		$schema = $this->requireController()->db_con->bot_signals->getTableSchema();
		$definition = $schema->getRawData();
		$definition[ 'slug' ] .= '_upgrade_'.\wp_rand();
		$handler = new Handler( $definition );
		$table = $handler->getTable();
		global $wpdb;

		$this->runWithPersistentDatabaseMutation(
			function () use ( $wpdb, $table, $schema, $handler, $failure, $otherChange, $expectedReady ) :void {
				$this->assertNotFalse( $wpdb->query( "CREATE TABLE `{$table}` LIKE `{$schema->table}`" ) );
				$this->assertNotFalse( $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN snsent_at INT UNSIGNED NOT NULL DEFAULT 0 AFTER bypass_at" ) );
				if ( $otherChange !== '' ) {
					$this->assertNotFalse( $wpdb->query( "ALTER TABLE `{$table}` {$otherChange}" ) );
				}
				$this->assertSame( 1, $wpdb->insert( $table, [ 'ip_ref' => 1, 'auth_at' => 123, 'snsent_at' => 456 ] ) );

				Services::WpDb()->clearResultShowTables();
				$this->runSchemaCheck( $handler, $failure );
				$this->assertSame( 123, (int)$wpdb->get_var( "SELECT auth_at FROM `{$table}` WHERE ip_ref = 1" ) );
				$this->assertSame( $expectedReady, $handler->isReady() );
				$this->assertSame(
					\in_array( $failure, [ 'alter', 'describe' ], true ),
					\in_array( 'snsent_at', Services::WpDb()->getColumnsForTable( $table ), true )
				);

				if ( $failure !== '' ) {
					$retry = new Handler( $handler->getTableSchema()->getRawData() );
					$this->runSchemaCheck( $retry );
					$this->assertTrue( $retry->isReady() );
					$this->assertNotContains( 'snsent_at', Services::WpDb()->getColumnsForTable( $table ) );
					$this->assertSame( 123, (int)$wpdb->get_var( "SELECT auth_at FROM `{$table}` WHERE ip_ref = 1" ) );
				}
			},
			static function () use ( $handler ) :void {
				$handler->tableDelete();
			}
		);
	}

	private function runSchemaCheck( Handler $handler, string $failure = '' ) :void {
		global $wpdb;
		$table = $handler->getTable();
		$reads = 0;
		$filter = function ( string $sql ) use ( $wpdb, $failure, $table, &$reads ) :string {
			if ( \str_contains( $sql, $table ) ) {
				// Catch a destructive attempt even if the database would reject it.
				$this->assertDoesNotMatchRegularExpression( '/^\s*(?:DROP\s+(?:TEMPORARY\s+)?TABLE|TRUNCATE)\b/i', $sql );
				if ( \stripos( $sql, 'ALTER TABLE' ) === 0 ) {
					$this->assertNotSame( 'describe', $failure, 'Cannot alter a table without knowing its columns.' );
					if ( $failure === 'alter' ) {
						return '';
					}
				}
				if ( \stripos( $sql, 'DESCRIBE' ) === 0 ) {
					++$reads;
					if ( $failure === 'describe' || ( $failure === 'recheck' && $reads === 2 ) ) {
						// Cancelling here bypasses wpdb's normal flush before a failed query.
						$wpdb->flush();
						return '';
					}
				}
			}
			return $sql;
		};
		\add_filter( 'query', $filter );
		try {
			$handler->execute();
		}
		finally {
			\remove_filter( 'query', $filter );
		}
	}

	public function test_insert_and_retrieve_signal() {
		$this->requireDb( 'bot_signals' );
		$this->requireDb( 'ips' );

		$now = Services::Request()->ts();
		$id = TestDataFactory::insertBotSignal( '192.0.2.20', [
			'notbot_at' => $now,
			'auth_at'   => $now - 60,
		] );
		$this->assertGreaterThan( 0, $id );

		$dbh = $this->requireController()->db_con->bot_signals;
		$record = $dbh->getQuerySelector()->byId( $id );
		$this->assertNotEmpty( $record );
		$this->assertSame( $now, (int)$record->notbot_at );
		$this->assertSame( $now - 60, (int)$record->auth_at );
	}

	public function test_update_individual_signal_column() {
		$this->requireDb( 'bot_signals' );
		$this->requireDb( 'ips' );

		$id = TestDataFactory::insertBotSignal( '192.0.2.21' );
		$dbh = $this->requireController()->db_con->bot_signals;

		$now = Services::Request()->ts();

		$dbh->getQueryUpdater()->updateById( $id, [ 'bt404_at' => $now ] );

		$record = $dbh->getQuerySelector()->byId( $id );
		$this->assertSame( $now, (int)$record->bt404_at );
	}

	public function test_multiple_signal_columns_update() {
		$this->requireDb( 'bot_signals' );
		$this->requireDb( 'ips' );

		$now = Services::Request()->ts();
		$id = TestDataFactory::insertBotSignal( '192.0.2.22' );
		$dbh = $this->requireController()->db_con->bot_signals;

		$dbh->getQueryUpdater()->updateById( $id, [
			'btfake_at'       => $now,
			'btloginfail_at'  => $now - 30,
			'btxml_at'        => $now - 120,
		] );

		$record = $dbh->getQuerySelector()->byId( $id );
		$this->assertSame( $now, (int)$record->btfake_at );
		$this->assertSame( $now - 30, (int)$record->btloginfail_at );
		$this->assertSame( $now - 120, (int)$record->btxml_at );
	}
}
