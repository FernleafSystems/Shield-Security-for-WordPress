<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles\SignedFileRefused;

/**
 * A signed firewall rule set's payload. The API checks every rule before signing, so only what this Shield needs to
 * run the set is read here: a set it can't read is refused whole, never run in part.
 */
final class RuleSet {

	public int $schema;

	public int $sequence;

	public string $issuedAt;

	public bool $killSwitch;

	/**
	 * @var array[] exclusions for every detection rule: { path, param }
	 */
	public array $excludes;

	/**
	 * @var array[] in CRS order: { id, role, engine } and, for detection rules, name, family, plan, action, audience,
	 *              excludes (the rule's own, beyond the set's)
	 */
	public array $rules;

	/**
	 * @throws SignedFileRefused
	 */
	public static function fromPayload( string $payload ) :self {
		$data = \json_decode( $payload, true, 64 );
		if ( !\is_array( $data ) || !\is_int( $data[ 'schema' ] ?? null ) || !\is_int( $data[ 'sequence' ] ?? null )
			 || $data[ 'sequence' ] < 1 || !\is_string( $data[ 'issuedAt' ] ?? null ) || !\is_bool( $data[ 'killSwitch' ] ?? null )
			 || !\is_array( $data[ 'excludes' ] ?? null )
			 || !\is_array( $data[ 'rules' ] ?? null ) || empty( $data[ 'rules' ] ) || !\array_is_list( $data[ 'rules' ] ) ) {
			throw new SignedFileRefused( 'invalid_payload' );
		}
		if ( $data[ 'schema' ] !== Schema::VERSION ) {
			throw new SignedFileRefused( 'schema_mismatch' );
		}
		foreach ( $data[ 'rules' ] as $rule ) {
			if ( !self::readable( $rule ) ) {
				throw new SignedFileRefused( 'invalid_payload' );
			}
		}

		$set = new self();
		$set->schema = $data[ 'schema' ];
		$set->sequence = $data[ 'sequence' ];
		$set->issuedAt = $data[ 'issuedAt' ];
		$set->killSwitch = $data[ 'killSwitch' ];
		$set->excludes = $data[ 'excludes' ];
		$set->rules = $data[ 'rules' ];
		return $set;
	}

	/**
	 * @return array[] detection rules only, keyed by rule ID
	 */
	public function detectionRules() :array {
		$rules = [];
		foreach ( $this->rules as $rule ) {
			if ( $rule[ 'role' ] === 'detect' ) {
				$rules[ $rule[ 'id' ] ] = $rule;
			}
		}
		return $rules;
	}

	private static function readable( $rule ) :bool {
		if ( !\is_array( $rule ) || !\is_int( $rule[ 'id' ] ?? null ) || !\is_array( $rule[ 'engine' ] ?? null )
			 || ( $rule[ 'engine' ][ 'id' ] ?? null ) !== $rule[ 'id' ] ) {
			return false;
		}
		if ( ( $rule[ 'role' ] ?? null ) === 'support' ) {
			return $rule[ 'id' ] >= 0;
		}
		return ( $rule[ 'role' ] ?? null ) === 'detect'
			   && $rule[ 'id' ] > 0
			   && \is_string( $rule[ 'name' ] ?? null )
			   && \is_string( $rule[ 'family' ] ?? null )
			   && \in_array( $rule[ 'plan' ] ?? null, [ 'free', 'pro' ], true )
			   && \in_array( $rule[ 'action' ] ?? null, Schema::ACTIONS, true )
			   && \is_array( $rule[ 'audience' ] ?? null )
			   && \array_diff( $rule[ 'audience' ], Schema::LEVELS ) === []
			   && \is_array( $rule[ 'excludes' ] ?? null );
	}
}
