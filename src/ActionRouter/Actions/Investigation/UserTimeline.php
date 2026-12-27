<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Investigation;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Exceptions\{
	ActionException,
	InvalidInvestigationSubjectIdentifierException
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\RequestFields;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ActivityLogs\{
	LoadLogs,
	LogRecord
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\UserManagement\Lib\ResolveUserLookup;
use FernleafSystems\Wordpress\Services\Services;

class UserTimeline {

	use PluginControllerConsumer;

	private const GROUPS = [
		'all'                   => [],
		'logins'                => [ 'user_login' ],
		'passwords'             => [
			'user_password_reset_requested', 'user_password_reset_request_failed', 'user_password_reset',
			'user_password_updated', 'password_expired', 'password_policy_block', 'password_policy_force_change',
		],
		'account_changes'       => [
			'user_registered', 'user_deleted', 'user_deleted_reassigned', 'user_email_updated',
			'user_promoted', 'user_demoted', 'user_hard_suspended', 'user_hard_unsuspended',
		],
		'two_factor'            => [ '2fa_success', '2fa_verify_success', '2fa_verify_fail', '2fa_nonce_verify_fail' ],
		'application_passwords' => [ 'user_login_app', 'app_pass_created' ],
	];

	// Only match events that historically recorded a resolved account's login.
	// A name alone cannot reliably identify a deleted account or verify a submitted login.
	private const LEGACY_SUBJECT_EVENTS = [
		'user_login', 'user_login_app', 'app_pass_created',
		'user_password_reset_requested', 'user_password_reset', 'user_password_updated',
		'password_expired', 'password_policy_force_change',
		'user_registered', 'user_deleted_reassigned', 'user_email_updated', 'user_promoted',
		'user_demoted', 'user_hard_suspended', 'user_hard_unsuspended',
		'2fa_verify_success', '2fa_verify_fail', '2fa_nonce_verify_fail',
	];

	/**
	 * @throws ActionException
	 * @throws InvalidInvestigationSubjectIdentifierException
	 */
	public function page( RequestFields $fields ) :array {
		$fields->oneOf( InvestigationTableContract::REQ_KEY_SUBJECT_TYPE, [ InvestigationTableContract::SUBJECT_TYPE_USER ] );
		$userId = $fields->positiveInt( InvestigationTableContract::REQ_KEY_SUBJECT_ID );
		$siteId = \get_current_blog_id();
		$events = self::GROUPS[ $fields->oneOf( 'group', \array_keys( self::GROUPS ), 'all' ) ];
		$order = $fields->oneOf( 'order_dir', [ 'DESC', 'ASC' ], 'DESC' );
		$limit = $fields->positiveInt( 'limit', 25 );
		$time = $fields->positiveInt( 'cursor_time', 0 );
		$id = $fields->positiveInt( 'cursor_id', 0 );
		if ( $limit > 50 || ( $time === 0 ) !== ( $id === 0 ) ) {
			throw new ActionException( 'Invalid timeline page.' );
		}
		if ( $fields->positiveInt( 'site_id', $siteId ) !== $siteId
			 || ( $user = ( new ResolveUserLookup() )->resolve( (string)$userId ) ) === null ) {
			throw new InvalidInvestigationSubjectIdentifierException( 'Invalid user subject identifier.' );
		}

		$wpdb = Services::WpDb()->loadWpdb();
		$meta = self::con()->db_con->activity_logs_meta->getTable();
		$wheres = [ $wpdb->prepare( 'log.site_id = %d', $siteId ) ];
		if ( !empty( $events ) ) {
			$wheres[] = $wpdb->prepare( 'log.event_slug IN ('.\implode( ',', \array_fill( 0, \count( $events ), '%s' ) ).')', $events );
		}
		if ( $id > 0 ) {
			$op = $order === 'DESC' ? '<' : '>';
			$wheres[] = $wpdb->prepare(
				"(log.updated_at $op %d OR (log.updated_at = %d AND log.id $op %d))", $time, $time, $id
			);
		}
		$loader = new LoadLogs();
		// Only the activity's UID identifies its recorded actor. The request UID can change across writes.
		$loader->wheres = \array_merge( $wheres, [
			$wpdb->prepare(
				"log.id IN (SELECT log_ref FROM `{$meta}`
					WHERE meta_value = CAST(%s AS BINARY) AND meta_key IN ('uid', 'subject_user_id'))",
				(string)$userId
			),
		] );
		$loader->order_dir = $order;
		$loader->limit = $limit + 1;
		$logs = $loader->run();
		if ( $wpdb->last_error !== '' ) {
			throw new ActionException( __( 'Could not load the user timeline.', 'wp-simple-firewall' ) );
		}

		if ( \count( $logs ) > $limit ) {
			// A full page of recorded IDs bounds the history that could change this page. In particular,
			// don't walk months of newer, fully attributed events looking for the first legacy match.
			$last = \end( $logs );
			$op = $order === 'DESC' ? '>' : '<';
			$wheres[] = $wpdb->prepare(
				"(log.updated_at $op %d OR (log.updated_at = %d AND log.id $op= %d))",
				$last->updated_at, $last->updated_at, $last->id
			);
		}

		// Both queries use the same cursor, order and lookahead. Combine by log ID before slicing
		// since a recorded actor can also be a provisional subject.
		$legacy = $this->legacyLogs( $loader, $wheres, $user );
		if ( !empty( $legacy ) ) {
			$logs += $legacy;
			$direction = $order === 'DESC' ? -1 : 1;
			\uasort( $logs, static fn( LogRecord $a, LogRecord $b ) =>
				$direction*( [ $a->updated_at, $a->id ] <=> [ $b->updated_at, $b->id ] )
			);
		}
		$entries = [];
		foreach ( \array_slice( $logs, 0, $limit ) as $log ) {
			$subject = RequestFields::PositiveIntFrom( $log->meta_data[ 'subject_user_id' ] ?? null );
			$entries[] = [
				'id'              => $log->id,
				'updated_at'      => $log->updated_at,
				'event_slug'      => $log->event_slug,
				'actor_user_id'   => RequestFields::PositiveIntFrom( $log->meta_data[ 'uid' ] ?? null ),
				'subject_user_id' => $subject,
				'subject_match'   => $subject === $userId ? 'subject_user_id' : ( isset( $legacy[ $log->id ] ) ? 'user_login' : null ),
			];
		}
		return [
			'success'          => true,
			'entries'          => $entries,
			'has_more'         => \count( $logs ) > $limit,
			'legacy_available' => $legacy !== null,
		];
	}

	/**
	 * @return LogRecord[]|null
	 */
	private function legacyLogs( LoadLogs $loader, array $wheres, \WP_User $user ) :?array {
		$wpdb = Services::WpDb()->loadWpdb();
		$meta = self::con()->db_con->activity_logs_meta->getTable();
		// Use a separate indexed lookup so failure to read older activity can't hide recorded IDs.
		// Compare the literal as bytes for an exact match without joining tables of different collations.
		$wheres[] = $wpdb->prepare(
			'log.event_slug IN ('.\implode( ',', \array_fill( 0, \count( self::LEGACY_SUBJECT_EVENTS ), '%s' ) ).')',
			self::LEGACY_SUBJECT_EVENTS
		);
		$wheres[] = $wpdb->prepare(
			"log.id IN (SELECT log_ref FROM `{$meta}`
				WHERE meta_value = CAST(%s AS BINARY) AND meta_key = 'user_login')",
			$user->user_login
		);
		$wheres[] = $wpdb->prepare(
			"NOT EXISTS (SELECT 1 FROM `{$meta}` WHERE log_ref = log.id AND
				(meta_key = 'subject_user_id' OR (meta_key = 'user_login' AND meta_value <> CAST(%s AS BINARY))))",
			$user->user_login
		);
		$registered = \strtotime( $user->user_registered.' UTC' );
		if ( $registered > 0 ) {
			$wheres[] = $wpdb->prepare( 'log.created_at >= %d', $registered );
		}
		$loader->wheres = $wheres;
		try {
			$logs = $loader->run();
			return $wpdb->last_error === '' ? $logs : null;
		}
		catch ( \Throwable $e ) {
			return null;
		}
	}
}
