<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support;

/**
 * Values kept, as their SHA-256, in one option until each expires. Expired values are dropped whenever the option is read.
 */
abstract class ExpiringHashStore {

	public const OPTION_KEY = '';

	public function add( string $value, int $ttlSeconds ) :void {
		$entries = $this->unexpired();
		$entries[ $this->hash( $value ) ] = [
			'expires_at' => \time() + $ttlSeconds,
			'created_at' => \time(),
		];
		$this->write( $entries );
	}

	public function has( string $value ) :bool {
		$entries = $this->unexpired();
		if ( \count( $entries ) !== \count( $this->stored() ) ) {
			$this->write( $entries );
		}
		return $value !== '' && isset( $entries[ $this->hash( $value ) ] );
	}

	public function forget( string $value ) :void {
		$entries = $this->unexpired();
		unset( $entries[ $this->hash( $value ) ] );
		$this->write( $entries );
	}

	private function stored() :array {
		$stored = \get_option( static::OPTION_KEY, [] );
		return \is_array( $stored ) ? $stored : [];
	}

	private function unexpired() :array {
		$now = \time();
		return \array_filter(
			$this->stored(),
			static fn( $entry ) :bool => \is_array( $entry ) && (int)( $entry[ 'expires_at' ] ?? 0 ) > $now
		);
	}

	private function write( array $entries ) :void {
		\update_option( static::OPTION_KEY, $entries, false );
	}

	private function hash( string $value ) :string {
		return \hash( 'sha256', $value );
	}
}
