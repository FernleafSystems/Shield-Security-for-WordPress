<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Utilities\Tool;

use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;
use FernleafSystems\Wordpress\Services\Utilities\Ssl;

class SslStatus {

	/**
	 * Testing the certificate opens a connection from the site to itself, so the result is kept. A certificate with
	 * more than 3 days left is valid, and that's kept for 48 hours, or only until it has 3 days left, so the warning
	 * shows on time. Anything else is tested again after 15 minutes, so a renewed certificate or a failure that was
	 * only the connection clears quickly. It's kept per home and site URL, so changing either tests again straight
	 * away.
	 */
	public static function Check() :string {
		$WP = Services::WpGeneral();
		$homeURL = $WP->getHomeUrl();
		$key = 'apto_site_ssl_check_'.\substr( \md5( $homeURL.'|'.$WP->getWpUrl() ), 0, 12 );
		$status = Transient::Get( $key );
		if ( empty( $status ) ) {
			$srvSSL = new Ssl();
			$keepFor = 15*\MINUTE_IN_SECONDS;

			if ( \strpos( $homeURL, 'https://' ) !== 0 ) {
				$status = 'visitor_unprotected';
			}
			elseif ( \strpos( $WP->getWpUrl(), 'https://' ) !== 0 ) {
				$status = 'settings_inconsistent';
			}
			elseif ( $srvSSL->isEnvSupported() ) {
				try {
					// first verify SSL cert:
					$srvSSL->getCertDetailsForDomain( $homeURL );

					// If we didn't throw an exception, we got it. Its expiry is 0 when the certificate doesn't give one.
					$expiresAt = $srvSSL->getExpiresAt( $homeURL );
					if ( $expiresAt <= 0 ) {
						throw new \Exception( 'Failed to get expiry.' );
					}

					$timeRemaining = $expiresAt - Services::Request()->ts();
					if ( $timeRemaining < 0 ) {
						$status = 'ssl_expired';
					}
					elseif ( $timeRemaining <= 3*\DAY_IN_SECONDS ) {
						$status = 'ssl_expires_soon';
					}
					else {
						$status = 'ssl_valid';
						$keepFor = \min( 2*\DAY_IN_SECONDS, $timeRemaining - 3*\DAY_IN_SECONDS );
					}
				}
				catch ( \Exception $e ) {
					$status = 'ssl_test_fail';
				}
			}
			else {
				// No connection is made, and the server's support for the test rarely changes.
				$status = 'ssl_test_unavailable';
				$keepFor = 2*\DAY_IN_SECONDS;
			}
			Transient::Set( $key, $status, $keepFor );
		}
		return $status;
	}
}
