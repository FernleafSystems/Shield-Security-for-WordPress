<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\CustomReportAreaNormalizer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\Exceptions\ReportDataEmptyException;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\ReportGenerator;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

class ReportCreateCustom extends BaseAction {

	public const SLUG = 'report_create_custom';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$form = $this->formParams();
		try {
			$title = \trim( $form[ 'title' ] ?? '' );
			if ( empty( $title ) ) {
				throw new \Exception( __( 'Please provide a title for the report.', 'wp-simple-firewall' ) );
			}

			$startAt = Timestamp::StartOf( 'day', $this->timestampFromFormDate( (string)( $form[ 'start_date' ] ?? '' ) ) );
			$endAt = Timestamp::EndOf( 'day', $this->timestampFromFormDate( (string)( $form[ 'end_date' ] ?? '' ) ) );
			if ( $endAt < $startAt ) {
				throw new \Exception( __( 'Please ensure the end date is on or after the start date.', 'wp-simple-firewall' ) );
			}

			( new ReportGenerator() )->custom(
				$title,
				$startAt,
				$endAt,
				[
					'areas' => ( new CustomReportAreaNormalizer(
						self::con()->comps->reports->getReportAreas( true )
					) )->normalize( $form ),
				]
			);
			$msg = __( 'Custom report created, reloading reports page.', 'wp-simple-firewall' );
			$success = true;
		}
		catch ( ReportDataEmptyException $e ) {
			$success = false;
			$msg = __( 'Failed to create custom report.', 'wp-simple-firewall' );
		}
		catch ( \Exception $e ) {
			$success = false;
			$msg = $e->getMessage();
		}

		$this->response()->setPayload( [
			'message'     => $msg,
			'page_reload' => $success
		] )->setPayloadSuccess( $success );
	}

	/**
	 * A time on the given date, in the site's timezone.
	 */
	private function timestampFromFormDate( string $date ) :int {
		if ( !\preg_match( '#^\d{4}-\d{2}-\d{2}$#', $date ) ) {
			throw new \Exception( __( 'Please provide a valid date using YYYY-MM-DD format.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: ReportCreateCustom::exec() returns it as the AJAX JSON message.
		}
		$date = \array_map( 'intval', \explode( '-', $date ) );
		if ( !\checkdate( $date[ 1 ], $date[ 2 ], $date[ 0 ] ) ) {
			throw new \Exception( __( 'Please provide a valid date.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: ReportCreateCustom::exec() returns it as the AJAX JSON message.
		}

		// Midday, which exists on every date, even where clocks change at midnight.
		return Timestamp::Parse( \sprintf( '%04d-%02d-%02d 12:00:00', $date[ 0 ], $date[ 1 ], $date[ 2 ] ) );
	}
}
