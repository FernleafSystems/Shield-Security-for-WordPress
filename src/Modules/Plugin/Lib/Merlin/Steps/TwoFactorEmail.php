<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Merlin\Steps;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\{
	EmailDeliveryVerification,
	EmailDeliveryVerificationDialog,
	EmailDeliveryVerificationMailer
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SetupGuideState;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Response;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Component\TwoFactorAuth;

/**
 * Turns on two-factor login by email. Email 2FA only works once the site has shown it can send email, so the step
 * sends the verification email and waits: the step is done when the emailed link is opened, which brings the setup
 * guide back on this step. Until then it says where the email went, and can send it again.
 */
class TwoFactorEmail extends Base {

	public const SLUG = 'two_factor_email';

	public function getName() :string {
		return __( 'Two-Factor Login', 'wp-simple-firewall' );
	}

	/**
	 * In place once the site has a two-factor method, as Configure rates it: email or an authenticator app that
	 * works, or Yubikey or passkeys switched on.
	 */
	public function skipStep() :bool {
		return !( new TwoFactorAuth() )->hasNoMethod();
	}

	public function processStepFormSubmit( array $form ) :Response {
		$con = self::con();
		$resp = parent::processStepFormSubmit( $form );

		$verification = new EmailDeliveryVerification();
		$con->opts->optSet( 'enable_email_authentication', 'Y' );

		// A site that has already shown it can send email has nothing to wait for.
		if ( $verification->status() === EmailDeliveryVerification::STATUS_VERIFIED ) {
			$con->opts->store();
			$resp->success = true;
			$resp->message = __( 'Two-factor login by email is on', 'wp-simple-firewall' );
			return $resp;
		}

		// The step's button always sends: the first time, and again while it waits.
		$resp->success = ( new EmailDeliveryVerificationMailer() )->send();
		if ( $resp->success ) {
			// The link that comes back to the guide is the one from the guide's latest send: its time is what the
			// link carries. A send that failed leaves any earlier link as it was, whoever sent it.
			( new SetupGuideState() )->startTwoFactorEmail( $verification->sentAt() );
			$resp->message = __( 'Verification email sent', 'wp-simple-firewall' );
		}
		else {
			$resp->error = __( "The verification email couldn't be sent. Check your site's email setup.", 'wp-simple-firewall' );
		}
		$con->opts->store();
		// Sent or not, the step stays as it is, waiting for the emailed link, and is drawn again to say where it stands.
		$resp->addData( 'step_waiting', true );
		return $resp;
	}

	protected function getStepRenderData() :array {
		$isWaiting = ( new EmailDeliveryVerification() )->needsVerificationAction();
		$dialog = new EmailDeliveryVerificationDialog();
		$address = $dialog->address();
		$delivery = $dialog->delivery( false );
		// An email that couldn't be sent isn't waited for: the step says so, and offers to send it again.
		$isUnsent = $delivery[ 'tone' ] === 'unsent';

		return [
			'strings' => [
				'step_title'      => __( 'Ask For A Code Sent By Email When People Log In', 'wp-simple-firewall' ),
				'intro_1'         => __( 'With two-factor login, a stolen password alone is no longer enough to get into your site. After their password, people are asked for a code that Shield emails to them.', 'wp-simple-firewall' ),
				/* translators: %s: list of user roles, such as "Administrator, Editor" */
				'intro_roles'     => sprintf( __( 'It applies to these roles: %s.', 'wp-simple-firewall' ), \implode( ', ', $this->roleNames() ) ),
				/* translators: %s: email address */
				'intro_test'      => sprintf( __( "First, we'll send a test email to %s to make sure your site can send email. Two-factor login turns on when you open the link in it.", 'wp-simple-firewall' ), $address ),
				'turn_on_button'  => __( 'Send the test email', 'wp-simple-firewall' ),
				'waiting_heading' => $isUnsent ? __( "The test email wasn't sent", 'wp-simple-firewall' ) : __( 'Check your email', 'wp-simple-firewall' ),
				'waiting_text'    => $isUnsent
					/* translators: %s: email address */
					? sprintf( __( "Your site couldn't send the test email to %s, so two-factor login isn't on. Check your site's email setup, then send it again.", 'wp-simple-firewall' ), $address )
					/* translators: %s: email address */
					: sprintf( __( 'We sent a link to %s. Open it in this browser, where you are logged in, and two-factor login by email turns on. This guide then opens again here.', 'wp-simple-firewall' ), $address ),
				// The delivery line only adds to an email that was sent: when it was, or that its link has expired.
				'waiting_status'  => $isWaiting && !$isUnsent ? $delivery[ 'detail' ] : '',
				'resend_button'   => __( 'Send it again', 'wp-simple-firewall' ),
			],
			'flags'   => [
				'is_waiting' => $isWaiting,
			],
			'vars'    => [
				'waiting_icon' => $isUnsent ? $delivery[ 'icon_class' ] : 'bi bi-envelope-paper',
			],
		];
	}

	/**
	 * @return list<string> the names of the roles asked for an email code, as WordPress names and orders them
	 */
	private function roleNames() :array {
		return \array_values( \array_map(
			'translate_user_role',
			\array_intersect_key(
				wp_roles()->get_names(),
				\array_flip( self::con()->comps->opts_lookup->getLoginGuardEmailAuth2FaRoles() )
			)
		) );
	}
}
