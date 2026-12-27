<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Investigation;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\RequestFields;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ActivityLogs\LogRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

class UserTimelineEntries {

	use PluginControllerConsumer;

	/**
	 * @param LogRecord[] $logs
	 * @param LogRecord[] $legacy
	 */
	public function build( array $logs, array $legacy, \WP_User $user ) :array {
		$entries = [];
		$ids = [];
		foreach ( $logs as $i => $log ) {
			$discovered = !empty( $log->meta_data[ 'snapshot_discovery' ] );
			$actor = $discovered ? null : RequestFields::PositiveIntFrom( $log->meta_data[ 'uid' ] ?? null );
			$subject = RequestFields::PositiveIntFrom( $log->meta_data[ 'subject_user_id' ] ?? null );
			$ids[] = $actor;
			$ids[] = $subject;
			$ip = !$discovered && Services::IP()->isValidIp( $log->ip ) ? $log->ip : '';
			$entries[ $i ] = [
				'id'              => $log->id,
				'updated_at'      => $log->updated_at,
				'event_slug'      => $log->event_slug,
				'actor_user_id'   => $actor,
				'subject_user_id' => $subject,
				'subject_match'   => $subject === (int)$user->ID ? 'subject_user_id' : ( isset( $legacy[ $log->id ] ) ? 'user_login' : null ),
				'day'             => \wp_date( 'D, j M Y', $log->updated_at ),
				'time'            => \wp_date( 'H:i', $log->updated_at ),
				'action'          => $this->action( $log, $subject ),
				'ip'              => $ip,
				'ip_href'         => $ip === '' ? '' : self::con()->plugin_urls->investigateByIp( $ip ),
				'rid'             => $discovered ? '' : $log->rid,
			];
		}

		// Recorded parties may no longer belong to this site. Deleted accounts keep their recorded ID.
		$names = [ $user->ID => $user->user_login ];
		$others = \array_diff( \array_unique( \array_filter( $ids ) ), [ $user->ID ] );
		if ( !empty( $others ) ) {
			foreach ( \get_users( [ 'blog_id' => 0, 'include' => $others, 'fields' => [ 'ID', 'user_login' ] ] ) as $other ) {
				$names[ $other->ID ] = $other->user_login;
			}
		}
		foreach ( $entries as $i => $entry ) {
			$entries[ $i ] += $this->attribution( $entry, $logs[ $i ], $names, (int)$user->ID );
		}
		return \array_values( $entries );
	}

	private function attribution( array $entry, LogRecord $log, array $names, int $selected ) :array {
		$actor = $entry[ 'actor_user_id' ];
		$subject = $entry[ 'subject_user_id' ];
		$recordsLogin = $log->event_slug === 'user_deleted' || \in_array( $log->event_slug, UserTimeline::LEGACY_SUBJECT_EVENTS, true );
		$login = $recordsLogin ? ( $log->meta_data[ 'user_login' ] ?? '' ) : '';
		$by = $actor === null ? '' : ( $names[ $actor ] ?? \sprintf( __( 'User #%d', 'wp-simple-firewall' ), $actor ) );
		$affected = $subject === null ? '' : ( $names[ $subject ] ?? '' );
		$context = [];
		if ( $subject !== null && $subject !== $selected ) {
			if ( $affected === '' ) {
				$affected = $login === '' ? \sprintf( __( 'User #%d', 'wp-simple-firewall' ), $subject )
					: \sprintf( __( '%1$s (User #%2$d)', 'wp-simple-firewall' ), $login, $subject );
			}
			$context[] = \sprintf( __( 'For %s', 'wp-simple-firewall' ), $affected );
		}
		if ( !empty( $log->meta_data[ 'snapshot_discovery' ] ) ) {
			$context[] = __( 'Discovered', 'wp-simple-firewall' );
		}
		elseif ( $actor !== null && $actor !== $selected ) {
			$context[] = \sprintf( __( 'By %s', 'wp-simple-firewall' ), $by );
		}
		elseif ( $actor === null && \in_array( $entry[ 'event_slug' ], [ 'user_password_reset_requested', 'user_password_reset_request_failed' ], true ) ) {
			$context[] = __( 'Requester unknown', 'wp-simple-firewall' );
		}
		if ( $entry[ 'subject_match' ] === 'user_login' ) {
			$context[] = __( 'Matched by username', 'wp-simple-firewall' );
			$affected = __( 'Matching username only. The affected user ID was not recorded.', 'wp-simple-firewall' );
		}
		elseif ( $subject === null && $actor === $selected && $recordsLogin ) {
			// A historical name can describe the action, but cannot identify a current account.
			if ( !isset( $log->meta_data[ 'subject_user_id' ] ) && $login !== '' && $login !== $names[ $selected ] ) {
				$affected = \sprintf( __( '%s (recorded username only)', 'wp-simple-firewall' ), $login );
				$context[] = \sprintf( __( 'For %s', 'wp-simple-firewall' ), $affected );
			}
			else {
				$context[] = __( 'Affected account not recorded', 'wp-simple-firewall' );
			}
		}
		return [
			'context'  => \implode( ' · ', $context ),
			'actor'    => $by === '' ? __( 'Actor unknown', 'wp-simple-firewall' ) : \sprintf( __( 'Action by %s', 'wp-simple-firewall' ), $by ),
			'affected' => $affected === '' ? '' : \sprintf( __( 'Affected account: %s', 'wp-simple-firewall' ), $affected ),
		];
	}

