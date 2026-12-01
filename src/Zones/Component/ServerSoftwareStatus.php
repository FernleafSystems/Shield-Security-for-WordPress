<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\MeterAnalysis\Component\{
	SystemPhpVersion,
	SystemSslCertificate
};
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Tool\{
	DbPasswordStrength,
	SslStatus
};
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;
use FernleafSystems\Wordpress\Services\Services;

class ServerSoftwareStatus extends Base {

	public function title() :string {
		return __( 'Server Software Status', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'A high-level overview of your WordPress hosting server software.', 'wp-simple-firewall' );
	}

	/**
	 * @inheritDoc
	 */
	protected function status() :array {
		$status = parent::status();
		$status[ 'level' ] = EnumEnabledStatus::GOOD;

		if ( !Services::Data()->getPhpVersionIsAtLeast( SystemPhpVersion::MIN_VERSION ) ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			/* translators: %s: PHP version number */
			$status[ 'exp' ][] = sprintf( __( "PHP version should ideally be at least %s.", 'wp-simple-firewall' ), SystemPhpVersion::MIN_VERSION );
		}
		if ( SslStatus::Check() !== 'ssl_valid' ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = ( new SystemSslCertificate() )->descUnprotected();
		}
		if ( !( new DbPasswordStrength() )->isStrong() ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = __( "WP Database password appears to be weak.", 'wp-simple-firewall' );
		}

		if ( $status[ 'level' ] === EnumEnabledStatus::GOOD ) {
			$status[ 'exp' ][] = __( "PHP, MySQL password, and your SSL Certificate all appear to be in good order.", 'wp-simple-firewall' );
		}

		return $status;
	}
}
