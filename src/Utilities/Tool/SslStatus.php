<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Utilities\Tool;

use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;
use FernleafSystems\Wordpress\Services\Utilities\Ssl;

class SslStatus {

	/**
	 * Testing the certificate opens a connection from the site to itself, so the result is kept. A certificate with
	 * 15 days or more left can't run out within 12 hours, so that result is kept for 12. Any problem is tested
	 * again after 5 minutes, so a renewed certificate or a failure that was only the connection clears quickly.
	 * It's kept per home and site URL, so changing either tests again straight away.
	 */
	public static function Check() :string {
		$WP = Services::WpGeneral();
		$homeURL = $WP->getHomeUrl();
		$key = 'apto_site_ssl_check_'.\substr( \md5( $homeURL.'|'.$WP->getWpUrl() ), 0, 12 );
		$status = Transient::Get( $key );
		if ( empty( $status ) ) {
			$srvSSL = new Ssl();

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

					// If we didn't throw an exception, we got it.
					$expiresAt = $srvSSL->getExpiresAt( $homeURL );
					if ( $expiresAt < 0 ) {
						throw new \Exception( 'Failed to get expiry.' );
					}

					$timeRemaining = $expiresAt - Services::Request()->ts();
					$isExpired = $timeRemaining < 0;
					$daysLeft = $isExpired ? 0 : (int)\round( $timeRemaining/\DAY_IN_SECONDS, 0, \PHP_ROUND_HALF_DOWN );
					$status = $isExpired ? 'ssl_expired' : ( $daysLeft < 15 ? 'ssl_expires_soon' : 'ssl_valid' );
				}
				catch ( \Exception $e ) {
					$status = 'ssl_test_fail';
				}
			}
			else {
				$status = 'ssl_test_unavailable';
			}
			Transient::Set( $key, $status, \in_array( $status, [ 'ssl_valid', 'ssl_test_unavailable' ], true )
				? 12*\HOUR_IN_SECONDS : 5*\MINUTE_IN_SECONDS );
		}
		return $status;
	}
}