	private function action( LogRecord $log, ?int $subject ) :string {
		switch ( $log->event_slug ) {
			case 'user_login':
				// Before subject IDs, the cookie could be logged before the second factor was checked.
				return $subject === null ? __( 'Login recorded (completion unconfirmed)', 'wp-simple-firewall' ) : __( 'Logged in', 'wp-simple-firewall' );
			case 'user_login_app':
				return __( 'Signed in with an application password', 'wp-simple-firewall' );
			case '2fa_verify_success':
				return __( 'Passed a two-factor check', 'wp-simple-firewall' );
			case '2fa_verify_fail':
			case '2fa_nonce_verify_fail':
				return __( 'Two-factor check failed', 'wp-simple-firewall' );
			case 'user_password_reset_requested':
				return __( 'Password reset requested', 'wp-simple-firewall' );
			case 'user_password_reset_request_failed':
				return __( 'Password reset request rejected', 'wp-simple-firewall' );
			case 'user_password_reset':
				return __( 'Password reset completed', 'wp-simple-firewall' );
			case 'user_password_updated':
				return __( 'Password changed', 'wp-simple-firewall' );
			case 'user_email_updated':
				return __( 'Email changed', 'wp-simple-firewall' );
			case 'post_updated':
				$label = ( $log->meta_data[ 'type' ] ?? '' ) === 'page'
					? __( 'Updated page', 'wp-simple-firewall' ) : __( 'Updated post', 'wp-simple-firewall' );
				break;
			default:
				$label = self::con()->comps->events->getEventName( $log->event_slug ) ?: __( 'Other activity', 'wp-simple-firewall' );
		}
		// Include only a recorded title or name, never option values or arbitrary audit parameters.
		$title = '';
		if ( \strpos( $log->event_slug, 'post_' ) === 0 ) {
			$title = \trim( (string)( $log->meta_data[ 'title' ] ?? $log->meta_data[ 'title_new' ] ?? '' ) );
			if ( $title === '' && !empty( $log->meta_data[ 'post_id' ] ) ) {
				$label .= ' #'.(int)$log->meta_data[ 'post_id' ];
			}
		}
		elseif ( \strpos( $log->event_slug, 'plugin_' ) === 0 || \strpos( $log->event_slug, 'theme_' ) === 0 ) {
			$title = \trim( (string)( $log->meta_data[ 'name' ] ?? '' ) );
			if ( $title === '' ) {
				$key = \strpos( $log->event_slug, 'plugin_' ) === 0 ? 'plugin' : 'theme';
				$title = \trim( (string)( $log->meta_data[ $key ] ?? '' ) );
			}
		}
		return $title === '' ? $label : \sprintf(
			__( '%1$s “%2$s”', 'wp-simple-firewall' ),
			$label,
			\html_entity_decode( \wp_html_excerpt( $title, 100, '…' ), \ENT_QUOTES, 'UTF-8' )
		);
	}
}
