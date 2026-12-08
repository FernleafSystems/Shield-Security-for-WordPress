<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Schema;

/**
 * The Rules tab's rows: every detection rule in the set this site holds, with the action the site has chosen for it,
 * the action actually in force, and its hits. Sorted by hits, most first, so the rules doing something come first; rules
 * with the same hits keep the set's order.
 */
final class RuleRows {

	/**
	 * In force, when it isn't the chosen action: the firewall rules are switched off, or the kill switch has paused
	 * blocking, so Block and Offense only log.
	 */
	public const IN_FORCE_DISABLED = 'disabled';

	public const IN_FORCE_PAUSED = 'paused';

	/**
	 * @param array<int, array>        $detectionRules RuleSet::detectionRules()
	 * @param array<string|int, string> $overrides     rule ID => action
	 * @param array<int, array>        $hits           HitCounts::byRule()
	 * @return list<array{
	 *   id:int, name:string, family:string, default:string, action:string,
	 *   pro_locked:bool, in_force:string, hits:int, split:array<string,int>, last_at:int
	 * }>
	 */
	public static function build( array $detectionRules, array $overrides, bool $hasPro, bool $enabled, bool $killSwitch, array $hits ) :array {
		$rows = [];
		foreach ( \array_values( $detectionRules ) as $position => $rule ) {
			$id = (int)$rule[ 'id' ];
			$default = (string)$rule[ 'action' ];
			$action = $overrides[ (string)$id ] ?? $default;
			if ( !\in_array( $action, Schema::ACTIONS, true ) ) {
				$action = $default;
			}
			$proLocked = $rule[ 'plan' ] === 'pro' && !$hasPro;
			if ( $proLocked ) {
				$action = 'off';
			}

			if ( !$enabled ) {
				$inForce = self::IN_FORCE_DISABLED;
			}
			elseif ( $killSwitch && \in_array( $action, [ 'block', 'offense' ], true ) ) {
				$inForce = self::IN_FORCE_PAUSED;
			}
			else {
				$inForce = $action;
			}

			$ruleHits = $hits[ $id ] ?? [ 'hits' => 0, 'split' => [], 'last_at' => 0 ];
			$rows[] = [
				'id'         => $id,
				'name'       => (string)$rule[ 'name' ],
				'family'     => (string)$rule[ 'family' ],
				'default'    => $default,
				'action'     => $action,
				'pro_locked' => $proLocked,
				'in_force'   => $inForce,
				'hits'       => $ruleHits[ 'hits' ],
				'split'      => $ruleHits[ 'split' ],
				'last_at'    => $ruleHits[ 'last_at' ],
				'position'   => $position,
			];
		}
		\usort( $rows, fn( array $a, array $b ) => [ $b[ 'hits' ], $a[ 'position' ] ] <=> [ $a[ 'hits' ], $b[ 'position' ] ] );
		return \array_map( function ( array $row ) {
			unset( $row[ 'position' ] );
			return $row;
		}, $rows );
	}
}
