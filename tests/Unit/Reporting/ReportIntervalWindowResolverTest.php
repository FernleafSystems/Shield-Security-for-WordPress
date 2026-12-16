<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Reporting;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\ReportIntervalWindowResolver;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Time\{
	CalendarIntervalWindow,
	CalendarIntervalWindowResolver
};
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class ReportIntervalWindowResolverTest extends TestCase {

	#[\PHPUnit\Framework\Attributes\DataProvider( 'providerCompletedIntervals' )]
	public function test_resolve_completed_window_returns_expected_boundaries(
		string $interval,
		string $expectedStart,
		string $expectedEnd
	) :void {
		$window = ( new ReportIntervalWindowResolver() )->resolveCompletedWindow(
			$interval,
			self::local( '2024-04-19 13:45:00' ),
			'Europe/London'
		);

		$this->assertSame( self::local( $expectedStart ), $window->start_at );
		$this->assertSame( self::local( $expectedEnd ), $window->end_at );
		$this->assertSame( 'Europe/London', $window->timezone );
	}

	public function test_resolve_previous_matching_window_uses_matching_calendar_interval() :void {
		$resolver = new ReportIntervalWindowResolver();

		$monthlyWindow = new CalendarIntervalWindow(
			self::local( '2024-03-01 00:00:00', 'UTC' ),
			self::local( '2024-03-31 23:59:59', 'UTC' ),
			'UTC'
		);
		$previousMonth = $resolver->resolvePreviousMatchingWindow( $monthlyWindow, 'monthly' );
		$this->assertSame( self::local( '2024-02-01 00:00:00', 'UTC' ), $previousMonth->start_at );
		$this->assertSame( self::local( '2024-02-29 23:59:59', 'UTC' ), $previousMonth->end_at );

		$yearlyWindow = new CalendarIntervalWindow(
			self::local( '2024-01-01 00:00:00', 'UTC' ),
			self::local( '2024-12-31 23:59:59', 'UTC' ),
			'UTC'
		);
		$previousYear = $resolver->resolvePreviousMatchingWindow( $yearlyWindow, 'yearly' );
		$this->assertSame( self::local( '2023-01-01 00:00:00', 'UTC' ), $previousYear->start_at );
		$this->assertSame( self::local( '2023-12-31 23:59:59', 'UTC' ), $previousYear->end_at );
	}

	public function test_resolve_completed_daily_window_preserves_dst_short_day_boundaries() :void {
		$window = ( new ReportIntervalWindowResolver() )->resolveCompletedWindow(
			'daily',
			self::local( '2024-04-01 12:00:00' ),
			'Europe/London'
		);

		$this->assertSame( self::local( '2024-03-31 00:00:00' ), $window->start_at );
		$this->assertSame( self::local( '2024-03-31 23:59:59' ), $window->end_at );
		$this->assertSame( 82799, $window->end_at - $window->start_at );
	}

	public function test_calendar_containing_windows_preserve_dst_long_and_fractional_offset_days() :void {
		$resolver = new CalendarIntervalWindowResolver();
		$london = $resolver->resolveWindowContaining( 'daily', self::local( '2024-10-27 12:00:00' ), 'Europe/London' );
		$this->assertSame( 89999, $london->end_at - $london->start_at );

		$kathmandu = $resolver->resolveWindowContaining(
			'daily',
			self::local( '2024-04-19 12:00:00', 'Asia/Kathmandu' ),
			'Asia/Kathmandu'
		);
		$this->assertSame( self::local( '2024-04-19 00:00:00', 'Asia/Kathmandu' ), $kathmandu->start_at );
		$this->assertSame( self::local( '2024-04-19 23:59:59', 'Asia/Kathmandu' ), $kathmandu->end_at );
	}

	public function test_resolve_adjacent_inclusive_window_for_custom_reports() :void {
		$window = ( new ReportIntervalWindowResolver() )->resolveAdjacentInclusiveWindow( 1000, 1099, 'UTC' );

		$this->assertSame( 900, $window->start_at );
		$this->assertSame( 999, $window->end_at );
	}

	public function test_biweekly_window_is_stable_during_second_week_of_fortnight() :void {
		$resolver = new ReportIntervalWindowResolver();
		$firstWeek = $resolver->resolveCompletedWindow( 'biweekly', self::local( '2024-04-19 13:45:00' ), 'Europe/London' );
		$secondWeek = $resolver->resolveCompletedWindow( 'biweekly', self::local( '2024-04-26 13:45:00' ), 'Europe/London' );

		$this->assertSame( $firstWeek->start_at, $secondWeek->start_at );
		$this->assertSame( $firstWeek->end_at, $secondWeek->end_at );
	}

	public function test_week_windows_run_monday_to_sunday() :void {
		$reference = self::local( '2024-04-19 13:45:00' );
		$resolver = new CalendarIntervalWindowResolver();

		$weekly = $resolver->resolveWindowContaining( 'weekly', $reference, 'Europe/London' );
		$this->assertSame( self::local( '2024-04-15 00:00:00' ), $weekly->start_at );
		$this->assertSame( self::local( '2024-04-21 23:59:59' ), $weekly->end_at );

		$biweekly = $resolver->resolveWindowContaining( 'biweekly', $reference, 'Europe/London' );
		$this->assertSame( self::local( '2024-04-15 00:00:00' ), $biweekly->start_at );
		$this->assertSame( self::local( '2024-04-28 23:59:59' ), $biweekly->end_at );
	}

	public static function providerCompletedIntervals() :array {
		return [
			'daily'    => [ 'daily', '2024-04-18 00:00:00', '2024-04-18 23:59:59' ],
			'weekly'   => [ 'weekly', '2024-04-08 00:00:00', '2024-04-14 23:59:59' ],
			'biweekly' => [ 'biweekly', '2024-04-01 00:00:00', '2024-04-14 23:59:59' ],
			'monthly'  => [ 'monthly', '2024-03-01 00:00:00', '2024-03-31 23:59:59' ],
			'yearly'   => [ 'yearly', '2023-01-01 00:00:00', '2023-12-31 23:59:59' ],
		];
	}

	private static function local( string $datetime, string $timezone = 'Europe/London' ) :int {
		return ( new \DateTimeImmutable( $datetime, new \DateTimeZone( $timezone ) ) )->getTimestamp();
	}
}
