<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles;

/**
 * Ed25519 detached signature checks, as WordPress core checks its update packages. PHP's sodium extension does the
 * work where it's installed; otherwise WordPress's bundled sodium_compat supplies the same function.
 */
final class SignatureCheck {

	public static function isAvailable() :bool {
		self::loadCompat();
		return \function_exists( 'sodium_crypto_sign_verify_detached' );
	}

	public static function verifies( string $signature, string $message, string $rawPublicKey ) :bool {
		if ( \strlen( $signature ) !== 64 || \strlen( $rawPublicKey ) !== 32 || !self::isAvailable() ) {
			return false;
		}
		try {
			return \sodium_crypto_sign_verify_detached( $signature, $message, $rawPublicKey );
		}
		catch ( \SodiumException $e ) {
			return false;
		}
	}

	private static function loadCompat() :void {
		if ( !\function_exists( 'sodium_crypto_sign_verify_detached' ) && \defined( 'ABSPATH' ) && \defined( 'WPINC' ) ) {
			$compat = ABSPATH.WPINC.'/sodium_compat/autoload.php';
			if ( \is_file( $compat ) ) {
				require_once $compat;
			}
		}
	}
}
