<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

/**
 * Builds the set this site actually runs from the rule set and the site's own choices, so a request does no more than
 * read one file and run the engine:
 * - Pro rules are dropped on plans without them;
 * - the site's overrides, keyed by rule ID, replace our default actions;
 * - rules that end up Off are dropped, so they cost nothing;
 * - exclusions for every rule on every path are kept once, for the request to drop those arguments before the engine
 *   runs; one rule's exclusions on every path are written into that rule as excluded targets; the rest are kept by path
 *   for the request to apply;
 * - phrase lists are indexed for PhraseOperator, so a request doesn't test every phrase or build the index itself;
 *   and the transforms the rules use are listed, so a request can remember their results (RememberedTransform).
 *
 * Allows: list of { rule: int, path: string, param?: string, page?: true, legacy?: true, at?: int, by?: string }. Rule
 * 0, every rule, is only a legacy allow's. A site's allow names an argument exactly, whatever characters it holds; in the rule set's own exclusions, a param wrapped in
 * slashes is a case-insensitive regex on the top-level argument name. A page allow (`page: true`, one rule) means the
 * rule doesn't run on that path. Legacy allows, carried over from the old firewall, match any path containing theirs
 * and match names ignoring case, as the old firewall did.
 */
class Compiler {

	public const FORMAT = 1;

	/**
	 * The argument collections an exclusion removes a parameter from, wherever a rule inspects them.
	 */
	private const ARG_COLLECTIONS = [ 'ARGS', 'ARGS_GET', 'ARGS_POST', 'ARGS_NAMES', 'ARGS_GET_NAMES', 'ARGS_POST_NAMES' ];

	/**
	 * @param array<string|int, string> $overrides rule ID => action
	 * @param array[]                   $allows
	 */
	public function compile( RuleSet $set, array $overrides, array $allows, bool $hasPro ) :array {
		$allows = \array_filter( $allows, [ self::class, 'isAllow' ] );
		$exclusions = $this->collectExclusions( $set, $allows );

		$rules = [];
		$phrases = [];
		$transforms = [];
		$meta = [];
		foreach ( $set->rules as $rule ) {
			$id = $rule[ 'id' ];
			if ( $rule[ 'role' ] === 'detect' ) {
				$action = $overrides[ (string)$id ] ?? $rule[ 'action' ];
				if ( !\in_array( $action, Schema::ACTIONS, true ) ) {
					$action = $rule[ 'action' ];
				}
				if ( $action === 'off' || ( $rule[ 'plan' ] === 'pro' && !$hasPro ) ) {
					continue;
				}
				$meta[ (string)$id ] = [
					'name'     => $rule[ 'name' ],
					'family'   => $rule[ 'family' ],
					'action'   => $action,
					'audience' => \array_values( $rule[ 'audience' ] ),
				];
				$engine = self::excludeParams( $rule[ 'engine' ], \array_values( $exclusions[ '*' ][ $id ] ?? [] ) );
			}
			else {
				$engine = $rule[ 'engine' ];
			}
			$rules[] = self::prepare( $engine, $phrases, $transforms );
		}
		$everywhere = \array_values( $exclusions[ '*' ][ 0 ] ?? [] );
		unset( $exclusions[ '*' ] );

		return [
			'format'     => self::FORMAT,
			'sequence'   => $set->sequence,
			'killSwitch' => $set->killSwitch,
			'rules'      => $rules,
			'phrases'    => $phrases,
			'transforms' => \array_keys( $transforms ),
			'meta'       => $meta,
			'everywhere' => $everywhere,
			'paths'      => $exclusions,
			'pages'      => $this->pageAllows( $allows ),
			'legacy'     => $this->legacyAllows( $allows ),
		];
	}

	/**
	 * Adds an excluded target for each parameter to every argument collection the rule, or any rule in its chain,
	 * inspects. The engine drops those values before the rule's operator sees them, so every other parameter is
	 * still checked.
	 *
	 * @param array[] $selectors each { 0: selector, 1: is regex }
	 */
	public static function excludeParams( array $engineRule, array $selectors ) :array {
		if ( empty( $selectors ) ) {
			return $engineRule;
		}
		$extra = [];
		foreach ( $engineRule[ 'targets' ] ?? [] as $target ) {
			$collection = $target[ 'collection' ] ?? '';
			if ( empty( $target[ 'negated' ] ) && empty( $target[ 'count' ] ) && \in_array( $collection, self::ARG_COLLECTIONS, true ) ) {
				foreach ( $selectors as [ $selector, $isRegex ] ) {
					$extra[ $collection.'|'.$selector ] = [
						'collection' => $collection,
						'selector'   => $selector,
						'negated'    => true,
						'count'      => false,
						'regex'      => $isRegex,
					];
				}
			}
		}
		if ( !empty( $extra ) ) {
			$engineRule[ 'targets' ] = \array_merge( $engineRule[ 'targets' ], \array_values( $extra ) );
		}
		if ( !empty( $engineRule[ 'chain' ] ) && \is_array( $engineRule[ 'chain' ] ) ) {
			$engineRule[ 'chain' ] = \array_map(
				fn( $link ) => \is_array( $link ) ? self::excludeParams( $link, $selectors ) : $link,
				$engineRule[ 'chain' ]
			);
		}
		return $engineRule;
	}

