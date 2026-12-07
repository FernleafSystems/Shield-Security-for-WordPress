<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Exceptions\ActionException;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support\CentralDisabledException;

class ShieldCentralCreatePairingToken extends BaseAction {

	public const SLUG = 'shield_central_create_pairing_token';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
			ExternalEntryGuard::ENTRY_REST => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	/**
	 * @throws \Exception
	 */
	protected function exec() {
		try {
			$issued = self::con()->comps->central->issuePairingToken();
		}
		catch ( CentralDisabledException $e ) {
			throw new ActionException( $e->getMessage(), 0, $e );
		}
		$this->response()
			 ->setPayload( $issued )
			 ->setPayloadSuccess( true );
	}
}
