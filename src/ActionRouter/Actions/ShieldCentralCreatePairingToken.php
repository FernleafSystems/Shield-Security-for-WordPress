<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support\PairingTokenIssuer;

class ShieldCentralCreatePairingToken extends BaseAction {

	public const SLUG = 'shield_central_create_pairing_token';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_REST => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	/**
	 * @throws \Exception
	 */
	protected function exec() {
		$this->response()
			 ->setPayload( ( new PairingTokenIssuer() )->issue() )
			 ->setPayloadSuccess( true );
	}
}
