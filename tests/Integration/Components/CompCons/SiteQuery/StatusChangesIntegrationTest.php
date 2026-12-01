<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Components\CompCons\SiteQuery;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\StatusChanges;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * The site's status is kept between requests, and used only while nothing it's worked out from has changed. Each
 * change made through WordPress or Shield marks it, so that no request uses a status kept from before.
 */
class StatusChangesIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionSnapshot = [];

	public function set_up() {
		parent::set_up();
		$this->loginAsSecurityAdmin();
		$this->optionSnapshot = $this->snapshotSelectedOptions( [ 'enable_google_authenticator' ] );
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->optionSnapshot );
		\delete_site_transient( 'update_plugins' );
		parent::tear_down();
	}

	public function test_a_kept_status_is_used_until_something_it_is_worked_out_from_changes() :void {
		$siteQuery = $this->requireController()->comps->site_query;
		// The first time it's worked out it can save what it found, a change that stops that first status being kept.
		$siteQuery->attention();
		$siteQuery->clearMemoized();
		$kept = $siteQuery->attention();

		$siteQuery->clearMemoized();
		$this->assertSame( 0, $this->queriesWhile( fn() => $siteQuery->attention() ) );
		$this->assertSame( $kept, $siteQuery->attention() );

		$this->createAdministratorUser();
		$this->assertGreaterThan( 0, $this->queriesWhile( fn() => $siteQuery->attention() ) );
	}

	public function test_the_next_request_shows_a_change_made_after_the_status_was_kept() :void {
		$siteQuery = $this->requireController()->comps->site_query;
		$admin = \get_user_by( 'login', 'admin' );
		$this->assertInstanceOf( \WP_User::class, $admin );
		$this->assertContains( 'default_admin_user', $this->attentionKeys() );

		$admin->set_role( 'subscriber' );
		try {
			$siteQuery->clearMemoized();
			$this->assertNotContains( 'default_admin_user', $this->attentionKeys() );
		}
		finally {
			$admin->set_role( 'administrator' );
		}
	}

	public function test_saving_changed_settings_marks_a_change() :void {
		$opts = $this->requireController()->opts;
		$this->assertMarksAChange( function () use ( $opts ) {
			$opts->optSet( 'enable_google_authenticator', $opts->optIs( 'enable_google_authenticator', 'Y' ) ? 'N' : 'Y' )
				 ->store();
		} );
	}

	public function test_people_and_their_roles_mark_a_change() :void {
		$userID = 0;
		$this->assertMarksAChange( function () use ( &$userID ) {
			$userID = $this->createAdministratorUser();
		} );
		$this->assertMarksAChange( fn() => ( new \WP_User( $userID ) )->set_role( 'editor' ) );
		// A capability granted directly, with no change of role.
		$this->assertMarksAChange( fn() => ( new \WP_User( $userID ) )->add_cap( 'manage_options' ) );
		$this->assertMarksAChange( fn() => \wp_delete_user( $userID ) );
	}

	public function test_plugins_themes_and_their_updates_mark_a_change() :void {
		$this->assertMarksAChange( fn() => \do_action( 'deleted_plugin', 'some-plugin/some-plugin.php', true ) );
		$this->assertMarksAChange( fn() => \do_action( 'switch_theme', 'Another', null, null ) );
		$this->assertMarksAChange( fn() => \set_site_transient( 'update_plugins', (object)[ 'response' => [] ] ) );
		$this->assertMarksAChange( fn() => \delete_site_transient( 'update_plugins' ) );
	}

	public function test_scan_results_and_file_locks_mark_a_change() :void {
		$con = $this->requireController();
		$this->assertMarksAChange( fn() => $con->comps->scans->resetScanResultsCountMemoization() );
		$this->assertMarksAChange( fn() => $con->comps->file_locker->clearLocks() );
	}

	/**
	 * Deleting the plugin deletes its settings and deactivates it, changes that mark the status. None of them may put
	 * back what the deletion removed.
	 */
	public function test_nothing_kept_is_left_after_the_plugin_is_deleted() :void {
		$con = $this->requireController();
		$siteQuery = $con->comps->site_query;
		$changes = new StatusChanges();
		$cacheKey = $con->prefix( 'site_query_cache', '_' );
		// The first time it's worked out it can save what it found, a change that stops that first status being kept.
		$siteQuery->attention();
		$siteQuery->clearMemoized();
		$siteQuery->attention();
		$this->assertNotSame( '', $changes->current() );
		$this->assertNotFalse( \get_transient( $cacheKey ) );

		$con->plugin_deleting = true;
		try {
			$siteQuery->deleteState();
			\do_action( 'delete_option_'.$con->prefix( 'opts_all', '_' ) );
			\do_action( 'deactivated_plugin', 'some-plugin/some-plugin.php', false );
			$this->assertSame( '', $changes->current() );
			$this->assertFalse( \get_transient( $cacheKey ) );
		}
		finally {
			$con->plugin_deleting = false;
		}
	}

	/**
	 * @return list<string>
	 */
	private function attentionKeys() :array {
		return \array_column( $this->requireController()->comps->site_query->attention()[ 'items' ], 'key' );
	}

	private function assertMarksAChange( callable $change ) :void {
		$changes = new StatusChanges();
		$before = $changes->current();
		$change();
		$this->assertNotSame( $before, $changes->current() );
	}

	private function queriesWhile( callable $work ) :int {
		$queries = 0;
		$count = static function ( $sql ) use ( &$queries ) {
			$queries++;
			return $sql;
		};
		\add_filter( 'query', $count );
		$work();
		\remove_filter( 'query', $count );
		return $queries;
	}
}
