<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Provider\GoogleAuth;

class MfaGoogleAuthToggle extends MfaUserConfigBase {

	public const SLUG = 'mfa_profile_toggle_ga';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$otp = $this->fields()->string( 'ga_otp', '' );

		$available = self::con()->comps->mfa->getProvidersAvailableToUser( $this->getActiveWPUser() );
		/** @var GoogleAuth $provider */
		$provider = $available[ GoogleAuth::ProviderSlug() ];

		// Only a request with no code at all removes the app: "0" is a code, if a wrong one.
		$result = $otp === '' ? $provider->removeGA() : $provider->activateGA( $otp );

		// The profile section shows the outcome in place: a refused code under the code box, anything else by drawing
		// the section again.
		$this->response()->setPayload( [
			'message'    => $result->success ? $result->msg_text : $result->error_text,
			'show_toast' => false,
		] )->setPayloadSuccess( (bool)( $result->success ) );
	}
}
