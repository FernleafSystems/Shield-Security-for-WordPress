<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Investigation;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Exceptions\{
	ActionException,
	InvalidInvestigationSubjectIdentifierException
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\RequestFields;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ActivityLogs\LoadLogs;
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
			 || ( new ResolveUserLookup() )->resolve( (string)$userId ) === null ) {
			throw new InvalidInvestigationSubjectIdentifierException( 'Invalid user subject identifier.' );
		}

		$wpdb = Services::WpDb()->loadWpdb();
		$meta = self::con()->db_con->activity_logs_meta->getTable();
		// The request UID can change across writes. Only the UID stored with the activity identifies its
		// recorded actor. A single membership test also keeps a self-change to one log before LIMIT.
		$wheres = [
			$wpdb->prepare( 'log.site_id = %d', $siteId ),
			$wpdb->prepare(
				"log.id IN (SELECT log_ref FROM `{$meta}`
					WHERE meta_value = CAST(%s AS BINARY) AND meta_key IN ('uid', 'subject_user_id'))",
				(string)$userId
			),
		];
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
		$loader->wheres = $wheres;
		$loader->order_dir = $order;
		$loader->limit = $limit + 1;
		$logs = $loader->run();
		if ( $wpdb->last_error !== '' ) {
			throw new ActionException( __( 'Could not load the user timeline.', 'wp-simple-firewall' ) );
		}
		$entries = [];
		foreach ( \array_slice( $logs, 0, $limit ) as $log ) {
			$entries[] = [
				'id'              => $log->id,
				'updated_at'      => $log->updated_at,
				'event_slug'      => $log->event_slug,
				'actor_user_id'   => RequestFields::PositiveIntFrom( $log->meta_data[ 'uid' ] ?? null ),
				'subject_user_id' => RequestFields::PositiveIntFrom( $log->meta_data[ 'subject_user_id' ] ?? null ),
			];
		}
		return [
			'success'  => true,
			'entries'  => $entries,
			'has_more' => \count( $logs ) > $limit,
		];
	}
}
