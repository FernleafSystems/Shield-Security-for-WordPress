<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\{
	RuntimeTestState,
	TestDataFactory
};

class UserTimelineFixtureBuilder {

	private const IP = '203.0.113.149';

	public function seed() :array {
		$admin = RuntimeTestState::loginAsSecurityAdmin();
		RuntimeTestState::ensureDb( [ 'ips', 'req_logs', 'activity_logs', 'activity_logs_meta' ] );
		$login = 'morgan-'.\wp_generate_password( 5, false );
		$user = \wp_insert_user( [
			'user_login'      => $login,
			'user_email'      => $login.'@example.test',
			'user_registered' => \gmdate( 'Y-m-d H:i:s', \time() - 40*DAY_IN_SECONDS ),
			'user_pass'       => \wp_generate_password(),
			'role'            => 'editor',
		] );
		if ( \is_wp_error( $user ) ) {
			throw new \RuntimeException( $user->get_error_message() );
		}
		$state = [ 'user' => $user, 'requests' => [], 'logs' => [] ];
		try {
			$db = RuntimeTestState::controller()->db_con;
			if ( !$db->ips->getQuerySelector()->filterByIPHuman( self::IP )->first() ) {
				$state[ 'ip' ] = TestDataFactory::createIpRecord( self::IP )->id;
			}
			$subject = [ 'subject_user_id' => $user ];
			$self = $subject + [ 'uid' => $user ];
			$day = \strtotime( 'yesterday 09:00 UTC' );
			$events = [
				[ 'user_login_app', $self, $day + 3600 ],
				[ 'user_email_updated', $subject + [ 'uid' => $admin ], $day + 2400 ],
				[ 'post_updated', [ 'uid' => $user, 'type' => 'page', 'title' => 'Delivery options' ], $day + 1500 ],
				[ 'user_login', $self, $day + 600 ],
				[ 'user_password_reset', $subject, $day + 300 ],
				[ 'user_password_reset_requested', $subject, $day ],
				[ 'user_login', $self, $day - DAY_IN_SECONDS ],
			];
			// The 26th login is an older username-only record, beyond the first filtered page.
			for ( $i = 2; $i < 25; $i++ ) {
				$events[] = [ 'user_login', $self, $day - $i*DAY_IN_SECONDS ];
			}
			$events[] = [ 'user_login', [ 'user_login' => $login ], $day - 25*DAY_IN_SECONDS ];
			foreach ( $events as [ $slug, $meta, $time ] ) {
				$request = TestDataFactory::insertRequestLog( self::IP, [ 'uid' => $meta[ 'uid' ] ?? 0, 'created_at' => $time ] );
				$state[ 'requests' ][] = $request;
				$id = TestDataFactory::insertActivityLogForRequest( $request, $slug );
				$state[ 'logs' ][] = $id;
				$db->activity_logs->getQueryUpdater()->updateById( $id, [ 'created_at' => $time, 'updated_at' => $time ] );
				foreach ( $meta as $key => $value ) {
					TestDataFactory::insertActivityLogMeta( $id, $key, (string)$value );
				}
			}
			return [ 'state' => $state, 'contract' => [ 'user_login' => $login, 'user_id' => $user, 'admin_id' => $admin ] ];
		}
		catch ( \Throwable $error ) {
			$this->cleanup( $state );
			throw $error;
		}
	}

	public function cleanup( array $state ) :void {
		$db = RuntimeTestState::controller()->db_con;
		if ( !empty( $state[ 'logs' ] ) ) {
			$db->activity_logs_meta->getQueryDeleter()->filterByLogRefs( $state[ 'logs' ] )->query();
			$db->activity_logs->getQueryDeleter()->filterByIDs( $state[ 'logs' ] )->query();
		}
		if ( !empty( $state[ 'requests' ] ) ) {
			$db->req_logs->getQueryDeleter()->filterByIDs( $state[ 'requests' ] )->query();
		}
		if ( !empty( $state[ 'ip' ] ) ) {
			$db->ips->getQueryDeleter()->deleteById( $state[ 'ip' ] );
		}
		require_once ABSPATH.'wp-admin/includes/user.php';
		\wp_delete_user( $state[ 'user' ] );
	}
}
