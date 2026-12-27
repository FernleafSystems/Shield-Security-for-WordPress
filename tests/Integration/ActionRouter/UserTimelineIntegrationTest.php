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
		$this->user = self::factory()->user->create();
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
		$this->log( 'user_login', [ 'user_login' => \get_userdata( $user )->user_login ], $user );

		$page = $this->page();
		$this->assertSame( [ $former, $unknown, $both, $change, $actor ], \array_column( $page[ 'entries' ], 'id' ) );
		$this->assertSame( [ $deleted, null, $user, $admin, $user ], \array_column( $page[ 'entries' ], 'actor_user_id' ) );
		$this->assertSame( [ $user, $user, $user, $user, null ], \array_column( $page[ 'entries' ], 'subject_user_id' ) );
		$this->assertFalse( $page[ 'has_more' ] );
		$this->assertSame( 'user_email_updated', $page[ 'entries' ][ 3 ][ 'event_slug' ] );
		$this->assertStringNotContainsString( 'private@example.org', \wp_json_encode( $page ) );
		$this->assertContains( $change, \array_column( $this->page( [ 'subject_id' => $admin ] )[ 'entries' ], 'id' ) );
	}

	public function test_pages_by_time_and_id_in_both_directions_and_filters_before_paging() :void {
		$meta = [ 'subject_user_id' => $this->user, 'uid' => $this->user ];
		$login = $this->log( 'user_login', $meta );
		$app = $this->log( 'user_login_app', $meta );
		$recent = $this->log( 'user_login', $meta );
		$this->requireDb( 'activity_logs' )->getQueryUpdater()->updateById( $recent, [ 'updated_at' => \time() + 60 ] );
		$twoFactor = $this->log( '2fa_success', $meta );
		$password = $this->log( 'user_password_reset', $meta );
		$account = $this->log( 'user_registered', $meta );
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

	public function test_failed_page_or_metadata_read_does_not_return_empty_or_partial_success() :void {
		global $wpdb;
		$this->log( 'user_login', [ 'subject_user_id' => $this->user ] );
		$table = $this->requireDb( 'activity_logs_meta' )->getTable();
		foreach ( [ 1, 2 ] as $failOn ) {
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
			$this->assertFalse( $payload[ 'success' ] );
			$this->assertArrayNotHasKey( 'entries', $payload );
			$this->assertStringNotContainsString( 'missing_timeline_column', \wp_json_encode( $payload ) );
		}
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
