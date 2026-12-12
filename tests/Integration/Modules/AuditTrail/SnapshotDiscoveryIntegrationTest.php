<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\AuditTrail;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Auditors;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\AuditCon;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\Snapshots\Ops\{
	Build,
	Delete,
	Store
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\Snapshots\SnapshotVO;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class SnapshotDiscoveryIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'activity_logs' );
		$this->requireDb( 'activity_snapshots' );
	}

	public function test_change_found_during_cron_is_logged() :void {
		$auditCon = $this->requireController()->comps->activity_log;
		$auditor = $auditCon->getAuditors()[ Auditors\Plugins::Slug() ];

		// Store a snapshot that lacks one installed plugin, as if it had been uploaded outside WordPress.
		$snapshot = ( new Build() )->run( Auditors\Plugins::Slug() );
		$uploaded = \array_key_first( $snapshot->data );
		$this->assertIsString( $uploaded );
		$data = $snapshot->data;
		unset( $data[ $uploaded ] );
		$snapshot->data = $data;
		$auditCon->updateStoredSnapshot( $auditor, $snapshot );

		add_filter( 'wp_doing_cron', '__return_true' );
		$this->captureShieldEvents();
		$auditCon->runSnapshotDiscovery( $auditor );

		$this->assertSame( [ $uploaded ], \array_map(
			fn( array $event ) => $event[ 'meta' ][ 'audit_params' ][ 'plugin' ],
			$this->getCapturedEventsByKey( 'plugin_installed' )
		) );
	}

	public function test_core_update_stores_the_new_version_so_it_is_not_logged_again() :void {
		$auditCon = $this->requireController()->comps->activity_log;
		/** @var Auditors\Wordpress $auditor */
		$auditor = $auditCon->getAuditors()[ Auditors\Wordpress::Slug() ];
		$auditCon->updateStoredSnapshot( $auditor );

		$this->captureShieldEvents();
		$auditor->auditCoreUpdated( '99.0.0' );

		$this->assertCount( 1, $this->getCapturedEventsByKey( 'core_updated' ) );
		$this->assertSame( '99.0.0', $auditCon->getSnapshot( Auditors\Wordpress::Slug() )->data[ 'core' ][ 'version' ] );
	}

	public function test_a_snapshot_loads_alone_and_only_its_newest_copy_is_kept() :void {
		global $wpdb;
		$auditCon = $this->requireController()->comps->activity_log;
		$auditCon->updateStoredSnapshot( $auditCon->getAuditors()[ Auditors\Plugins::Slug() ] );
		$table = $this->requireController()->db_con->activity_snapshots->getTableSchema()->table;
		( new Delete() )->delete( Auditors\Wordpress::Slug() );

		$older = ( new Build() )->run( Auditors\Wordpress::Slug() );
		$older->snapshot_at -= 100;
		$older->data = [ 'core' => [ 'version' => 'older' ] ];
		( new Store() )->store( $older );
		$newer = ( new Build() )->run( Auditors\Wordpress::Slug() );
		$newer->data = [ 'core' => [ 'version' => 'newer' ] ];
		( new Store() )->store( $newer );
		// Saved in the same second as the one before it, so only the insert order tells them apart.
		$latest = clone $newer;
		$latest->data = [ 'core' => [ 'version' => 'latest' ] ];
		( new Store() )->store( $latest );

		$queries = [];
		$capture = function ( $query ) use ( &$queries, $table ) {
			if ( \stripos( (string)$query, $table ) !== false ) {
				$queries[] = (string)$query;
			}
			return $query;
		};
		add_filter( 'query', $capture );
		try {
			$loaded = ( new AuditCon() )->getSnapshot( Auditors\Wordpress::Slug() );
		}
		finally {
			remove_filter( 'query', $capture );
		}

		$this->assertSame( $latest->data, $loaded->data );
		$this->assertStringContainsString( Auditors\Wordpress::Slug(), $queries[ 0 ] );
		$this->assertSame( [ Auditors\Plugins::Slug(), Auditors\Wordpress::Slug() ], $wpdb->get_col(
			"SELECT `slug` FROM `$table` WHERE `slug` IN ('plugins','wordpress') ORDER BY `slug`"
		) );
	}

	public function test_a_new_comment_is_logged_without_touching_the_snapshots() :void {
		global $wpdb;
		$auditCon = $this->requireController()->comps->activity_log;
		$auditCon->updateStoredSnapshot( $auditCon->getAuditors()[ Auditors\Users::Slug() ] );
		( new Store() )->store( $this->storedCommentsSnapshot() );
		$table = $this->requireController()->db_con->activity_snapshots->getTableSchema()->table;
		$before = $wpdb->get_results( "SELECT `id`,`slug`,`created_at` FROM `$table` ORDER BY `id`", ARRAY_A );

		$this->captureShieldEvents();
		$commentId = wp_new_comment( [
			'comment_post_ID'      => self::factory()->post->create(),
			'comment_author'       => 'Snapshot Test',
			'comment_author_email' => 'snapshot-test@example.com',
			'comment_author_url'   => '',
			'comment_content'      => 'A comment that should not change any snapshot.',
			'comment_type'         => 'comment',
			'comment_parent'       => 0,
			'user_id'              => 0,
		] );

		$this->assertIsInt( $commentId );
		$this->assertCount( 1, $this->getCapturedEventsByKey( 'comment_created' ) );
		$this->assertSame( $before, $wpdb->get_results( "SELECT `id`,`slug`,`created_at` FROM `$table` ORDER BY `id`", ARRAY_A ) );
	}

	public function test_admin_request_removes_a_stored_comments_snapshot_and_keeps_the_rest() :void {
		global $wpdb;
		$con = $this->requireController();
		$auditCon = $con->comps->activity_log;
		$table = $con->db_con->activity_snapshots->getTableSchema()->table;
		foreach ( $auditCon->getAuditors() as $auditor ) {
			try {
				$auditor->getSnapper();
				$auditCon->updateStoredSnapshot( $auditor );
			}
			catch ( \Exception $e ) {
			}
		}
		( new Store() )->store( $this->storedCommentsSnapshot() );
		$stored = $wpdb->get_col( "SELECT `slug` FROM `$table` WHERE `slug`<>'comments' ORDER BY `slug`" );

		$req = $con->this_req;
		$req->wp_is_admin = true;
		$req->wp_is_ajax = false;
		$req->wp_is_cron = false;
		$cron = $this->snapshotCronArray();
		// WordPress takes this mode off its connection, but some servers keep it.
		$sqlMode = (string)$wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
		$wpdb->query( "SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY'" );
		try {
			wp_clear_scheduled_hook( $con->prefix( 'auditcon_prime_snapshots' ) );
			( new AuditCon() )->execute();
			$primerScheduled = wp_next_scheduled( $con->prefix( 'auditcon_prime_snapshots' ) );
		}
		finally {
			$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $sqlMode ) );
			$this->restoreCronArray( $cron );
		}

		$this->assertSame( $stored, $wpdb->get_col( "SELECT `slug` FROM `$table` ORDER BY `slug`" ) );
		$this->assertFalse( $primerScheduled );
	}

	public function test_only_non_ajax_requests_look_for_changes_made_outside_wordpress() :void {
		$this->assertFalse( $this->looksForChangesOnWpLoaded( true ) );
		$this->assertTrue( $this->looksForChangesOnWpLoaded( false ) );
	}

	/**
	 * A comments snapshot as sites before 22.5.3 kept one.
	 */
	private function storedCommentsSnapshot() :SnapshotVO {
		$snapshot = new SnapshotVO();
		$snapshot->slug = 'comments';
		$snapshot->data = [ '1' => [ 'uniq' => '1', 'post_id' => '1', 'status' => '1', 'hash_content' => 'abc' ] ];
		$snapshot->snapshot_at = \time();
		return $snapshot;
	}

	private function looksForChangesOnWpLoaded( bool $isAjax ) :bool {
		global $wp_filter;

		$req = $this->requireController()->this_req;
		$req->wp_is_admin = true;
		$req->wp_is_ajax = $isAjax;
		$req->wp_is_cron = false;

		$cron = $this->snapshotCronArray();
		$auditCon = new AuditCon();
		try {
			$auditCon->execute();
		}
		finally {
			$this->restoreCronArray( $cron );
		}

		foreach ( isset( $wp_filter[ 'wp_loaded' ] ) ? $wp_filter[ 'wp_loaded' ]->callbacks : [] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( $callback[ 'function' ] instanceof \Closure
					 && ( new \ReflectionFunction( $callback[ 'function' ] ) )->getClosureThis() === $auditCon ) {
					return true;
				}
			}
		}
		return false;
	}
}
