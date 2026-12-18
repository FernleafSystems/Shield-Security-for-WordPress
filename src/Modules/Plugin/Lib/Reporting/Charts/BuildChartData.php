<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\Charts;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\Event\Ops as EventsDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Time\CalendarIntervalWindowResolver;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

class BuildChartData {

	use PluginControllerConsumer;

	/**
	 * @return array{
	 *   period_key:string,
	 *   period_label:string,
	 *   labels:list<string>,
	 *   series:list<array{
	 *     key:string,
	 *     label:string,
	 *     data:list<int>
	 *   }>
	 * }
	 */
	public function build( ChartRequestVO $req ) :array {
		$periodKey = $req->period_key;
		$eventKeys = $req->event_keys;
		if ( empty( $eventKeys ) ) {
			throw new \InvalidArgumentException( __( 'Select at least one event to chart.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: ReportingChartTrends returns it as AJAX JSON text.
		}

		$period = ChartOptions::periodDefinitions()[ $periodKey ];
		$buckets = $periodKey === ChartOptions::PERIOD_YEARS
			? $this->buildYearBuckets( $eventKeys )
			: $this->buildFixedBuckets( $period[ 'interval' ], $period[ 'ticks' ] );

		$eventDefinitions = ChartOptions::eventDefinitions();

		return [
			'period_key'   => $periodKey,
			'period_label' => $period[ 'label' ],
			'labels'       => \array_column( $buckets, 'label' ),
			'series'       => \array_map(
				fn( string $eventKey ) :array => [
					'key'   => $eventKey,
					'label' => $eventDefinitions[ $eventKey ][ 'label' ],
					'data'  => \array_map(
						fn( array $bucket ) :int => $this->sumEventForBucket(
							$eventKey,
							$bucket[ 'start_at' ],
							$bucket[ 'end_at' ]
						),
						$buckets
					),
				],
				$eventKeys
			),
		];
	}

	/**
	 * @return list<array{
	 *   start_at:int,
	 *   end_at:int,
	 *   label:string
	 * }>
	 */
	private function buildFixedBuckets( string $interval, int $ticks ) :array {
		$resolver = new CalendarIntervalWindowResolver();
		$window = $resolver->resolveWindowContaining( $interval, Services::Request()->ts(), \wp_timezone()->getName() );

		// Back one whole interval at a time from the current one, oldest first.
		$buckets = [];
		for ( $i = 0; $i < $ticks; $i++ ) {
			\array_unshift( $buckets, [
				'start_at' => $window->start_at,
				'end_at'   => $window->end_at,
				'label'    => (string)\wp_date( $interval === 'monthly' ? 'M Y' : 'j M Y', $window->start_at ),
			] );
			$window = $resolver->resolvePreviousMatchingWindow( $window, $interval );
		}

		return $buckets;
	}

	/**
	 * @param list<string> $eventKeys
	 * @return list<array{
	 *   start_at:int,
	 *   end_at:int,
	 *   label:string
	 * }>
	 */
	private function buildYearBuckets( array $eventKeys ) :array {
		$timezone = \wp_timezone()->getName();
		$currentYear = (int)\wp_date( 'Y', Services::Request()->ts() );
		$startYear = $currentYear;

		foreach ( $eventKeys as $eventKey ) {
			/** @var EventsDB\Select $selector */
			$selector = self::con()->db_con->events->getQuerySelector();
			$oldest = $selector->getOldestForEvent( $eventKey );
			if ( $oldest !== null ) {
				$startYear = \min(
					$startYear,
					(int)\wp_date( 'Y', $oldest->created_at )
				);
			}
		}

		$buckets = [];
		$resolver = new CalendarIntervalWindowResolver();
		for ( $year = $startYear; $year <= $currentYear; $year++ ) {
			$window = $resolver->resolveWindowContaining( 'yearly', Timestamp::Parse( $year.'-01-01', $timezone ), $timezone );
			$buckets[] = [
				'start_at' => $window->start_at,
				'end_at'   => $window->end_at,
				'label'    => (string)$year,
			];
		}

		return $buckets;
	}

	private function sumEventForBucket( string $eventKey, int $startAt, int $endAt ) :int {
		/** @var EventsDB\Select $selector */
		$selector = self::con()->db_con->events->getQuerySelector();
		return $selector->filterByBoundary( $startAt, $endAt )->sumEvent( $eventKey );
	}
}
