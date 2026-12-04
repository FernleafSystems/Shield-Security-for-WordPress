<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\EmailDeliveryVerification;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Merlin\Steps\TwoFactorEmail;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SetupGuideState;

/**
 * Only an administrator can use the link. Security Admin isn't required, because the link goes to the report address,
 * which may belong to an administrator other than the Security Admin. Anyone else who opens it changes nothing, and
 * the link keeps working.
 *
 * Not requiring Security Admin here is deliberate, not a gap; the owner confirmed it after a security review flagged it
 * in December 2026. Turning on two-factor by email and sending this email both require Security Admin, so the link
 * decides nothing. It only records that the email arrived, which opening it proves, and finishes the setup guide step
 * the Security Admin started.
 */
class MfaCanEmailSendVerify extends BaseAction {

	use Traits\SecurityAdminNotRequired;

	public const SLUG = 'email_send_verify';
	public const FIELD_TOKEN = 'verify_token';

	/**
	 * The link is emailed to the report address, which may belong to a different user than the admin who
	 * triggered it, so a user-bound action nonce cannot prove intent here. The link's own token does.
	 */
	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_ORDINARY => ExternalEntryGuard::PROOF_NONE,
		];
	}

	/**
	 * A link that no longer verifies does nothing: it was already used (such as on a page reload), or a newer send
	 * replaced it, or it expired. While delivery is still unverified, the verification dialog on the page says where
	 * the latest send stands.
	 */
	protected function exec() {
		$con = self::con();
		$verification = new EmailDeliveryVerification();

		$verified = $verification->verifyLinkToken( $this->fields()->string( self::FIELD_TOKEN, '' ) );
		if ( $verified ) {
			// Sent from the setup guide, it's finished there: the page opens the guide on that step.
			$isFromGuide = ( new SetupGuideState() )->finishTwoFactorEmail( $verification->sentAt() );
			$verification->markVerified();
			$con->opts->store();
			$con->this_req->email_delivery_verified_by_link = true;
			if ( $isFromGuide ) {
				$con->this_req->setup_guide_return_step = TwoFactorEmail::SLUG;
			}
		}

		$this->response()->setPayloadSuccess( $verified );
	}
}
