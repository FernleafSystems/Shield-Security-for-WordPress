<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Reports;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	LogRows,
	RuleSetStore,
	Schema,
	SelfTest
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\InstallationID;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * One day's firewall report, format 1: the per-rule counters, the places where requests were blocked or given an
 * offense, and the changes site admins made. Nothing is read on a visitor's request; this runs on the cron.
 */
class DayReport {

	use PluginControllerConsumer;

	public const MAX_RULE_ROWS = 3000;

	public const MAX_PLACES = 200;

	public const MAX_CHANGES = 100;

	/**
	 * The most Block and Offense rows read for one day. Beyond it, the newest are read and the report says so.
	 */
	public const MAX_BLOCK_ROWS = 50000;

	private const CHANGE_META = [ 'rule_id', 'change', 'path', 'param', 'action' ];

	private const TRUSTED_LEVELS = [ 'author', 'editor', 'admin' ];

	/**
	 * @param \DateTimeImmutable $day the start of the day, in the site's time zone
	 * @throws \RuntimeException when the day can't be read
	 */
	public function build( \DateTimeImmutable $day ) :array {
		$from = $day->getTimestamp();
		// The next midnight, not 24 hours on: a day can start late when the clocks change at midnight.
		$to = $day->modify( 'tomorrow' )->getTimestamp();
		$log = new LogRows();
		$blocks = $log->read( LogRows::BLOCKS, LogRows::BLOCK_META, $from, $to, self::MAX_BLOCK_ROWS );
		$changes = $log->read( [ 'firewall_rule_changed' ], self::CHANGE_META, $from, $to, self::MAX_CHANGES );
		$places = self::places( $blocks );
		return [
			'format'          => 1,
			'install'         => ( new InstallationID() )->id(),
			'date'            => $day->format( 'Y-m-d' ),
			'site'            => $this->site(),
			'rules'           => \array_slice( self::rules( $this->counters( $from, $to ) ), 0, self::MAX_RULE_ROWS ),
			'places'          => \array_slice( $places, 0, self::MAX_PLACES ),
			'placesTruncated' => \count( $blocks ) >= self::MAX_BLOCK_ROWS || \count( $places ) > self::MAX_PLACES,
			'changes'         => self::changes( $changes ),
		];
	}

	/**
	 * @param array<string, int> $counters `fwr:<rule>:<action>:<level>` => hits
	 */
	public static function rules( array $counters ) :array {
		$rows = [];
		foreach ( $counters as $key => $hits ) {
			$parts = \explode( ':', (string)$key );
			if ( \count( $parts ) === 4 && $parts[ 0 ] === 'fwr' && \ctype_digit( $parts[ 1 ] )
				 && \in_array( $parts[ 2 ], [ 'block', 'offense', 'log' ], true ) && \in_array( $parts[ 3 ], Schema::LEVELS, true ) ) {
				$rows[] = [ 'rule' => (int)$parts[ 1 ], 'action' => $parts[ 2 ], 'level' => $parts[ 3 ], 'hits' => (int)$hits ];
			}
		}
		return $rows;
	}

