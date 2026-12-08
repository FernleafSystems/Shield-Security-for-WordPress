<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

use Kanopi\Crs\{
	CrsConfig,
	Body\JsonBody,
	CrsEngine,
	Operators\OperatorRegistry,
	Request\RequestData,
	Transforms\TransformRegistry,
	Runtime\RuleSet as EngineRuleSet
};

/**
 * Runs the compiled set over one request and works out what to do. The engine runs in monitor mode and reports the
 * rules that matched; each hit then takes its rule's action, or Log when the visitor's level is outside the rule's
 * audience, or Log while the kill switch is on. The strongest action across the hits wins.
 */
class Inspector {

	private array $compiled;

	/**
	 * @var callable():string the visitor's level, only asked for once a request has hits
	 */
	private $level;

	public function __construct( array $compiled, callable $level ) {
		$this->compiled = $compiled;
		$this->level = $level;
	}

	/**
	 * @param array{method:string, uri:string, query:string, path:string, args_get:array, args_post:array,
	 *     headers:array, body:string, body_processor:?string, ip:string} $request `path` is the normalised path
	 */
	public function inspect( array $request ) :Outcome {
		[ $everyRule, $byRule ] = $this->exclusionsFor( $request[ 'path' ], \explode( '?', $request[ 'uri' ], 2 )[ 0 ] );
		$config = new CrsConfig( paranoia: 1, mode: CrsConfig::MODE_MONITOR );
		$requestData = new RequestData(
			method: $request[ 'method' ],
			uri: $request[ 'uri' ],
			rawUri: $request[ 'uri' ],
			queryString: $request[ 'query' ],
			protocol: 'HTTP/1.1',
			remoteAddr: $request[ 'ip' ],
			queryArgs: self::withoutArgs( $request[ 'args_get' ], $everyRule ),
			postArgs: self::withoutArgs( $request[ 'args_post' ], $everyRule ),
			headers: $request[ 'headers' ],
			body: $request[ 'body' ],
			bodyProcessor: $request[ 'body_processor' ],
		);
		$bodySelectors = [];
		if ( $request[ 'body_processor' ] === 'JSON' && !empty( $everyRule ) ) {
			// The engine names JSON body fields itself while it runs, so an exclusion that names one of this body's
			// fields can only reach it inside the rules. One naming none of them has nothing to exclude.
			$names = \array_keys( ( new JsonBody( $requestData, $config->maxRequestBodyBytes ) )->args() );
			$bodySelectors = \array_values( \array_filter(
				$everyRule,
				function ( array $selector ) use ( $names ) {
					foreach ( $names as $name ) {
						if ( self::selects( $selector, (string)$name ) ) {
							return true;
						}
					}
					return false;
				}
			) );
		}
		$operators = new OperatorRegistry();
		$operators->register( new PhraseOperator( $this->compiled[ 'phrases' ] ) );
		$transforms = new TransformRegistry();
		foreach ( $this->compiled[ 'transforms' ] as $name ) {
			if ( $transforms->has( $name ) ) {
				$transforms->register( new RememberedTransform( $name, $transforms->get( $name ) ) );
			}
		}
		$engine = new CrsEngine(
			$config,
			EngineRuleSet::fromCompiledArray( [
				'rules' => $this->rulesFor( $bodySelectors, $byRule, $this->compiled[ 'pages' ][ $request[ 'path' ] ] ?? [] ),
			] ),
			$operators,
			$transforms
		);
		$verdict = $engine->evaluate( $requestData );

		$hits = [];
		foreach ( $verdict->matchedRules as $matched ) {
			$meta = $this->compiled[ 'meta' ][ (string)$matched[ 'id' ] ] ?? null;
			if ( $meta !== null && !isset( $hits[ $matched[ 'id' ] ] ) ) {
				$var = (string)( $matched[ 'logdata' ] ?? '' );
				$param = self::paramFromVar( $var, $request[ 'body_processor' ] === 'JSON' );
				$hits[ $matched[ 'id' ] ] = [
					'id'      => (int)$matched[ 'id' ],
					'name'    => $meta[ 'name' ],
					'family'  => $meta[ 'family' ],
					'action'  => $meta[ 'action' ],
					'var'     => $var,
					'param'   => $param,
					'value'   => self::paramValue( $request, $param ),
					'excerpt' => (string)( $matched[ 'matched_data' ] ?? '' ),
				];
			}
		}
		if ( empty( $hits ) ) {
			return new Outcome( '', [], '' );
		}

		$level = ( $this->level )();
		foreach ( $hits as $id => $hit ) {
			$audience = $this->compiled[ 'meta' ][ (string)$id ][ 'audience' ];
			if ( $this->compiled[ 'killSwitch' ] || !\in_array( $level, $audience, true ) ) {
				$hits[ $id ][ 'action' ] = Schema::actionRank( $hit[ 'action' ] ) > Schema::actionRank( 'log' ) ? 'log' : $hit[ 'action' ];
			}
		}
		$hits = \array_values( $hits );
		\usort( $hits, fn( array $a, array $b ) => Schema::actionRank( $b[ 'action' ] ) <=> Schema::actionRank( $a[ 'action' ] ) );
		return new Outcome( $hits[ 0 ][ 'action' ], $hits, $level );
	}

