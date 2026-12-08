<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers;

/**
 * A small firewall rule set payload for tests: two rules that look for sentinel words in arguments, so tests never
 * depend on CRS's own patterns, and a marker entry as CRS sets carry.
 */
final class FirewallRulesFixture {

	public const SQLI = 900001;

	public const XSS = 900002;

	public const SQLI_SENTINEL = 'sqlisentinel';

	public const XSS_SENTINEL = 'xsssentinel';

	/**
	 * The SQLi rule blocks every visitor; the XSS rule records an offense, for anonymous visitors and users only.
	 */
	public static function payload( array $overrides = [] ) :array {
		return \array_merge( [
			'schema'     => 1,
			'sequence'   => 1,
			'issuedAt'   => '2026-12-04T00:00:00Z',
			'killSwitch' => false,
			'excludes'   => [],
			'rules'      => [
				[ 'id' => 0, 'role' => 'support', 'engine' => \array_merge( self::engineRule( 0, '' ), [ 'marker' => 'START' ] ) ],
				self::detect( self::SQLI, 'sqli', 'block', [ 'anon', 'user', 'author', 'editor', 'admin' ], self::SQLI_SENTINEL ),
				self::detect( self::XSS, 'xss', 'offense', [ 'anon', 'user' ], self::XSS_SENTINEL ),
			],
		], $overrides );
	}

	public static function engineRule( int $id, string $sentinel ) :array {
		return [
			'id'                 => $id,
			'phase'              => 2,
			'operator'           => 'rx',
			'operator_arg'       => $sentinel,
			'operator_negated'   => false,
			'targets'            => [
				[ 'collection' => 'ARGS', 'selector' => null, 'negated' => false, 'count' => false, 'regex' => false ],
			],
			'transforms'         => [ 'none', 'lowercase' ],
			'action'             => 'block',
			'severity'           => 'critical',
			'message'            => 'Sentinel',
			'tags'               => [],
			'paranoia'           => 1,
			'category'           => '',
			'setvars'            => [],
			'chain'              => [],
			'capture'            => false,
			'skip_after'         => null,
			'multi_match'        => false,
			'warnings'           => [],
			'logdata'            => '%{MATCHED_VAR_NAME}',
			'marker'             => null,
			'unconditional'      => false,
			'suppress_rule_ids'  => [],
			'suppress_rule_tags' => [],
		];
	}

	private static function detect( int $id, string $family, string $action, array $audience, string $sentinel ) :array {
		return [
			'id'       => $id,
			'role'     => 'detect',
			'name'     => 'Sentinel '.$family,
			'family'   => $family,
			'plan'     => 'free',
			'action'   => $action,
			'audience' => $audience,
			'excludes' => [],
			'engine'   => self::engineRule( $id, $sentinel ),
		];
	}
}
