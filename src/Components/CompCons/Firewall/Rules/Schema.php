<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles\{
	EnvelopeVerifier,
	TrustedKeys
};

/**
 * The one firewall rule set schema this Shield reads, and how its files are signed. A Shield downloads and runs only
 * sets of this schema; a set of any other schema is refused, even when its signature verifies.
 */
final class Schema {

	public const VERSION = 1;

	public const FORMAT = 'orle-fw-signed/1';

	public const CONTEXT = 'ruleset';

	public const MAX_BYTES = 2097152;

	public const ACTIONS = [ 'off', 'log', 'offense', 'block' ];

	public const LEVELS = [ 'anon', 'user', 'author', 'editor', 'admin' ];

	/**
	 * The keys firewall rule sets are signed with. The API holds the matching private key.
	 */
	public const PRODUCTION_KEYS = [];

	public static function bundledFile() :string {
		return \dirname( __DIR__, 5 ).'/assets/firewall/rules-schema-'.self::VERSION.'.json';
	}

	public static function verifier() :EnvelopeVerifier {
		return new EnvelopeVerifier(
			new TrustedKeys( self::PRODUCTION_KEYS ),
			self::FORMAT,
			self::CONTEXT,
			self::MAX_BYTES
		);
	}

	/**
	 * The rank of an action, so the strongest across a request's hits wins.
	 */
	public static function actionRank( string $action ) :int {
		return (int)\array_search( $action, self::ACTIONS, true );
	}
}
