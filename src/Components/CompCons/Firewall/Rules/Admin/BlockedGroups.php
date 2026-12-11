<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Schema;

/**
 * The Blocked requests tab: Block and Offense rows grouped by rule, page and parameter, so one noisy rule on one form
 * is one line. Groups most likely to be false positives come first: those with a logged-in visitor or one who passed
 * silentCAPTCHA. Then by requests, most first. Groups whose every request came from an IP that already had offenses
 * come last. Rows from before the upgrade have no rule ID and are left out.
 */
final class BlockedGroups {

	public const MAX_ROWS = 20000;

	/**
	 * @param array[] $rows LogRows::read() rows with `created_at` and the meta keys rule_id, action, path, arg, visitor,
	 *                      captcha, standing; newest first
	 * @return list<array{
	 *   rule:int, action:string, path:string, arg:string, count:int, levels:array<string,int>,
	 *   captcha:int, likely:int, offenders:bool, last_at:int, newest_id:int
	 * }>
	 */
	public static function group( array $rows ) :array {
		$groups = [];
		foreach ( $rows as $row ) {
			if ( !\ctype_digit( (string)( $row[ 'rule_id' ] ?? '' ) ) ) {
				continue;
			}
			$path = (string)( $row[ 'path' ] ?? '' );
			$arg = (string)( $row[ 'arg' ] ?? '' );
			$key = \implode( "\n", [ $row[ 'rule_id' ], $path, $arg ] );
			$id = $row[ 'id' ];
			$at = $row[ 'created_at' ];
			$group = $groups[ $key ] ?? [
				'rule'      => (int)$row[ 'rule_id' ],
				'action'    => 'block',
				'path'      => $path,
				'arg'       => $arg,
				'count'     => 0,
				'levels'    => [],
				'captcha'   => 0,
				'likely'    => 0,
				'offenders' => true,
				'last_at'   => 0,
				'newest_id' => 0,
			];
			$group[ 'count' ]++;
			$level = \in_array( $row[ 'visitor' ] ?? '', Schema::LEVELS, true ) ? (string)$row[ 'visitor' ] : 'anon';
			$group[ 'levels' ][ $level ] = ( $group[ 'levels' ][ $level ] ?? 0 ) + 1;
			$passed = ( $row[ 'captcha' ] ?? '' ) === 'passed';
			$group[ 'captcha' ] += $passed ? 1 : 0;
			$group[ 'likely' ] += $level !== 'anon' || $passed ? 1 : 0;
			$group[ 'offenders' ] = $group[ 'offenders' ] && ( $row[ 'standing' ] ?? '' ) === 'offenses';
			// The newest row is the one the group's fix is made from, and the action it shows.
			if ( $id > $group[ 'newest_id' ] ) {
				$group[ 'newest_id' ] = $id;
				$group[ 'action' ] = ( $row[ 'action' ] ?? '' ) === 'offense' ? 'offense' : 'block';
			}
			$group[ 'last_at' ] = \max( $group[ 'last_at' ], $at );
			$groups[ $key ] = $group;
		}

		$groups = \array_values( $groups );
		foreach ( $groups as &$group ) {
			\arsort( $group[ 'levels' ] );
		}
		unset( $group );
		\usort( $groups, fn( array $a, array $b ) => [ self::band( $a ), $b[ 'count' ], $b[ 'last_at' ] ] <=> [ self::band( $b ), $a[ 'count' ], $a[ 'last_at' ] ] );
		return $groups;
	}

	/**
	 * 0: someone a false positive hurts; 1: anonymous visitors; 2: IPs that already had offenses, every one.
	 */
	private static function band( array $group ) :int {
		if ( $group[ 'likely' ] > 0 ) {
			return 0;
		}
		return $group[ 'offenders' ] ? 2 : 1;
	}
}
