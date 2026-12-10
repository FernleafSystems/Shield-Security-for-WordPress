<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\AuditTrail;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Auditors;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\AuditCon;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\Snapshots\Ops\Build;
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

	public function test_only_non_ajax_requests_look_for_changes_made_outside_wordpress() :void {
		$this->assertFalse( $this->looksForChangesOnWpLoaded( true ) );
		$this->assertTrue( $this->looksForChangesOnWpLoaded( false ) );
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
