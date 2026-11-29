<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Provider\BackupCodes;

class MfaBackupCodeDelete extends MfaUserConfigBase {

	public const SLUG = 'mfa_profile_backup_code_delete';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$available = self::con()->comps->mfa->getProvidersAvailableToUser( $this->getActiveWPUser() );
		/** @var ?BackupCodes $provider */
		$provider = $available[ BackupCodes::ProviderSlug() ] ?? null;
		if ( empty( $provider ) ) {
			$msg = __( 'This action is unavailable for your profile at this time.', 'wp-simple-firewall' );
			$success = false;
		}
		else {
			$provider->removeFromProfile();
			$msg = __( 'Login backup codes have been removed from your profile', 'wp-simple-firewall' );
			$success = true;
		}

		// Once removed, the profile section is drawn again without the code, which says all there is to say.
		$this->response()->setPayload( [
			'message'    => $msg,
			'show_toast' => !$success,
		] )->setPayloadSuccess( $success );
	}
}