	/**
	 * Groups Block and Offense rows by rule, action, and the path and argument as a report may name them. Places with a
	 * trusted visitor come first, so a scanner hitting thousands of paths can't push out the one where a real user was
	 * blocked.
	 *
	 * @param array[] $rows each holding the LogRows::BLOCK_META keys
	 */
	public static function places( array $rows ) :array {
		$places = [];
		foreach ( $rows as $row ) {
			if ( !\ctype_digit( (string)( $row[ 'rule_id' ] ?? '' ) ) ) {
				continue;
			}
			$path = Reduce::path( (string)( $row[ 'path' ] ?? '' ) );
			$arg = (string)( $row[ 'arg' ] ?? '' );
			$param = $arg === '' ? '' : Reduce::name( $arg );
			$action = ( $row[ 'action' ] ?? '' ) === 'offense' ? 'offense' : 'block';
			$key = \implode( "\n", [ $row[ 'rule_id' ], $action, $path, $param ] );
			$places[ $key ] ??= [
				'rule'     => (int)$row[ 'rule_id' ],
				'action'   => $action,
				'path'     => $path,
				'param'    => $param,
				'requests' => 0,
				'trusted'  => 0,
				'attack'   => 0,
			];
			$places[ $key ][ 'requests' ]++;
			$places[ $key ][ 'trusted' ] += self::isTrusted( $row ) ? 1 : 0;
			$places[ $key ][ 'attack' ] += ( $row[ 'visitor' ] ?? '' ) === 'anon' && ( $row[ 'standing' ] ?? '' ) === 'offenses' ? 1 : 0;
		}
		$places = \array_values( $places );
		\usort( $places, fn( array $a, array $b ) => [ $b[ 'trusted' ] > 0, $b[ 'requests' ] ] <=> [ $a[ 'trusted' ] > 0, $a[ 'requests' ] ] );
		return $places;
	}

	/**
	 * A visitor a false positive hurts: a logged-in author or above, or a visitor who passed silentCAPTCHA and whose IP
	 * has no offenses.
	 */
	public static function isTrusted( array $row ) :bool {
		return \in_array( $row[ 'visitor' ] ?? '', self::TRUSTED_LEVELS, true )
			   || ( ( $row[ 'captcha' ] ?? '' ) === 'passed' && ( $row[ 'standing' ] ?? '' ) !== 'offenses' );
	}

	/**
	 * @param array[] $rows `firewall_rule_changed` rows, each with its log ID as `id` and the CHANGE_META keys
	 */
	public static function changes( array $rows ) :array {
		$changes = [];
		foreach ( $rows as $row ) {
			$change = (string)( $row[ 'change' ] ?? '' );
			// Rule 0 is the old firewall's whitelist carried over, not a rule a report can name.
			if ( $change === '' || $change === 'none' || (int)( $row[ 'rule_id' ] ?? '' ) < 1
				 || !\ctype_digit( (string)( $row[ 'rule_id' ] ?? '' ) ) ) {
				continue;
			}
			$param = (string)( $row[ 'param' ] ?? '' );
			$changes[] = [
				'id'     => (int)$row[ 'id' ],
				'rule'   => (int)$row[ 'rule_id' ],
				'change' => $change,
				'path'   => Reduce::path( (string)( $row[ 'path' ] ?? '' ) ),
				'param'  => $param === '' ? '' : Reduce::name( $param ),
				'action' => $change === 'action' ? (string)( $row[ 'action' ] ?? '' ) : null,
			];
		}
		return $changes;
	}

	private function site() :array {
		$con = self::con();
		$store = new RuleSetStore();
		$set = $store->current();
		return [
			'plugin'     => $con->cfg->version(),
			'php'        => Services::Data()->getPhpVersionCleaned(),
			'wp'         => Services::WpGeneral()->getVersion(),
			'enabled'    => $con->comps->firewall_rules->isEnabled(),
			'schema'     => Schema::VERSION,
			'sequence'   => $set === null ? 0 : $set->sequence,
			'source'     => $store->downloaded() === null ? 'bundled' : 'download',
			'selfTest'   => ( new SelfTest() )->passes(),
			'killSwitch' => $set !== null && $set->killSwitch,
		];
	}

	/**
	 * @return array<string, int>
	 */
	private function counters( int $from, int $to ) :array {
		$wpdb = Services::WpDb()->loadWpdb();
		$table = self::con()->db_con->events->getTableSchema()->table;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Shield's own events table; every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT `event`, SUM(`count`) AS `hits` FROM `{$table}`
			WHERE `created_at` >= %d AND `created_at` < %d AND `event` LIKE %s
			GROUP BY `event`",
			$from,
			$to,
			'fwr:%'
		), ARRAY_A );
		// phpcs:enable
		if ( $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Firewall rule counters could not be read.' );
		}
		return \array_column( $rows, 'hits', 'event' );
	}
}
