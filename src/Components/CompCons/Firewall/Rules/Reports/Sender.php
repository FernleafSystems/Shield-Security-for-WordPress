<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Reports;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Sends the firewall reports to the AptoWeb API: the false-positive reports an admin asked for, and, for sites with
 * Firewall Rule Reports on, one report for each day that has ended since the last one sent.
 */
class Sender {

	use PluginControllerConsumer;

	public const BASE_URL = 'https://api.orlesecurity.com/api/apto/v1/firewall-reports/';

	public const MAX_DAYS = 7;

	public const MAX_PENDING = 20;

	private const TIMEOUT = 15;

	public function run() :void {
		$opts = self::con()->opts;
		$state = $opts->optGet( 'fw_rules_state' );
		$sent = $this->sendFalsePositives( $state[ 'fp_pending' ] ?? [] );
		$sentTo = $this->sendDays( (string)( $state[ 'reports_sent_to' ] ?? '' ), $this->yesterday(), $this->consent() );

		// Read again: building a report can store other parts of the state in this request, such as the self-test's.
		$state = $opts->optGet( 'fw_rules_state' );
		$state[ 'fp_pending' ] = \array_values( \array_filter(
			$state[ 'fp_pending' ] ?? [],
			fn( array $body ) => !\in_array( $body[ 'report' ][ 'id' ], $sent, true )
		) );
		$state[ 'reports_sent_to' ] = $sentTo;
		$opts->optSet( 'fw_rules_state', $state )->store();
	}

	/**
	 * Without consent, today is passed over too, so a site that opts in part way through a day sends nothing of it.
	 *
	 * @return string the last day now sent, or passed over
	 */
	public function sendDays( string $sentTo, string $yesterday, bool $consent ) :string {
		if ( !$consent ) {
			return ( new \DateTimeImmutable( $yesterday ) )->modify( '+1 day' )->format( 'Y-m-d' );
		}
		foreach ( self::dueDays( $sentTo, $yesterday ) as $day ) {
			try {
				$status = $this->post( 'day', $this->dayReport( $day ) );
			}
			catch ( \RuntimeException $e ) {
				$status = 0;
			}
			if ( !self::isSettled( $status ) ) {
				return $sentTo;
			}
			$sentTo = $day;
		}
		return \max( $sentTo, $yesterday );
	}

	/**
	 * @param array[] $pending each the whole body, as it was queued (RuleChange)
	 * @return string[] the IDs of the reports now sent
	 */
	public function sendFalsePositives( array $pending ) :array {
		$sent = [];
		foreach ( $pending as $body ) {
			if ( self::isSettled( $this->post( 'false-positive', $body ) ) ) {
				$sent[] = $body[ 'report' ][ 'id' ];
			}
		}
		return $sent;
	}

	/**
	 * The days after the last one sent, up to yesterday, and no more than the last MAX_DAYS. Nothing is due on the
	 * first run: reporting starts from the next day.
	 *
	 * @return string[] Y-m-d, oldest first
	 */
	public static function dueDays( string $sentTo, string $yesterday ) :array {
		$days = [];
		if ( $sentTo !== '' ) {
			$day = new \DateTimeImmutable( $yesterday );
			for ( $i = 0 ; $i < self::MAX_DAYS && $day->format( 'Y-m-d' ) > $sentTo ; $i++ ) {
				\array_unshift( $days, $day->format( 'Y-m-d' ) );
				$day = $day->modify( '-1 day' );
			}
		}
		return $days;
	}

	/**
	 * Adds a report to the queue, dropping the oldest beyond MAX_PENDING.
	 */
	public static function queued( array $pending, array $report ) :array {
		$pending[] = $report;
		return \array_slice( $pending, -self::MAX_PENDING );
	}

	/**
	 * Accepted, or refused by the API: a refusal won't change by sending the same report again.
	 */
	public static function isSettled( int $status ) :bool {
		return \in_array( $status, [ 200, 400, 413 ], true );
	}

	protected function dayReport( string $day ) :array {
		return ( new DayReport() )->build( new \DateTimeImmutable( $day, \wp_timezone() ) );
	}

	/**
	 * The setting must be on: the telemetry filter can stop day reports, but never send them while it says they're off.
	 */
	protected function consent() :bool {
		return self::con()->comps->firewall_rules->reportsEnabled()
			   && (bool)apply_filters( 'shield/can_send_telemetry', true );
	}

	/**
	 * @return int the HTTP status, or 0 when there was no answer
	 */
	protected function post( string $report, array $body ) :int {
		$response = wp_remote_post( self::BASE_URL.$report, [
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'user-agent'  => 'Shield/'.self::con()->cfg->version(),
			'headers'     => [ 'Content-Type' => 'application/json' ],
			'body'        => wp_json_encode( $body ),
		] );
		return is_wp_error( $response ) ? 0 : (int)wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Firewall Rule Reports switched on part way through a day: that day began before consent, so it's passed over.
	 * Runs inside the save that switches it on, which stores the state.
	 */
	public function passOverToday() :void {
		$opts = self::con()->opts;
		$state = $opts->optGet( 'fw_rules_state' );
		$state[ 'reports_sent_to' ] = $this->today()->format( 'Y-m-d' );
		$opts->optSet( 'fw_rules_state', $state );
	}

	private function yesterday() :string {
		return $this->today()->modify( '-1 day' )->format( 'Y-m-d' );
	}

	private function today() :\DateTimeImmutable {
		return ( new \DateTimeImmutable( '@'.Services::Request()->ts() ) )->setTimezone( \wp_timezone() );
	}
}
