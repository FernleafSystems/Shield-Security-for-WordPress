<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\{
	ActionProcessor,
	Actions\InvestigationTableAction,
	Exceptions\SecurityAdminRequiredException,
	Exceptions\UserAuthRequiredException
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class UserTimelineIntegrationTest extends ShieldIntegrationTestCase {

	private int $user;
	private int $admin;

	public function set_up() {
		parent::set_up();
		foreach ( [ 'ips', 'req_logs', 'activity_logs', 'activity_logs_meta' ] as $db ) {
			$this->requireDb( $db );
		}
		$this->admin = $this->loginAsSecurityAdmin();
		$this->user = self::factory()->user->create( [ 'user_registered' => '2020-01-01 00:00:00' ] );
	}

	public function test_returns_only_current_site_events_with_recorded_parties_and_no_raw_metadata() :void {
		$admin = $this->admin;
		$user = $this->user;
		$actor = $this->log( 'post_updated', [ 'uid' => $user ] );
		$change = $this->log( 'user_email_updated', [ 'uid' => $admin, 'subject_user_id' => $user, 'email' => 'private@example.org' ], $user );
		$both = $this->log( 'user_password_updated', [ 'uid' => $user, 'subject_user_id' => $user ], $admin );
		$unknown = $this->log( 'user_password_reset_requested', [ 'subject_user_id' => $user ], $admin );
		$deleted = self::factory()->user->create();
		$former = $this->log( 'user_promoted', [ 'uid' => $deleted, 'subject_user_id' => $user ] );
		\wp_delete_user( $deleted );

		$this->log( 'user_registered', [ 'subject_user_id' => $user, 'uid' => $user ], $user, \get_current_blog_id() + 1 );
		$this->log( 'user_login', [ 'subject_user_id' => $admin, 'uid' => $admin ], $user );
		$this->log( 'user_login', [ 'subject_user_id' => $user.' ', 'uid' => $user.'e0' ] );
		$this->log( 'user_login', [], $user );

		$page = $this->page();
		$this->assertSame( [ $former, $unknown, $both, $change, $actor ], \array_column( $page[ 'entries' ], 'id' ) );
		$this->assertSame( [ $deleted, null, $user, $admin, $user ], \array_column( $page[ 'entries' ], 'actor_user_id' ) );
		$this->assertSame( [ $user, $user, $user, $user, null ], \array_column( $page[ 'entries' ], 'subject_user_id' ) );
		$this->assertFalse( $page[ 'has_more' ] );
		$this->assertSame( 'user_email_updated', $page[ 'entries' ][ 3 ][ 'event_slug' ] );
		$this->assertStringNotContainsString( 'private@example.org', \wp_json_encode( $page ) );
		$this->assertContains( $change, \array_column( $this->page( [ 'subject_id' => $admin ] )[ 'entries' ], 'id' ) );
	}

	public function test_discovery_requests_never_identify_the_actor_or_consume_a_page() :void {
		$discovery = [ 'uid' => $this->user, 'snapshot_discovery' => '1' ];
		$older = $this->log( 'post_updated', [ 'uid' => $this->user ] );
		$explicit = $this->log( 'user_promoted', $discovery + [ 'subject_user_id' => $this->admin ], $this->user );
		$newer = $this->log( 'post_updated', [ 'uid' => $this->user ] );
		$legacy = $this->log( 'user_email_updated', $discovery + [ 'user_login' => \get_userdata( $this->admin )->user_login ], $this->user );
		$this->log( 'plugin_installed', $discovery, $this->user );

		$first = $this->page( [ 'limit' => 1 ] );
		$this->assertSame( [ $newer ], \array_column( $first[ 'entries' ], 'id' ) );
		$this->assertTrue( $first[ 'has_more' ] );
		$second = $this->page( [ 'limit' => 1, 'cursor_id' => $newer, 'cursor_time' => $first[ 'entries' ][ 0 ][ 'updated_at' ] ] );
		$this->assertSame( [ $older ], \array_column( $second[ 'entries' ], 'id' ) );
		$this->assertFalse( $second[ 'has_more' ] );

		$entries = $this->page( [ 'subject_id' => $this->admin ] )[ 'entries' ];
		$this->assertSame( [ $legacy, $explicit ], \array_column( $entries, 'id' ) );
		$this->assertSame( [ 'user_login', 'subject_user_id' ], \array_column( $entries, 'subject_match' ) );
		foreach ( $entries as $entry ) {
			$this->assertNull( $entry[ 'actor_user_id' ] );
			$this->assertStringContainsString( 'Discovered', $entry[ 'context' ] );
			$this->assertStringContainsString( 'unknown', $entry[ 'actor' ] );
			$this->assertSame( '', $entry[ 'ip' ] );
			$this->assertSame( '', $entry[ 'ip_href' ] );
			$this->assertSame( '', $entry[ 'rid' ] );
		}
	}

	public function test_resolves_recorded_parties_without_current_site_membership() :void {
		global $wpdb;
		$former = self::factory()->user->create( [ 'user_login' => 'former-editor' ] );
		$this->log( 'user_email_updated', [ 'uid' => $former, 'subject_user_id' => $this->user ] );
		$this->log( 'user_promoted', [ 'uid' => $this->user, 'subject_user_id' => $former ] );
		\delete_user_meta( $former, $wpdb->get_blog_prefix().'capabilities' );

		$entries = $this->page()[ 'entries' ];
		$this->assertStringContainsString( 'former-editor', $entries[ 0 ][ 'affected' ] );
		$this->assertStringContainsString( 'former-editor', $entries[ 1 ][ 'actor' ] );
	}

	public function test_historical_actor_actions_distinguish_recorded_names_from_identified_accounts() :void {
		$actor = [ 'uid' => $this->user ];
		$change = $this->log( 'user_email_updated', $actor + [ 'user_login' => 'historical-editor' ] );
		TestDataFactory::insertActivityLogMeta( $change, 'user_login', 'historical-editor' );
		$deleted = $this->log( 'user_deleted', $actor + [ 'user_login' => 'former-editor' ] );
		$removed = $actor + [ 'subject_user_id' => 987654321 ];
		$identified = $this->log( 'user_deleted', $removed + [ 'user_login' => 'removed-editor' ] );
		$prior = $this->log( 'user_email_updated', $removed + [ 'user_login' => 'removed-editor' ] );
		$this->log( 'user_password_reset_request_failed', $removed + [ 'user_login' => 'excluded-submission' ] );
		$missing = $this->log( 'user_password_updated', $actor );
		$conflict = $this->log( 'user_promoted', $actor + [ 'user_login' => 'excluded-one' ] );
		TestDataFactory::insertActivityLogMeta( $conflict, 'user_login', 'excluded-two' );
		$invalid = $this->log( 'user_demoted', $actor + [ 'subject_user_id' => 'invalid', 'user_login' => 'excluded-three' ] );
		$known = $this->log( 'user_registered', $actor + [ 'subject_user_id' => $this->admin, 'user_login' => 'excluded-old' ] );
		$this->log( 'user_password_reset_request_failed', $actor + [ 'requested_login' => 'excluded-request', 'user_login' => 'excluded-input' ] );
		$this->log( 'post_updated', $actor + [ 'user_login' => 'excluded-post' ] );

		$rows = \array_column( $this->page()[ 'entries' ], null, 'id' );
		foreach ( [ $identified, $prior ] as $id ) {
			$this->assertSame( $removed[ 'subject_user_id' ], $rows[ $id ][ 'subject_user_id' ] );
			$this->assertStringContainsString( 'removed-editor', $rows[ $id ][ 'context' ] );
			$this->assertStringContainsString( 'removed-editor', $rows[ $id ][ 'affected' ] );
			$this->assertStringContainsString( (string)$removed[ 'subject_user_id' ], $rows[ $id ][ 'affected' ] );
		}
		foreach ( [ $change => 'historical-editor', $deleted => 'former-editor' ] as $id => $name ) {
			$this->assertNull( $rows[ $id ][ 'subject_user_id' ] );
			$this->assertNull( $rows[ $id ][ 'subject_match' ] );
			$this->assertStringContainsString( $name, $rows[ $id ][ 'context' ] );
			$this->assertStringContainsString( 'username only', $rows[ $id ][ 'context' ] );
			$this->assertStringContainsString( $name, $rows[ $id ][ 'affected' ] );
		}
		foreach ( [ $missing, $conflict, $invalid ] as $id ) {
			$this->assertStringContainsString( 'account not recorded', $rows[ $id ][ 'context' ] );
		}
		$this->assertStringContainsString( \get_userdata( $this->admin )->user_login, $rows[ $known ][ 'affected' ] );
		$this->assertStringNotContainsString( 'excluded-', \wp_json_encode( $rows ) );
	}

	public function test_matches_signed_out_history_by_exact_account_login_without_claiming_a_numeric_subject() :void {
		$login = \get_userdata( $this->user )->user_login;
		$name = [ 'user_login' => $login ];
		$reset = $this->log( 'user_password_reset_requested', $name );
		$change = $this->log( 'user_email_updated', $name + [ 'uid' => $this->admin ] );
		$this->log( 'user_password_reset_request_failed', [ 'requested_login' => $login ] );
		$this->log( 'user_password_reset_request_failed', $name );
		$this->log( 'user_password_reset', [] );
		$this->log( 'user_password_reset', [ 'user_login' => \strtoupper( $login ) ] );
		$this->log( 'user_password_reset', [ 'user_login' => $login.' ' ] );
		$this->log( 'user_password_reset', $name, 0, \get_current_blog_id() + 1 );
		$this->log( 'post_updated', $name );
		$this->log( 'bottrack_loginfailed', $name );

		$page = $this->page();
		$this->assertSame( [ $change, $reset ], \array_column( $page[ 'entries' ], 'id' ) );
		$this->assertSame( [ $this->admin, null ], \array_column( $page[ 'entries' ], 'actor_user_id' ) );
		$this->assertSame( [ null, null ], \array_column( $page[ 'entries' ], 'subject_user_id' ) );
		$this->assertSame( [ 'user_login', 'user_login' ], \array_column( $page[ 'entries' ], 'subject_match' ) );
		$this->assertTrue( $page[ 'legacy_available' ] );
		$this->assertStringNotContainsString( $login, \wp_json_encode( $page ) );
		$this->assertSame( $page, $this->page() );
	}

	public function test_reused_names_and_contradictory_history_do_not_override_recorded_ids() :void {
		$name = [ 'user_login' => \get_userdata( $this->user )->user_login ];
		$old = $this->log( 'user_password_reset', $name );
		$this->requireDb( 'activity_logs' )->getQueryUpdater()->updateById( $old, [ 'created_at' => 1 ] );
		$this->log( 'user_deleted', $name );
		$this->log( 'user_login', $name + [ 'subject_user_id' => $this->admin ] );
		$this->log( 'user_login', $name + [ 'subject_user_id' => 'invalid' ] );
		$ambiguous = $this->log( 'user_login', $name );
		TestDataFactory::insertActivityLogMeta( $ambiguous, 'user_login', 'another-account' );
		$this->log( 'user_login', [ 'user_login' => 'former-name' ] );
		$renamed = $this->log( 'user_login', [ 'user_login' => 'former-name', 'subject_user_id' => $this->user ] );
		$actor = $this->log( 'user_promoted', $name + [ 'subject_user_id' => $this->admin, 'uid' => $this->user ] );
		$both = $this->log( 'user_login', $name + [ 'uid' => $this->user ] );
		$entries = $this->page()[ 'entries' ];
		$this->assertSame( [ $both, $actor, $renamed ], \array_column( $entries, 'id' ) );
		$this->assertSame( [ 'user_login', null, 'subject_user_id' ], \array_column( $entries, 'subject_match' ) );
		$this->assertSame( [ null, $this->admin, $this->user ], \array_column( $entries, 'subject_user_id' ) );
	}

	public function test_pages_by_time_and_id_in_both_directions_and_filters_before_paging() :void {
		$meta = [ 'subject_user_id' => $this->user, 'uid' => $this->user ];
		$login = $this->log( 'user_login', $meta );
		$legacy = [ 'user_login' => \get_userdata( $this->user )->user_login ];
		$app = $this->log( 'user_login_app', $legacy + [ 'uid' => $this->user ] );
		$recent = $this->log( 'user_login', $legacy );
		$this->requireDb( 'activity_logs' )->getQueryUpdater()->updateById( $recent, [ 'updated_at' => \time() + 60 ] );
		$twoFactor = $this->log( '2fa_verify_success', $legacy );
		$password = $this->log( 'user_password_reset', $meta );
		$account = $this->log( 'user_registered', $legacy );
		$ids = [ $recent, $account, $password, $twoFactor, $app, $login ];
		foreach ( [ 'DESC' => $ids, 'ASC' => \array_reverse( $ids ) ] as $order => $expected ) {
			$options = [ 'order_dir' => $order, 'limit' => '2' ];
			foreach ( \array_chunk( $expected, 2 ) as $i => $pair ) {
				$page = $this->page( $options );
				$this->assertSame( $pair, \array_column( $page[ 'entries' ], 'id' ) );
				$this->assertSame( $i < 2, $page[ 'has_more' ] );
				$options[ 'cursor_time' ] = $page[ 'entries' ][ 1 ][ 'updated_at' ];
				$options[ 'cursor_id' ] = $pair[ 1 ];
			}
			$this->assertSame( [], $this->page( $options )[ 'entries' ] );
		}
		foreach ( [
			'logins'                => [ $recent, $login ],
			'passwords'             => [ $password ],
			'account_changes'       => [ $account ],
			'two_factor'            => [ $twoFactor ],
			'application_passwords' => [ $app ],
		] as $group => $expected ) {
			$page = $this->page( [ 'group' => $group, 'limit' => 2 ] );
			$this->assertSame( $expected, \array_column( $page[ 'entries' ], 'id' ) );
			$this->assertFalse( $page[ 'has_more' ] );
		}
	}

	public function test_logins_reach_beyond_the_first_page_and_preserve_every_matching_entry_once() :void {
		$both = [ 'uid' => $this->user, 'subject_user_id' => $this->user ];
		$login = $this->log( 'user_login', $both );
		$legacy = $this->log( 'user_login', [ 'user_login' => \get_userdata( $this->user )->user_login ] );
		foreach ( [
			'user_login_app', 'app_pass_created', 'bottrack_loginfailed', 'login_block',
			'login_success', '2fa_verify_success', '2fa_verify_fail',
		] as $event ) {
			$this->log( $event, $both );
		}
		for ( $i = 0; $i < 20; $i++ ) {
			$this->log( 'post_updated', [ 'uid' => $this->user ] );
		}

		$first = $this->page();
		$this->assertTrue( $first[ 'has_more' ] );
		$this->assertNotContains( 'user_login', \array_column( $first[ 'entries' ], 'event_slug' ) );
		$last = \end( $first[ 'entries' ] );
		$next = $this->page( [ 'cursor_time' => $last[ 'updated_at' ], 'cursor_id' => $last[ 'id' ] ] );
		$logins = \array_values( \array_filter( $next[ 'entries' ], static fn( $row ) => $row[ 'event_slug' ] === 'user_login' ) );
		$this->assertSame( [ $legacy, $login ], \array_column( $logins, 'id' ) );
		$this->assertSame( [ 'user_login', 'subject_user_id' ], \array_column( $logins, 'subject_match' ) );
		foreach ( [ 'DESC' => $logins, 'ASC' => \array_reverse( $logins ) ] as $order => $expected ) {
			$options = [ 'group' => 'logins', 'limit' => 1, 'order_dir' => $order ];
			foreach ( $expected as $index => $row ) {
				$page = $this->page( $options );
				$this->assertSame( [ $row ], $page[ 'entries' ] );
				$this->assertSame( $index === 0, $page[ 'has_more' ] );
				$options[ 'cursor_time' ] = $row[ 'updated_at' ];
				$options[ 'cursor_id' ] = $row[ 'id' ];
			}
		}
	}

	public function test_filters_preserve_attribution_and_separate_passwords_from_application_passwords() :void {
		$account = [ 'subject_user_id' => $this->user ];
		$reset = $this->log( 'user_password_reset_requested', $account );
		$completed = $this->log( 'user_password_reset', $account );
		$change = $this->log( 'user_email_updated', $account + [ 'uid' => $this->admin ] );
		$created = $this->log( 'app_pass_created', $account );
		$used = $this->log( 'user_login_app', $account );
		$failed = $this->log( '2fa_verify_fail', $account );
		$passed = $this->log( '2fa_verify_success', $account );
		$all = \array_column( $this->page()[ 'entries' ], null, 'id' );
		foreach ( [
			'logins'                => [],
			'passwords'             => [ $all[ $completed ], $all[ $reset ] ],
			'account_changes'       => [ $all[ $change ] ],
			'two_factor'            => [ $all[ $passed ], $all[ $failed ] ],
			'application_passwords' => [ $all[ $used ], $all[ $created ] ],
		] as $group => $entries ) {
			$this->assertSame( $entries, $this->page( [ 'group' => $group ] )[ 'entries' ], $group );
		}
	}

	public function test_invalid_subject_site_filters_and_pagination_cannot_return_entries() :void {
		$this->log( 'user_login', [ 'subject_user_id' => $this->user ] );
		foreach ( [
			[ 'subject_type' => 'ip' ], [ 'subject_id' => 0 ], [ 'subject_id' => $this->user.'e0' ],
			[ 'subject_id' => [ $this->user ] ], [ 'subject_id' => 987654321 ],
			[ 'site_id' => \get_current_blog_id() + 1 ], [ 'site_id' => 0 ],
			[ 'group' => 'unknown' ], [ 'group' => [] ], [ 'order_dir' => 'RAND' ],
			[ 'limit' => 0 ], [ 'limit' => 51 ], [ 'cursor_id' => 1 ],
			[ 'cursor_time' => 1 ], [ 'cursor_time' => 1, 'cursor_id' => -2 ],
		] as $options ) {
			$payload = $this->request( $options );
			$this->assertFalse( $payload[ 'success' ], \wp_json_encode( $options ) );
			$this->assertArrayNotHasKey( 'entries', $payload );
		}
	}

	public function test_failed_legacy_reads_preserve_numeric_matches_but_failed_numeric_reads_fail_the_page() :void {
		global $wpdb;
		$modern = $this->log( 'user_login', [ 'subject_user_id' => $this->user ] );
		$this->log( 'user_password_reset', [ 'user_login' => \get_userdata( $this->user )->user_login ] );
		$table = $this->requireDb( 'activity_logs_meta' )->getTable();
		foreach ( [ 1, 2, 3, 4 ] as $failOn ) {
			$reads = 0;
			$failRead = static function ( string $sql ) use ( $table, $failOn, &$reads ) :string {
				return \strpos( $sql, $table ) !== false && ++$reads === $failOn ? 'SELECT missing_timeline_column' : $sql;
			};
			$suppressed = $wpdb->suppress_errors();
			\add_filter( 'query', $failRead );
			try {
				$payload = $this->request();
			}
			finally {
				\remove_filter( 'query', $failRead );
				$wpdb->suppress_errors( $suppressed );
			}
			if ( $failOn <= 2 ) {
				$this->assertFalse( $payload[ 'success' ] );
				$this->assertArrayNotHasKey( 'entries', $payload );
			}
			else {
				$this->assertTrue( $payload[ 'success' ] );
				$this->assertFalse( $payload[ 'legacy_available' ] );
				$this->assertSame( [ $modern ], \array_column( $payload[ 'entries' ], 'id' ) );
			}
			$this->assertStringNotContainsString( 'missing_timeline_column', \wp_json_encode( $payload ) );
		}
	}

	public function test_distinguishes_empty_history_from_unavailable_history_without_any_numeric_matches() :void {
		$empty = $this->page();
		$this->assertSame( [], $empty[ 'entries' ] );
		$this->assertTrue( $empty[ 'legacy_available' ] );

		$table = $this->requireDb( 'activity_logs_meta' )->getTable();
		$reads = 0;
		$failRead = static function ( string $sql ) use ( $table, &$reads ) :string {
			if ( \strpos( $sql, $table ) !== false && ++$reads === 2 ) {
				throw new \RuntimeException( 'Legacy activity unavailable.' );
			}
			return $sql;
		};
		\add_filter( 'query', $failRead );
		try {
			$page = $this->page();
		}
		finally {
			\remove_filter( 'query', $failRead );
		}
		$this->assertFalse( $page[ 'legacy_available' ] );
		$this->assertSame( [], $page[ 'entries' ] );
		$this->assertFalse( $page[ 'has_more' ] );
	}

	public function test_direct_call_requires_security_admin() :void {
		$this->setSecurityAdminContext( false );
		$this->expectException( SecurityAdminRequiredException::class );
		$this->request();
	}

	public function test_direct_call_requires_wordpress_capability() :void {
		\wp_set_current_user( $this->user );
		$this->expectException( UserAuthRequiredException::class );
		$this->request();
	}

	private function log( string $event, array $meta, int $requestUser = 0, ?int $site = null ) :int {
		$request = TestDataFactory::insertRequestLog( '203.0.113.10', [ 'uid' => $requestUser ] );
		$id = TestDataFactory::insertActivityLogForRequest( $request, $event, [ 'site_id' => $site ] );
		foreach ( $meta as $key => $value ) {
			TestDataFactory::insertActivityLogMeta( $id, $key, (string)$value );
		}
		return $id;
	}

	private function page( array $options = [] ) :array {
		$payload = $this->request( $options );
		$this->assertTrue( $payload[ 'success' ], $payload[ 'message' ] ?? '' );
		return $payload;
	}

	private function request( array $options = [] ) :array {
		return ( new ActionProcessor() )->processAction( InvestigationTableAction::SLUG, $options + [
			'sub_action'   => 'user_timeline',
			'subject_type' => 'user',
			'subject_id'   => (string)$this->user,
		] )->payload();
	}
}
