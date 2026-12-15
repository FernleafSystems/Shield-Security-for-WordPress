<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\ImportExportSites;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportSites\Ops\{
	Handler as SitesDB,
	Record
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\{
	ExportWaitState,
	InvitationMetadata,
	QueuedSyncState,
	SiteRepository
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\{
	ObservationPresenter,
	SyncObservation
};
use FernleafSystems\Wordpress\Services\Services;

class SiteSyncStatusBuilder {

	public const STATE_INACTIVE = 'inactive';
	public const STATE_PROBLEM = 'problem';
	public const STATE_OVERDUE = 'overdue';
	public const STATE_PENDING = 'pending';
	public const STATE_WORKING = 'working';
	public const STATE_NEVER_SYNCED = 'never_synced';
	public const FILTER_SYNC_STATE = 'sync_state';
	public const FILTER_QUEUE = 'queue_status_key';
	public const INVITATION_STATE_QUEUED = 'queued';
	public const INVITATION_STATE_STARTED_RETRYABLE = 'started_retryable';
	public const INVITATION_STATE_RETRY_SCHEDULED = 'retry_scheduled';
	public const INVITATION_STATE_FINAL_SETTLEMENT = 'final_settlement';
	public const INVITATION_STATE_RESPONSE_UNCONFIRMED = 'response_unconfirmed';
	public const INVITATION_STATE_EXHAUSTED_FAILURE = 'exhausted_failure';
	public const INVITATION_STATE_EXHAUSTED_UNKNOWN = 'exhausted_unknown';
	public const INVITATION_STATE_PASSIVE = 'passive';

	private const STATES = [
		self::STATE_PROBLEM,
		self::STATE_OVERDUE,
		self::STATE_PENDING,
		self::STATE_WORKING,
		self::STATE_NEVER_SYNCED,
		self::STATE_INACTIVE,
	];

	private const QUEUE_STATUSES = [
		SitesDB::QUEUE_IDLE,
		SitesDB::QUEUE_QUEUED,
		SitesDB::QUEUE_PROCESSING,
		SitesDB::QUEUE_WAITING_EXPORT,
		SitesDB::QUEUE_PENDING_INVITE,
		SitesDB::QUEUE_PENDING_CONNECTION,
	];

	private int $now;
	private ?ImportIDPresenter $importIDPresenter = null;

	public function __construct( ?int $now = null ) {
		$this->now = $now ?? $this->currentTimestamp();
	}

	/**
	 * @return array{state_key:string,summary_html:string,details_html:string,show_repair:bool}
	 */
	public function build( Record $record ) :array {
		$state = $this->stateForRecord( $record );
		$details = $this->buildDetailsHtml( $record );
		$verification = ( new SiteRepository() )->readObservation( $record, SyncObservation::PHASE_VERIFICATION );
		return [
			'state_key'    => $state,
			'show_repair'  => $this->canRepairMismatch( $record, $verification ),
			'summary_html' => $this->buildSummaryHtml( $record, $state, $details, $verification ),
			'details_html' => $details,
		];
	}

	public function stateForRecord( Record $record ) :string {
		if ( $record->status !== SitesDB::STATUS_ACTIVE ) {
			return self::STATE_INACTIVE;
		}

		if ( $this->isExpiredWaitingExportProblem( $record ) ) {
			// The worker counts this timeout when it requeues the site.
			return $record->consecutive_failures + 1 >= SyncObservation::FAILURES_BEFORE_ATTENTION
				? self::STATE_PROBLEM : self::STATE_PENDING;
		}

		if ( \in_array( $record->queue_status, [
			SitesDB::QUEUE_PENDING_INVITE,
			SitesDB::QUEUE_PENDING_CONNECTION,
		], true ) ) {
			return self::STATE_PENDING;
		}

		if ( $record->queue_status === SitesDB::QUEUE_PROCESSING
			 || $record->queue_status === SitesDB::QUEUE_WAITING_EXPORT
			 || ( $record->queue_status === SitesDB::QUEUE_QUEUED
				  && ( $record->consecutive_failures < SyncObservation::FAILURES_BEFORE_ATTENTION || !QueuedSyncState::hasProblem( $record ) ) ) ) {
			return self::STATE_PENDING;
		}

		if ( \in_array( $record->queue_status, [ SitesDB::QUEUE_QUEUED, SitesDB::QUEUE_IDLE ], true )
			 && QueuedSyncState::hasProblem( $record ) ) {
			return self::STATE_PROBLEM;
		}

		if ( $record->queue_status === SitesDB::QUEUE_IDLE && $record->last_export_success_at > 0 ) {
			return $record->last_export_success_at <= $this->now - \WEEK_IN_SECONDS
				? self::STATE_OVERDUE : self::STATE_WORKING;
		}

		return self::STATE_NEVER_SYNCED;
	}

	public function invitationStateForRecord( Record $record ) :string {
		$invitation = ( new InvitationMetadata() )->normalize( $record->meta );
		$attempts = $invitation[ 'attempts_started' ];
		$result = $invitation[ 'last_result' ];

		if ( $record->queue_status === SitesDB::QUEUE_PENDING_INVITE ) {
			if ( $result === InvitationMetadata::RESULT_STARTED ) {
				return $attempts >= InvitationMetadata::MAX_ATTEMPTS
					? self::INVITATION_STATE_FINAL_SETTLEMENT
					: self::INVITATION_STATE_STARTED_RETRYABLE;
			}
			if ( $result !== null && InvitationMetadata::isFailure( $result ) ) {
				return self::INVITATION_STATE_RETRY_SCHEDULED;
			}
			return self::INVITATION_STATE_QUEUED;
		}

		if ( $record->queue_status === SitesDB::QUEUE_PENDING_CONNECTION ) {
			if ( $result === InvitationMetadata::RESULT_HTTP_RESPONSE ) {
				return self::INVITATION_STATE_RESPONSE_UNCONFIRMED;
			}
			if ( $attempts >= InvitationMetadata::MAX_ATTEMPTS ) {
				return $result !== null && InvitationMetadata::isFailure( $result )
					? self::INVITATION_STATE_EXHAUSTED_FAILURE
					: self::INVITATION_STATE_EXHAUSTED_UNKNOWN;
			}
		}

		return self::INVITATION_STATE_PASSIVE;
	}

	/**
	 * The table's filters: every value each one can take, with its label.
	 * @return array{
	 *   sync_state:list<array{label:string,value:string}>,
	 *   queue_status_key:list<array{label:string,value:string}>
	 * }
	 */
	public function filterOptions() :array {
		return [
			self::FILTER_SYNC_STATE => \array_map(
				fn( string $state ) :array => [
					'label' => $this->stateLabel( $state ),
					'value' => $state,
				],
				self::STATES
			),
			self::FILTER_QUEUE      => \array_map(
				fn( string $queueStatus ) :array => [
					'label' => $this->queueLabel( $queueStatus ),
					'value' => $queueStatus,
				],
				self::QUEUE_STATUSES
			),
		];
	}

	/**
	 * The given values that a filter accepts. A filter this table doesn't have accepts none.
	 * @return list<string>
	 */
	public function validFilterValues( string $filter, array $values ) :array {
		return $this->filterAllowedValues( $values, [
			self::FILTER_SYNC_STATE => self::STATES,
			self::FILTER_QUEUE      => self::QUEUE_STATUSES,
		][ $filter ] ?? [] );
	}

	/**
	 * The SQL condition for the sites a filter finds with the given values; empty when it accepts none of them.
	 */
	public function sqlWhereForFilter( string $filter, array $values ) :string {
		$values = $this->validFilterValues( $filter, $values );
		if ( empty( $values ) ) {
			return '';
		}

		return $filter === self::FILTER_SYNC_STATE
			? $this->combineSqlOr( \array_map( fn( string $state ) :string => $this->sqlStatePredicate( $state ), $values ) )
			: \sprintf( '`queue_status` IN (%s)', \implode( ',', \array_map( [ $this, 'sqlValue' ], $values ) ) );
	}

	public function queueLabel( string $queueStatus ) :string {
		return [
				   SitesDB::QUEUE_IDLE           => __( 'No sync queued', 'wp-simple-firewall' ),
				   SitesDB::QUEUE_QUEUED         => __( 'Queued', 'wp-simple-firewall' ),
				   SitesDB::QUEUE_PROCESSING     => __( 'Processing', 'wp-simple-firewall' ),
				   SitesDB::QUEUE_WAITING_EXPORT => __( 'Waiting for client', 'wp-simple-firewall' ),
				   SitesDB::QUEUE_PENDING_INVITE => __( 'Pending invite', 'wp-simple-firewall' ),
				   SitesDB::QUEUE_PENDING_CONNECTION => __( 'Pending connection', 'wp-simple-firewall' ),
			   ][ $queueStatus ] ?? $this->formatKey( $queueStatus );
	}

	public function stateLabel( string $state ) :string {
		return [
				   self::STATE_INACTIVE     => __( 'Inactive', 'wp-simple-firewall' ),
				   self::STATE_PROBLEM      => __( 'Needs attention', 'wp-simple-firewall' ),
				   self::STATE_OVERDUE      => __( 'No recent sync', 'wp-simple-firewall' ),
				   self::STATE_PENDING      => __( 'Waiting', 'wp-simple-firewall' ),
				   self::STATE_WORKING      => __( 'Settings sent', 'wp-simple-firewall' ),
				   self::STATE_NEVER_SYNCED => __( 'No settings sent', 'wp-simple-firewall' ),
			   ][ $state ] ?? $this->formatKey( $state );
	}

	private function buildSummaryHtml( Record $record, string $state, string $detailsHtml, ?array $verification ) :string {
		$reason = $this->summaryReason( $record, $state, $verification );
		$lastSent = $record->last_export_success_at > 0
			? \sprintf(
				/* translators: %s: date and time of the last successful export */
				__( 'Last sent %s', 'wp-simple-firewall' ),
				$this->formatTimestamp( $record->last_export_success_at )
			)
			: '';

		return \sprintf(
			'<div class="import-export-sync-status" data-shield-sync-state="%s"><div class="d-flex align-items-center gap-2">%s%s</div><div class="small mt-1">%s</div><div class="small text-muted">%s</div></div>',
			esc_attr( $state ),
			$this->badgeHtml( $this->stateLabel( $state ), $this->stateBadgeTone( $state ) ),
			$this->detailsButtonHtml( $detailsHtml ),
			esc_html( $reason ),
			esc_html( $lastSent )
		);
	}

	private function buildDetailsHtml( Record $record ) :string {
		$rows = [
			$this->detailRow( __( 'Client site', 'wp-simple-firewall' ), $record->url ),
			$this->detailRow( __( 'Import ID', 'wp-simple-firewall' ), $this->importIDPresenter()->displayValue( $record->import_id ) ),
			$this->detailRow( __( 'Last request for settings', 'wp-simple-firewall' ), $this->formatTimestamp( $record->last_export_request_at ) ),
		];
		if ( \in_array( $record->queue_status, [ SitesDB::QUEUE_PENDING_INVITE, SitesDB::QUEUE_PENDING_CONNECTION ], true ) ) {
			$invitation = ( new InvitationMetadata() )->normalize( $record->meta );
			$rows[] = $this->detailRow( __( 'Invitation attempts', 'wp-simple-firewall' ), \sprintf( '%d / %d', $invitation[ 'attempts_started' ], InvitationMetadata::MAX_ATTEMPTS ) );
			$rows[] = $this->detailRow( __( 'Last attempt', 'wp-simple-firewall' ), $this->formatTimestamp( $invitation[ 'last_attempt_started_at' ] ?? 0 ) );
		}
		elseif ( $record->last_ping_attempt_at > 0 ) {
			$rows[] = $this->detailRow( __( 'Last notification attempt', 'wp-simple-firewall' ), $this->formatTimestamp( $record->last_ping_attempt_at ) );
		}
		if ( $record->next_ping_at > $this->now ) {
			$rows[] = $this->detailRow( __( 'Next attempt due', 'wp-simple-firewall' ), $this->formatTimestamp( $record->next_ping_at ) );
		}

		return \sprintf( '<div class="import-export-sync-details"><dl class="mb-0">%s</dl></div>', \implode( '', $rows ) );
	}

	private function canRepairMismatch( Record $record, ?array $verification ) :bool {
		return $record->status === SitesDB::STATUS_ACTIVE
			   && ( $verification[ 'result' ] ?? '' ) === SyncObservation::RESULT_MISMATCHED_ID
			   && $verification[ 'verification' ] === SyncObservation::VERIFICATION_FAILED
			   && $verification[ 'observed_at' ] >= $record->last_ping_attempt_at
			   && $verification[ 'observed_at' ] > $record->last_export_success_at
			   && ( $this->isExpiredWaitingExportProblem( $record ) || QueuedSyncState::hasProblem( $record ) );
	}

	private function summaryReason( Record $record, string $state, ?array $verification ) :string {
		if ( $this->canRepairMismatch( $record, $verification ) ) {
			return ( new ObservationPresenter() )->failureMessage( $verification, '' );
		}
		switch ( $state ) {
			case self::STATE_INACTIVE:
				return __( 'This site is no longer active for sync.', 'wp-simple-firewall' );
			case self::STATE_PROBLEM:
				if ( $this->isExpiredWaitingExportProblem( $record )
					 || ( $record->last_export_failure_at >= $record->last_ping_failure_at
						  && $record->last_export_result_code === SitesDB::EXPORT_RESULT_TIMEOUT ) ) {
					return $this->exportNotServedReason( $record, $verification );
				}
				if ( $record->last_export_failure_at >= $record->last_ping_failure_at
					 && $record->last_export_result_code === SitesDB::EXPORT_RESULT_EXCEPTION ) {
					return __( 'This master site could not prepare the settings. Retry the sync and check the server logs here if it fails again.', 'wp-simple-firewall' );
				}
				return $record->last_ping_failure_at > $record->last_export_failure_at
					? __( 'Could not contact this site. Check its address and that it is online.', 'wp-simple-firewall' )
					: __( 'Could not send settings. Check the master connection on the client site and try again.', 'wp-simple-firewall' );
			case self::STATE_PENDING:
				return $this->pendingReason( $record, $verification );
			case self::STATE_OVERDUE:
				return __( 'No settings sent in the past week. Request a sync and check that the client still uses this master.', 'wp-simple-firewall' );
			case self::STATE_WORKING:
				return '';
			case self::STATE_NEVER_SYNCED:
			default:
				return __( 'Request a sync to send settings to this site.', 'wp-simple-firewall' );
		}
	}

	private function pendingReason( Record $record, ?array $verification ) :string {
		if ( $this->isExpiredWaitingExportProblem( $record ) || ( $record->queue_status === SitesDB::QUEUE_QUEUED && QueuedSyncState::hasProblem( $record ) ) ) {
			return $record->next_ping_at > $this->now
				? \sprintf(
					/* translators: %s: scheduled retry time in the site timezone. */
					__( 'Shield will retry automatically at %s.', 'wp-simple-firewall' ),
					$this->formatTimestamp( $record->next_ping_at )
				)
				: __( 'Shield will retry automatically.', 'wp-simple-firewall' );
		}
		switch ( $record->queue_status ) {
			case SitesDB::QUEUE_PROCESSING:
				return __( 'Contacting this site.', 'wp-simple-firewall' );
			case SitesDB::QUEUE_WAITING_EXPORT:
				return __( 'Waiting for the client to request its settings.', 'wp-simple-firewall' );
			case SitesDB::QUEUE_PENDING_INVITE:
			case SitesDB::QUEUE_PENDING_CONNECTION:
				return $this->invitationReason( $record, $verification );
			case SitesDB::QUEUE_QUEUED:
				return __( 'Sync requested. Shield will contact this site automatically.', 'wp-simple-firewall' );
			default:
				return __( 'Sync work is pending.', 'wp-simple-firewall' );
		}
	}

	private function invitationReason( Record $record, ?array $verification ) :string {
		$invitation = ( new InvitationMetadata() )->normalize( $record->meta );
		// A site already linked to this master pulls when pinged after an invitation, and may be refused. Before the
		// cycle's first attempt, only a refusal since the site was added or its invitation restarted counts.
		$refused = $this->refusedPullReason( $verification, $invitation[ 'last_attempt_started_at' ] ?? $record->queued_at );
		if ( $refused !== '' ) {
			return $refused;
		}
		switch ( $this->invitationStateForRecord( $record ) ) {
			case self::INVITATION_STATE_QUEUED:
				return __( 'Invitation queued.', 'wp-simple-firewall' );
			case self::INVITATION_STATE_STARTED_RETRYABLE:
			case self::INVITATION_STATE_RETRY_SCHEDULED:
				return __( 'Invitation delivery is unconfirmed. Shield will try again automatically.', 'wp-simple-firewall' );
			case self::INVITATION_STATE_FINAL_SETTLEMENT:
				return __( 'Waiting for the final invitation attempt to finish.', 'wp-simple-firewall' );
			case self::INVITATION_STATE_RESPONSE_UNCONFIRMED:
				return __( 'Waiting for the client to join. If no invitation appears in Shield, join manually from the client site.', 'wp-simple-firewall' );
			case self::INVITATION_STATE_EXHAUSTED_FAILURE:
			case self::INVITATION_STATE_EXHAUSTED_UNKNOWN:
				return __( 'Automatic retries have stopped. Check that Network Sync is on at the client site, then resend the invitation.', 'wp-simple-firewall' );
			default:
				return __( 'Join from the client site or send it an invitation.', 'wp-simple-firewall' );
		}
	}

	private function detailsButtonHtml( string $detailsHtml ) :string {
		$label = __( 'Details', 'wp-simple-firewall' );
		$title = __( 'Sync Details', 'wp-simple-firewall' );
		return \sprintf(
			'<button type="button" class="btn btn-sm btn-link p-0 import-export-sync-details__trigger" aria-label="%s" data-bs-toggle="popover" data-shield-sync-details-trigger="1" data-shield-sync-details-title="%s" data-shield-sync-details="%s">%s</button>',
			esc_attr( $title ),
			$this->htmlForDataAttribute( esc_html( $title ) ),
			$this->htmlForDataAttribute( $detailsHtml ),
			esc_html( $label )
		);
	}

	/**
	 * The popover reads these attributes and inserts their values as HTML. The browser decodes an attribute once,
	 * so the HTML is encoded again here, entities and all: esc_attr() leaves existing entities as they are, which
	 * would let the decoding undo the escaping inside the HTML.
	 */
	private function htmlForDataAttribute( string $html ) :string {
		return \htmlspecialchars( $html, \ENT_QUOTES, 'UTF-8', true );
	}

	private function detailRow( string $label, string $value ) :string {
		return \sprintf(
			'<div class="d-flex gap-2 align-items-start"><dt class="text-muted flex-shrink-0">%s</dt><dd class="mb-1">%s</dd></div>',
			esc_html( $label ),
			esc_html( $value )
		);
	}

	/**
	 * Why a pinged site hasn't been served its export, from what was recorded since the ping began. A site can pull
	 * before it has finished answering the ping, so the ping's success is recorded too late to compare against.
	 */
	private function exportNotServedReason( Record $record, ?array $verification ) :string {
		$refused = $this->refusedPullReason( $verification, $record->last_ping_attempt_at );
		if ( $refused !== '' ) {
			return $refused;
		}
		if ( $record->last_export_request_at > 0 && $record->last_export_request_at >= $record->last_ping_attempt_at ) {
			return __( 'The export did not finish. Run Sync settings now on the client.', 'wp-simple-firewall' );
		}
		if ( $record->last_ping_http_code === 0 ) {
			return __( 'The client did not respond in time. Check that the site is online.', 'wp-simple-firewall' );
		}
		return __( 'The client did not request settings. Check its master site address and run Sync settings now there.', 'wp-simple-firewall' );
	}

	/**
	 * Why this site refused the client's latest pull, if it refused one at or after $since; empty otherwise.
	 */
	private function refusedPullReason( ?array $verification, int $since ) :string {
		return $verification !== null
			   && $verification[ 'verification' ] === SyncObservation::VERIFICATION_FAILED
			   && $verification[ 'observed_at' ] >= $since
			? ( new ObservationPresenter() )->failureMessage( $verification, '' )
			: '';
	}

	private function isExpiredWaitingExportProblem( Record $record ) :bool {
		return ExportWaitState::isExpired( $record, $this->now );
	}

	private function stateBadgeTone( string $state ) :string {
		return [
				   self::STATE_PROBLEM      => 'danger',
				   self::STATE_OVERDUE      => 'warning',
				   self::STATE_PENDING      => 'secondary',
				   self::STATE_WORKING      => 'success',
				   self::STATE_NEVER_SYNCED => 'secondary',
				   self::STATE_INACTIVE     => 'secondary',
			   ][ $state ] ?? 'secondary';
	}

	private function badgeHtml( string $label, string $tone ) :string {
		return \sprintf(
			'<span class="badge text-bg-%s">%s</span>',
			esc_attr( $tone ),
			esc_html( $label )
		);
	}

	private function sqlStatePredicate( string $state ) :string {
		switch ( $state ) {
			case self::STATE_INACTIVE:
				return \sprintf( '`status`<>%s', $this->sqlValue( SitesDB::STATUS_ACTIVE ) );
			case self::STATE_PROBLEM:
				return \sprintf( '(%s AND %s)', $this->sqlActive(), $this->sqlNeedsAttention() );
			case self::STATE_PENDING:
				return \sprintf( '(%s AND `queue_status` IN (%s,%s,%s,%s,%s) AND NOT %s)',
					$this->sqlActive(),
					$this->sqlValue( SitesDB::QUEUE_PENDING_INVITE ),
					$this->sqlValue( SitesDB::QUEUE_PENDING_CONNECTION ),
					$this->sqlValue( SitesDB::QUEUE_PROCESSING ),
					$this->sqlValue( SitesDB::QUEUE_WAITING_EXPORT ),
					$this->sqlValue( SitesDB::QUEUE_QUEUED ),
					$this->sqlNeedsAttention()
				);
			case self::STATE_OVERDUE:
			case self::STATE_WORKING:
				return \sprintf( '(%s AND `queue_status`=%s AND `last_export_success_at`>0 AND `last_export_success_at`%s%d AND NOT (%s))',
					$this->sqlActive(),
					$this->sqlValue( SitesDB::QUEUE_IDLE ),
					$state === self::STATE_OVERDUE ? '<=' : '>',
					$this->now - \WEEK_IN_SECONDS,
					QueuedSyncState::sqlHasProblem()
				);
			case self::STATE_NEVER_SYNCED:
				return \sprintf( '(%s AND `queue_status`=%s AND `last_export_success_at`<=0 AND NOT (%s))',
					$this->sqlActive(),
					$this->sqlValue( SitesDB::QUEUE_IDLE ),
					QueuedSyncState::sqlHasProblem()
				);
			default:
				return '';
		}
	}

	private function sqlNeedsAttention() :string {
		return \sprintf(
			'((%s AND `consecutive_failures` >= %d) OR (%s AND (`queue_status`=%s OR `consecutive_failures` >= %d)))',
			$this->sqlExpiredWaitingExportProblem(),
			SyncObservation::FAILURES_BEFORE_ATTENTION - 1,
			QueuedSyncState::sqlHasProblem(),
			$this->sqlValue( SitesDB::QUEUE_IDLE ),
			SyncObservation::FAILURES_BEFORE_ATTENTION
		);
	}

	private function sqlExpiredWaitingExportProblem() :string {
		return \sprintf(
			'(`queue_status`=%s AND `expected_export_by`>0 AND `expected_export_by`<=%d AND %s)',
			$this->sqlValue( SitesDB::QUEUE_WAITING_EXPORT ),
			$this->now,
			ExportWaitState::sqlUnsatisfiedSuccess()
		);
	}

	private function sqlActive() :string {
		return \sprintf( '`status`=%s', $this->sqlValue( SitesDB::STATUS_ACTIVE ) );
	}

	private function combineSqlOr( array $predicates ) :string {
		return \count( $predicates ) === 1
			? \array_pop( $predicates )
			: \sprintf( '(%s)', \implode( ' OR ', $predicates ) );
	}

	/**
	 * @return list<string>
	 */
	private function filterAllowedValues( array $values, array $allowed ) :array {
		$allowed = \array_flip( $allowed );
		return \array_values( \array_unique( \array_filter(
			\array_map(
				static fn( $value ) :string => (string)$value,
				\array_filter( $values, static fn( $value ) :bool => \is_scalar( $value ) )
			),
			static fn( string $value ) :bool => isset( $allowed[ $value ] )
		) ) );
	}

	private function sqlValue( string $value ) :string {
		return "'".\str_replace( "'", "''", $value )."'";
	}

	private function formatTimestamp( int $ts ) :string {
		if ( $ts <= 0 ) {
			return __( 'Never', 'wp-simple-firewall' );
		}

		return \wp_date( 'j M Y, H:i T', $ts );
	}

	private function formatKey( string $key ) :string {
		return \ucwords( \str_replace( '_', ' ', $key ) );
	}

	private function importIDPresenter() :ImportIDPresenter {
		return $this->importIDPresenter ??= new ImportIDPresenter();
	}

	private function currentTimestamp() :int {
		return Services::Request()->ts();
	}
}
