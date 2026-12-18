<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\{
	LoginIntentRequestCapture,
	LoginRequestValues
};
use FernleafSystems\Wordpress\Services\Services;

/**
 * The 2FA login form's submission.
 */
class MfaLoginVerifyStep extends BaseAction {

	use Traits\AuthNotRequired;

	public const SLUG = 'wp_login_2fa_verify';

	/**
	 * No action nonce: the form is only ever shown to a logged-out visitor, whose action nonce is the same for every
	 * visitor and proves nothing. The login capture verifies the login nonce and the code. A nonce would also break
	 * the form for a visitor who logs in elsewhere while it's open, such as with the email's login link.
	 */
	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_ORDINARY => ExternalEntryGuard::PROOF_NONE,
		];
	}

	protected function exec() {
		$success = false;

		if ( Services::Request()->isPost() ) {
			if ( Services::WpUsers()->isUserLoggedIn() ) {
				// Already logged in, such as with the email's login link while this form was open: send them on, as a
				// completed 2FA login is. A form post can't loop, so this skips the redirect loop guard, which the
				// login link's own redirect moments earlier would otherwise trip.
				Services::Response()->redirect(
					LoginRequestValues::safeRedirect( $this->fields()->string( 'redirect_to', '' ), admin_url() ),
					[], true, false
				);
			}
			else {
				$success = true;
				add_action( 'wp_loaded', function () {
					// Only at the login URL, where the form posts. Anywhere else a refused request would be redirected
					// to the login URL, revealing a renamed one. Checked here, once login URL filters are in place.
					if ( Services::WpGeneral()->isLoginUrl() ) {
						( new LoginIntentRequestCapture() )->runCapture();
						// TODO: move the render that's embedded in the capture.
					}
				}, 8 ); // before rename login render
			}
		}

		$this->response()->setPayload()->setPayloadSuccess( $success );
	}
}
