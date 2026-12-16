<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Utilities\Time;

use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

class CalendarIntervalWindowResolver {

	/**
	 * The calendar unit behind each interval, apart from biweekly. Weeks run Monday to Sunday.
	 */
	private const UNITS = [
		'daily'   => 'day',
		'weekly'  => 'week',
		'monthly' => 'month',
		'yearly'  => 'year',
	];

	/**
	 * A Monday, so fortnights start on a week start.
	 */
	private const FORTNIGHT_ANCHOR = '1970-01-05';

	/**
	 * @return list<string>
	 */
	public static function supportedIntervals() :array {
		return [
			'daily',
			'weekly',
			'biweekly',
			'monthly',
			'yearly',
		];
	}

	public function isSupportedInterval( string $interval ) :bool {
		return \in_array( $interval, self::supportedIntervals(), true );
	}

	/**
	 * The last complete interval before the reference time, on the calendar of the timezone.
	 */
	public function resolveCompletedWindow( string $interval, int $referenceAt, string $timezone ) :CalendarIntervalWindow {
		return $this->resolvePreviousMatchingWindow( $this->resolveWindowContaining( $interval, $referenceAt, $timezone ), $interval );
	}

	public function resolveWindowContaining( string $interval, int $at, string $timezone ) :CalendarIntervalWindow {
		$this->assertSupported( $interval );

		if ( $interval === 'biweekly' ) {
			$start = $this->resolveFortnightStart( $at, $timezone );
			$end = Timestamp::Shift( $start, '+2 weeks', $timezone ) - 1;
		}
		else {
			$start = Timestamp::StartOf( self::UNITS[ $interval ], $at, $timezone );
			$end = Timestamp::EndOf( self::UNITS[ $interval ], $at, $timezone );
		}

		return new CalendarIntervalWindow( $start, $end, $timezone );
	}

	/**
	 * The matching interval just before the window.
	 */
	public function resolvePreviousMatchingWindow(
		CalendarIntervalWindow $currentWindow,
		string $interval
	) :CalendarIntervalWindow {
		return $this->resolveWindowContaining( $interval, $currentWindow->start_at - 1, $currentWindow->timezone );
	}

	public function resolveAdjacentInclusiveWindow(
		int $startAt,
		int $endAt,
		string $timezone = 'UTC'
	) :CalendarIntervalWindow {
		if ( $endAt < $startAt ) {
			throw new \InvalidArgumentException( 'Calendar interval end must not be earlier than the start.' );
		}

		$inclusiveSpan = $endAt - $startAt + 1;
		$previousEnd = $startAt - 1;

		return new CalendarIntervalWindow(
			$previousEnd - $inclusiveSpan + 1,
			$previousEnd,
			$timezone
		);
	}

	private function resolveFortnightStart( int $at, string $timezone ) :int {
		$weekStart = Timestamp::StartOf( 'week', $at, $timezone );
		// Count calendar days between the two dates in UTC, so clock changes can't shift a week.
		$utc = new \DateTimeZone( 'UTC' );
		$weekStartDate = ( new \DateTimeImmutable( '@'.$weekStart ) )
			->setTimezone( new \DateTimeZone( $timezone ) )
			->format( 'Y-m-d' );
		$daysSinceAnchor = ( new \DateTimeImmutable( self::FORTNIGHT_ANCHOR, $utc ) )
			->diff( new \DateTimeImmutable( $weekStartDate, $utc ) )
			->days;

		return \intdiv( (int)$daysSinceAnchor, 7 )%2 === 0 ? $weekStart : Timestamp::Shift( $weekStart, '-1 week', $timezone );
	}

	private function assertSupported( string $interval ) :void {
		if ( !$this->isSupportedInterval( $interval ) ) {
			throw new \InvalidArgumentException( 'Unsupported calendar interval: '.$interval ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: the interval is always a fixed plugin value and the message is never printed.
		}
	}
}