	/**
	 * Readies a rule, and the rules in its chain, for the request: a phrase match (@pm, @pmf) is pointed at its phrase
	 * list's index, added to $phrases, with rules that share a list sharing one index; and the transforms it names are
	 * added to $transforms.
	 *
	 * @param array<string, array<string, string[]>> $phrases
	 * @param array<string, true>                    $transforms
	 */
	private static function prepare( array $engineRule, array &$phrases, array &$transforms ) :array {
		foreach ( $engineRule[ 'transforms' ] ?? [] as $transform ) {
			$transforms[ (string)$transform ] = true;
		}
		$operator = (string)( $engineRule[ 'operator' ] ?? '' );
		if ( \in_array( \strtolower( $operator ), [ 'pm', 'pmf' ], true ) ) {
			$key = \md5( $operator.'|'.( $engineRule[ 'operator_arg' ] ?? '' ) );
			$phrases[ $key ] ??= PhraseOperator::index( $operator, (string)( $engineRule[ 'operator_arg' ] ?? '' ) );
			$engineRule[ 'operator' ] = PhraseOperator::NAME;
			$engineRule[ 'operator_arg' ] = $key;
		}
		if ( !empty( $engineRule[ 'chain' ] ) && \is_array( $engineRule[ 'chain' ] ) ) {
			foreach ( $engineRule[ 'chain' ] as $i => $link ) {
				if ( \is_array( $link ) ) {
					$engineRule[ 'chain' ][ $i ] = self::prepare( $link, $phrases, $transforms );
				}
			}
		}
		return $engineRule;
	}

	/**
	 * Whether a stored allow has the shape of one. Anything else, such as an entry damaged on import, is ignored rather
	 * than read with its rule as 0, which means every rule. Only an allow carried over from the old firewall is for every
	 * rule.
	 *
	 * @param mixed $allow
	 */
	public static function isAllow( $allow ) :bool {
		$rule = \is_array( $allow ) ? ( $allow[ 'rule' ] ?? null ) : null;
		if ( \is_string( $rule ) && \ctype_digit( $rule ) ) {
			$rule = (int)$rule;
		}
		return \is_int( $rule ) && ( $rule > 0 || ( $rule === 0 && !empty( $allow[ 'legacy' ] ) ) );
	}

	/**
	 * A param of the rule set's own exclusions as an engine selector: { selector, is regex }. Wrapped in slashes, it's a
	 * case-insensitive regex.
	 */
	public static function selectorFor( string $param ) :?array {
		if ( \strlen( $param ) > 2 && \str_starts_with( $param, '/' ) && \str_ends_with( $param, '/' ) ) {
			$pattern = '(?i)'.\substr( $param, 1, -1 );
			return @\preg_match( '#'.\str_replace( '#', '\\#', $pattern ).'#', '' ) === false ? null : [ $pattern, true ];
		}
		return $param === '' ? null : [ $param, false ];
	}

	/**
	 * @return array<string, array<int, array[]>> normalised path ('*' for every path) => rule ID (0 for every rule) =>
	 *                                            selectors
	 */
	private function collectExclusions( RuleSet $set, array $allows ) :array {
		$exclusions = [];
		foreach ( $set->excludes as $exclude ) {
			$this->addExclusion( $exclusions, 0, $exclude[ 'path' ] ?? null, $exclude[ 'param' ] ?? null );
		}
		foreach ( $set->detectionRules() as $id => $rule ) {
			foreach ( $rule[ 'excludes' ] as $exclude ) {
				$this->addExclusion( $exclusions, $id, $exclude[ 'path' ] ?? null, $exclude[ 'param' ] ?? null );
			}
		}
		foreach ( $allows as $allow ) {
			if ( empty( $allow[ 'legacy' ] ) && empty( $allow[ 'page' ] ) ) {
				$this->addExclusion( $exclusions, (int)$allow[ 'rule' ], $allow[ 'path' ] ?? null, $allow[ 'param' ] ?? null, true );
			}
		}
		return $exclusions;
	}

	private function addExclusion( array &$exclusions, int $ruleId, $path, $param, bool $exact = false ) :void {
		if ( $ruleId >= 0 && \is_string( $path ) && $path !== '' && \is_string( $param ) ) {
			$selector = $exact ? ( $param === '' ? null : [ $param, false ] ) : self::selectorFor( $param );
			if ( $selector !== null ) {
				$exclusions[ $path ][ $ruleId ][ \implode( '|', [ $selector[ 0 ], (int)$selector[ 1 ] ] ) ] = $selector;
			}
		}
	}

	/**
	 * @return array<string, int[]> normalised path => the IDs of the rules that don't run there
	 */
	private function pageAllows( array $allows ) :array {
		$pages = [];
		foreach ( $allows as $allow ) {
			$rule = (int)$allow[ 'rule' ];
			if ( !empty( $allow[ 'page' ] ) && $rule > 0 && \is_string( $allow[ 'path' ] ?? null ) && $allow[ 'path' ] !== '' ) {
				$pages[ $allow[ 'path' ] ][] = $rule;
			}
		}
		return $pages;
	}

	private function legacyAllows( array $allows ) :array {
		$legacy = [];
		foreach ( $allows as $allow ) {
			if ( !empty( $allow[ 'legacy' ] ) && \is_string( $allow[ 'path' ] ?? null ) && \is_string( $allow[ 'param' ] ?? null ) ) {
				// The old firewall matched the name exactly, ignoring case, whatever characters it held.
				if ( $allow[ 'param' ] !== '' ) {
					$legacy[] = [ 'path' => $allow[ 'path' ], 'selector' => [ '(?i)^'.\preg_quote( $allow[ 'param' ], '#' ).'$', true ] ];
				}
			}
		}
		return $legacy;
	}
}
