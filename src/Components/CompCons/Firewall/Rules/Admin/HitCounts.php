<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Schema;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Firewall rule hits from the `fwr:<rule>:<action>:<level>` counters in the events table, which count every hit,
 * including Log hits the activity log doesn't keep.
 */
class HitCounts {

	use PluginControllerConsumer;

	public const ACTIONS = [ 'block', 'offense', 'log' ];

	/**
	 * Each rule's hits over the last 7 days, split by action, and its last hit in the last 30.
	 *
	 * @return array<int, array{hits:int, split:array<string, int>, last_at:int}>
	 * @throws \RuntimeException
	 */
	public function forRules( int $now ) :array {
		$wpdb = Services::WpDb()->loadWpdb();
		$table = self::con()->db_con->events->getTableSchema()->table;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Shield's own events table; every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT `event`, SUM(CASE WHEN `created_at` >= %d THEN `count` ELSE 0 END) AS `hits`, MAX(`created_at`) AS `last_at`
			FROM `{$table}`
			WHERE `created_at` >= %d AND `event` LIKE %s
			GROUP BY `event`",
			$now - 7*\DAY_IN_SECONDS,
			$now - 30*\DAY_IN_SECONDS,
			'fwr:%'
		), ARRAY_A );
		// phpcs:enable
		if ( $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Firewall rule counters could not be read.' );
		}
		return self::byRule( $rows );
	}

	/**
	 * @param array[] $rows each `event`, `hits` and `last_at`
	 * @return array<int, array{hits:int, split:array<string, int>, last_at:int}>
	 */
	public static function byRule( array $rows ) :array {
		$rules = [];
		foreach ( $rows as $row ) {
			$parts = \explode( ':', $row[ 'event' ] );
			if ( \count( $parts ) !== 4 || $parts[ 0 ] !== 'fwr' || !\ctype_digit( $parts[ 1 ] )
				 || !\in_array( $parts[ 2 ], self::ACTIONS, true ) ) {
				continue;
			}
			$id = (int)$parts[ 1 ];
			$hits = (int)$row[ 'hits' ];
			$rule = $rules[ $id ] ?? [ 'hits' => 0, 'split' => [], 'last_at' => 0 ];
			$rule[ 'hits' ] += $hits;
			if ( $hits > 0 ) {
				$rule[ 'split' ][ $parts[ 2 ] ] = ( $rule[ 'split' ][ $parts[ 2 ] ] ?? 0 ) + $hits;
			}
			$rule[ 'last_at' ] = \max( $rule[ 'last_at' ], (int)$row[ 'last_at' ] );
			$rules[ $id ] = $rule;
		}
		foreach ( $rules as $id => $rule ) {
			\arsort( $rules[ $id ][ 'split' ] );
		}
		return $rules;
	}

	/**
	 * Blocked, offense and logged requests over the last 7 days.
	 *
	 * @return array{block:int, offense:int, log:int}
	 * @throws \RuntimeException
	 */
	public function eventTotals( int $now ) :array {
		$totals = self::con()->db_con->events->getQuerySelector()->sumEventsPerWindow(
			[ 'firewall_block', 'firewall_offense', 'firewall_hit' ], [ $now - 7*\DAY_IN_SECONDS ], $now
		)[ 0 ] ?? [];
		return [
			'block'   => (int)( $totals[ 'firewall_block' ] ?? 0 ),
			'offense' => (int)( $totals[ 'firewall_offense' ] ?? 0 ),
			'log'     => (int)( $totals[ 'firewall_hit' ] ?? 0 ),
		];
	}

	/**
	 * One rule's hits on each of the last 30 days, by action, for its chart. Days are the site's days.
	 *
	 * @return array{days:list<int>, series:array<string, list<int>>} days as each day's start
	 * @throws \RuntimeException
	 */
	public function dailyForRule( int $rule, int $now ) :array {
		$today = ( new \DateTimeImmutable( '@'.$now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 );
		$days = [];
		for ( $i = 29 ; $i >= 0 ; $i-- ) {
			$days[] = $today->modify( "-{$i} days" )->getTimestamp();
		}
		$events = [];
		foreach ( self::ACTIONS as $action ) {
			foreach ( Schema::LEVELS as $level ) {
				$events[] = \implode( ':', [ 'fwr', $rule, $action, $level ] );
			}
		}
		$windows = self::con()->db_con->events->getQuerySelector()->sumEventsPerWindow( $events, $days, $now );
		$series = \array_fill_keys( self::ACTIONS, \array_fill( 0, \count( $days ), 0 ) );
		foreach ( $windows as $index => $totals ) {
			foreach ( $totals as $event => $hits ) {
				$series[ \explode( ':', $event )[ 2 ] ][ $index ] += (int)$hits;
			}
		}
		return [ 'days' => $days, 'series' => $series ];
	}
}