	/**
	 * This path's exclusions: the selectors for every rule, and the selectors for one rule by rule ID. Legacy allows
	 * match the request's own path, as the old firewall did.
	 *
	 * @return array{0: array[], 1: array<int, array[]>}
	 */
	private function exclusionsFor( string $path, string $requestPath ) :array {
		$byRule = $this->compiled[ 'paths' ][ $path ] ?? [];
		$everyRule = \array_merge( $this->compiled[ 'everywhere' ], \array_values( $byRule[ 0 ] ?? [] ) );
		unset( $byRule[ 0 ] );
		foreach ( $this->compiled[ 'legacy' ] as $legacy ) {
			if ( \str_contains( $requestPath, $legacy[ 'path' ] ) || $legacy[ 'path' ] === '*' ) {
				$everyRule[] = $legacy[ 'selector' ];
			}
		}
		return [ $everyRule, $byRule ];
	}

	/**
	 * The compiled rules, without those allowed on this whole page, and with exclusions written into the detection
	 * rules they apply to. A rule allowed on the page is dropped whole, so a match anywhere in the request, a header
	 * included, no longer hits.
	 *
	 * @param array[]              $everyRule
	 * @param array<int, array[]> $byRule
	 * @param int[]                $offHere
	 */
	private function rulesFor( array $everyRule, array $byRule, array $offHere ) :array {
		$rules = $this->compiled[ 'rules' ];
		if ( !empty( $offHere ) ) {
			$rules = \array_values( \array_filter( $rules, fn( array $rule ) => !\in_array( $rule[ 'id' ], $offHere, true ) ) );
		}
		if ( empty( $everyRule ) && empty( $byRule ) ) {
			return $rules;
		}
		return \array_map(
			function ( array $rule ) use ( $everyRule, $byRule ) {
				if ( !isset( $this->compiled[ 'meta' ][ (string)$rule[ 'id' ] ] ) ) {
					return $rule;
				}
				return Compiler::excludeParams( $rule, \array_merge( $everyRule, \array_values( $byRule[ $rule[ 'id' ] ] ?? [] ) ) );
			},
			$rules
		);
	}

	/**
	 * The arguments without those an exclusion for every rule names, matched by top-level name as the engine matches
	 * a selector. Dropping them before the engine runs excludes them from every rule at no cost per rule.
	 *
	 * @param array[] $selectors each { 0: selector, 1: is regex }
	 */
	private static function withoutArgs( array $args, array $selectors ) :array {
		foreach ( $selectors as $selector ) {
			foreach ( \array_keys( $args ) as $name ) {
				if ( self::selects( $selector, (string)$name ) ) {
					unset( $args[ $name ] );
				}
			}
		}
		return $args;
	}

	/**
	 * Whether a selector { 0: selector, 1: is regex } names an argument, as the engine matches it.
	 */
	private static function selects( array $selector, string $name ) :bool {
		[ $pattern, $isRegex ] = $selector;
		return $isRegex ? \preg_match( '#'.\str_replace( '#', '\\#', $pattern ).'#', $name ) === 1 : $name === $pattern;
	}

	/**
	 * The value the visitor sent for a query or form argument, as text. The engine checks query and form arguments
	 * of the same name separately, so when both are sent, which one matched isn't known and no value is given.
	 */
	private static function paramValue( array $request, string $param ) :string {
		$inQuery = isset( $request[ 'args_get' ][ $param ] );
		$inForm = isset( $request[ 'args_post' ][ $param ] );
		if ( $inQuery === $inForm ) {
			return '';
		}
		$value = $inForm ? $request[ 'args_post' ][ $param ] : $request[ 'args_get' ][ $param ];
		return \is_scalar( $value ) ? (string)$value : (string)\json_encode( $value, \JSON_UNESCAPED_SLASHES|\JSON_UNESCAPED_UNICODE|\JSON_PARTIAL_OUTPUT_ON_ERROR );
	}

	/**
	 * The argument an allow names, from the engine's matched variable: a query or form argument by its top-level
	 * name, such as `ARGS:a.b` => `a`; a JSON body field by its full path, such as `ARGS:json.post.title` =>
	 * `json.post.title`, as the engine names it.
	 */
	public static function paramFromVar( string $var, bool $jsonBody = false ) :string {
		$arg = self::argFromVar( $var );
		return $arg === '' || ( $jsonBody && \str_starts_with( $arg, 'json.' ) ) ? $arg : \explode( '.', $arg, 2 )[ 0 ];
	}

	/**
	 * The field the engine matched in, as it names it, such as `ARGS:wpforms.fields` => `wpforms.fields`, or '' when the
	 * match wasn't in an argument.
	 */
	public static function argFromVar( string $var ) :string {
		return \preg_match( '#^ARGS(?:_GET|_POST)?(?:_NAMES)?:(.+)$#', $var, $m ) === 1 ? $m[ 1 ] : '';
	}
}
