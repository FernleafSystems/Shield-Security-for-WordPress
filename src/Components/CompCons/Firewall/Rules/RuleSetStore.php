<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles\{
	EnvelopeVerifier,
	SignedFileRefused
};

/**
 * Where the rule set comes from: the last downloaded set whose signature verified, or else the set bundled with this
 * release. A downloaded set is stored as its verified payload, in an option WordPress doesn't autoload, so reading it
 * back never needs another signature check.
 */
class RuleSetStore {

	use PluginControllerConsumer;

	/**
	 * The option, unprefixed, that holds the downloaded set.
	 */
	public const OPTION = 'fw_rules_download';

	private EnvelopeVerifier $verifier;

	private ?string $bundledFile;

	public function __construct( ?EnvelopeVerifier $verifier = null, ?string $bundledFile = null ) {
		$this->verifier = $verifier ?? Schema::verifier();
		$this->bundledFile = $bundledFile;
	}

	public function current() :?RuleSet {
		return $this->downloaded() ?? $this->bundled();
	}

	public function downloaded() :?RuleSet {
		$stored = NetworkOption::get( $this->optionKey() );
		if ( \is_array( $stored ) && ( $stored[ 'schema' ] ?? null ) === Schema::VERSION && \is_string( $stored[ 'payload' ] ?? null ) ) {
			try {
				return RuleSet::fromPayload( $stored[ 'payload' ] );
			}
			catch ( SignedFileRefused $e ) {
			}
		}
		return null;
	}

	public function bundled() :?RuleSet {
		$file = $this->bundledFile ?? Schema::bundledFile();
		$bytes = \is_file( $file ) ? \file_get_contents( $file ) : false;
		if ( \is_string( $bytes ) ) {
			try {
				return RuleSet::fromPayload( $this->verifier->verify( $bytes )->payload );
			}
			catch ( SignedFileRefused $e ) {
			}
		}
		return null;
	}

	/**
	 * Verifies a downloaded envelope and stores it, unless it's older than the set already held.
	 * @throws SignedFileRefused
	 */
	public function storeDownload( string $envelope ) :RuleSet {
		$payload = $this->verifier->verify( $envelope )->payload;
		$set = RuleSet::fromPayload( $payload );
		$current = $this->current();
		if ( $current !== null && $set->sequence < $current->sequence ) {
			throw new SignedFileRefused( 'older_sequence' );
		}
		if ( $current === null || $set->sequence !== $current->sequence || $this->downloaded() === null ) {
			NetworkOption::set( $this->optionKey(), [
				'schema'  => Schema::VERSION,
				'payload' => $payload,
			] );
		}
		return $set;
	}

	public function clear() :void {
		NetworkOption::delete( $this->optionKey() );
	}

	private function optionKey() :string {
		return self::con()->prefix( self::OPTION );
	}
}
