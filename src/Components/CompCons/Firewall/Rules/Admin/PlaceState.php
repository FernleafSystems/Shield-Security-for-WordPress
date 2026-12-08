<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin;

/**
 * What the site has already done about one blocked place (a rule, a page and the argument it matched): an allow made
 * from the UI that covers it, or the rule set to Log or Off. Allows carried over from the old firewall cover every rule
 * and were there before any of these blocks, so they're never what covers one.
 */
final class PlaceState {

	public const ALLOWED = 'allowed';

	public const LOG = 'log';

	public const OFF = 'off';

	/**
	 * @param array[]                   $allows    PageData::allows()
	 * @param array<string|int, string> $overrides fw_rule_overrides: rule ID => action
	 * @return array{state:string, allow:?array}
	 */
	public static function of( int $rule, string $path, string $arg, array $allows, array $overrides ) :array {
		foreach ( $allows as $allow ) {
			if ( !$allow[ 'legacy' ] && $allow[ 'rule' ] === $rule && $allow[ 'path' ] === $path
				 && ( $allow[ 'page' ] || ( $arg !== '' && $allow[ 'param' ] === $arg ) ) ) {
				return [ 'state' => self::ALLOWED, 'allow' => $allow ];
			}
		}
		$action = $overrides[ (string)$rule ] ?? '';
		return [
			'state' => \in_array( $action, [ self::LOG, self::OFF ], true ) ? $action : '',
			'allow' => null,
		];
	}
}
