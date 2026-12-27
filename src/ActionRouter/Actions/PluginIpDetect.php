<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\SecurityAdminNotRequired;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Net\FindSourceFromIp;

class PluginIpDetect extends BaseAction {

	use SecurityAdminNotRequired;

	public const SLUG = 'ipdetect';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	public static function FailureMessage() :string {
		return __( 'Could not confirm the visitor IP address source.', 'wp-simple-firewall' );
	}

	protected function exec() {
		$con = self::con();
		$ip = \trim( $this->fields()->string( 'ip', '' ) );
		$source = null;
		if ( Services::IP()->isValidIp_PublicRemote( $ip ) ) {
			// Another plugin can load an older finder. Its one-argument lookup can match an unused IP.
			$run = new \ReflectionMethod( FindSourceFromIp::class, 'run' );
			if ( $run->getNumberOfParameters() >= 2 ) {
				$source = $run->invoke( new FindSourceFromIp(), $ip, $con->comps->opts_lookup->ipSource() );
			}
			if ( $source !== null ) {
				$con->opts->optSet( 'visitor_address_source', $source );
			}
			elseif ( Services::IP()->IpIn( $ip, [ $con->this_req->ip ] ) ) {
				$source = Services::Request()->getIpDetector()->getPublicRequestSource();
			}
		}
		if ( $source !== null ) {
			$con->opts->optSet( 'ipdetect_at', Services::Request()->ts() );
		}
		$this->response()->setPayload( [
			'message'   => $source === null
				? self::FailureMessage()
				: sprintf(
					/* translators: %s: name of the detected IP address source. */
					__( 'IP Source Found: %s', 'wp-simple-firewall' ),
					$source
				),
			'ip_source' => $source,
		] )->setPayloadSuccess( $source !== null );
	}
}
