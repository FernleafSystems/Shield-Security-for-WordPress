<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\Plugin\Lib\Merlin;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionRoutingController;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\{
	MerlinAction,
	MfaCanEmailSendVerify
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\{
	EmailDeliveryVerification,
	EmailDeliveryVerifiedDialog
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Merlin\Steps\{
	LeakedPasswords,
	TwoFactorEmail
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\{
	SetupGuideDataBuilder,
	SetupGuideState
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * The setup guide's own steps: two-factor login by email, which waits for its emailed link, and refusing leaked
 * passwords.
 */
class SetupGuideSecurityStepsIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionSnapshot = [];

	public function set_up() {
		parent::set_up();
		$this->optionSnapshot = $this->snapshotSelectedOptions( [
			SetupGuideState::OPT_KEY,
			'enable_email_authentication',
			'email_can_send_verified_at',
			'email_can_send_verification_sent_at',
			'enable_google_authenticator',
			'enable_yubikey',
			'enable_passkeys',
			'enable_password_policies',
			'pass_prevent_pwned',
		] );
		$this->requireController()->opts
			->optSet( SetupGuideState::OPT_KEY, [] )
			->optSet( 'enable_email_authentication', 'N' )
			->optSet( 'email_can_send_verified_at', 0 )
			->optSet( 'email_can_send_verification_sent_at', 0 )
			->optSet( 'enable_google_authenticator', 'N' )
			->optSet( 'enable_yubikey', 'N' )
			->optSet( 'enable_passkeys', 'N' )
			->optSet( 'enable_password_policies', 'N' )
			->store();
		// What an earlier emailed link left on this request.
		$this->requireController()->this_req->email_delivery_verified_by_link = null;
		$this->requireController()->this_req->setup_guide_return_step = null;
		$this->loginAsSecurityAdmin();
		\reset_phpmailer_instance();
	}

	public function tear_down() {
		if ( static::con() !== null ) {
			$this->restoreSelectedOptions( $this->optionSnapshot );
		}
		parent::tear_down();
	}

	public function test_turning_on_two_factor_by_email_waits_for_the_emailed_link() :void {
		$payload = $this->submitStep( TwoFactorEmail::SLUG );

		$this->assertTrue( $payload[ 'success' ], (string)$payload[ 'message' ] );
		$this->assertTrue( $payload[ 'step_waiting' ] );
		$this->assertSame( EmailDeliveryVerification::STATUS_PENDING, ( new EmailDeliveryVerification() )->status() );
		$this->assertNotContains( TwoFactorEmail::SLUG, ( new SetupGuideState() )->doneSlugs() );
		$this->assertFalse( ( new TwoFactorEmail() )->skipStep() );
	}

	public function test_the_emailed_link_finishes_the_step_and_brings_the_guide_back_on_it() :void {
		$this->submitStep( TwoFactorEmail::SLUG );

		$this->openVerificationLink();

		$con = $this->requireController();
		$this->assertSame( EmailDeliveryVerification::STATUS_VERIFIED, ( new EmailDeliveryVerification() )->status() );
		$this->assertContains( TwoFactorEmail::SLUG, ( new SetupGuideState() )->doneSlugs() );
		$this->assertSame( TwoFactorEmail::SLUG, $con->this_req->setup_guide_return_step );
		// The guide says it's done, in place of the dialog that says so elsewhere.
		$this->assertFalse( ( new EmailDeliveryVerifiedDialog() )->isRequired() );

		\add_filter( $con->prefix( 'bypass_is_plugin_admin' ), '__return_true' );
		$guide = ( new SetupGuideDataBuilder() )->build();
		\remove_filter( $con->prefix( 'bypass_is_plugin_admin' ), '__return_true' );
		$this->assertTrue( $guide[ 'open_now' ] );
		$this->assertSame( TwoFactorEmail::SLUG, $guide[ 'open_step' ] );
		// Opened as it stands: the step is done, so its form isn't drawn.
		$this->assertFalse( $guide[ 'with_every_form' ] );
		$step = $this->guideStep( $guide, TwoFactorEmail::SLUG );
		$this->assertSame( SetupGuideState::STEP_DONE, $step[ 'state' ] );
		$this->assertSame( '', $step[ 'body' ] );
	}

	public function test_the_emailed_link_for_two_factor_turned_on_elsewhere_leaves_the_guide_alone() :void {
		$this->requireController()->opts->optSet( 'enable_email_authentication', 'Y' )->store();
		( new EmailDeliveryVerification() )->markSent( \time() );
		$this->requireController()->opts->store();

		$this->openVerificationLink();

		$this->assertNull( $this->requireController()->this_req->setup_guide_return_step );
		$this->assertTrue( ( new EmailDeliveryVerifiedDialog() )->isRequired() );
	}

	/**
	 * Started in the guide, then sent again from elsewhere (such as email 2FA turned off and on in Configure): the
	 * link in the newer email isn't the guide's.
	 */
	public function test_the_emailed_link_from_a_later_send_elsewhere_leaves_the_guide_alone() :void {
		$this->submitStep( TwoFactorEmail::SLUG );
		$verification = new EmailDeliveryVerification();
		$verification->markSent( $verification->sentAt() + 60 );
		$this->requireController()->opts->store();

		$this->openVerificationLink();

		$this->assertSame( EmailDeliveryVerification::STATUS_VERIFIED, $verification->status() );
		$this->assertNull( $this->requireController()->this_req->setup_guide_return_step );
		$this->assertNotContains( TwoFactorEmail::SLUG, ( new SetupGuideState() )->doneSlugs() );
	}

	public function test_an_email_that_cant_be_sent_is_a_failure_and_the_step_still_waits() :void {
		\add_filter( 'pre_wp_mail', '__return_false' );
		$payload = $this->submitStep( TwoFactorEmail::SLUG );
		\remove_filter( 'pre_wp_mail', '__return_false' );

		$this->assertFalse( $payload[ 'success' ] );
		$this->assertTrue( $payload[ 'step_waiting' ] );
		$this->assertSame( EmailDeliveryVerification::STATUS_UNSENT, ( new EmailDeliveryVerification() )->status() );
		$this->assertNotContains( TwoFactorEmail::SLUG, ( new SetupGuideState() )->doneSlugs() );
	}

	/**
	 * Turned on in Configure, then sent again from the guide without success: the email Configure sent is still not
	 * the guide's, so its link leaves the guide alone.
	 */
	public function test_a_failed_send_from_the_guide_doesnt_claim_an_earlier_email() :void {
		$this->requireController()->opts->optSet( 'enable_email_authentication', 'Y' )->store();
		( new EmailDeliveryVerification() )->markSent( \time() - 60 );
		$this->requireController()->opts->store();

		\add_filter( 'pre_wp_mail', '__return_false' );
		$payload = $this->submitStep( TwoFactorEmail::SLUG );
		\remove_filter( 'pre_wp_mail', '__return_false' );
		$this->assertFalse( $payload[ 'success' ] );

		$this->openVerificationLink();

		$this->assertSame( EmailDeliveryVerification::STATUS_VERIFIED, ( new EmailDeliveryVerification() )->status() );
		$this->assertNull( $this->requireController()->this_req->setup_guide_return_step );
	}

	/**
	 * What a step means for the site follows its setting as it stands: two-factor switched off in Configure after the
	 * step was done no longer protects logins, whatever the step's record says.
	 */
	public function test_a_done_step_whose_setting_was_undone_says_what_that_means() :void {
		$con = $this->requireController();
		$this->submitStep( TwoFactorEmail::SLUG );
		$this->openVerificationLink();
		$con->opts->optSet( 'enable_email_authentication', 'N' )->store();

		\add_filter( $con->prefix( 'bypass_is_plugin_admin' ), '__return_true' );
		$step = $this->guideStep( ( new SetupGuideDataBuilder() )->build(), TwoFactorEmail::SLUG );
		\remove_filter( $con->prefix( 'bypass_is_plugin_admin' ), '__return_true' );

		$this->assertSame( SetupGuideState::STEP_DONE, $step[ 'state' ] );
		$this->assertSame( $step[ 'outcome_not_set_up' ], $step[ 'outcome_set_up' ] );
	}

	public function test_refusing_leaked_passwords_turns_on_password_policies_with_only_that_check() :void {
		$con = $this->requireController();

		$payload = $this->submitStep( LeakedPasswords::SLUG );

		$this->assertTrue( $payload[ 'success' ], (string)$payload[ 'message' ] );
		$this->assertTrue( $con->comps->opts_lookup->isPassPreventPwned() );
		$this->assertContains( LeakedPasswords::SLUG, ( new SetupGuideState() )->doneSlugs() );
		// A new install's other password policies ask nothing of anyone.
		$this->assertSame( '0', $con->opts->optDefault( 'pass_min_strength' ) );
		$this->assertSame( 0, (int)$con->opts->optDefault( 'pass_expire' ) );
		$this->assertSame( 'N', $con->opts->optDefault( 'pass_force_existing' ) );
	}

	private function submitStep( string $slug ) :array {
		$this->requireController()->this_req->wp_is_ajax = false;
		return $this->requireController()->action_router->action(
			MerlinAction::SLUG,
			[ ActionData::FIELD_FORM => [ 'step_slug' => $slug ] ],
			ActionRoutingController::ACTION_REST
		)->payload();
	}

	private function openVerificationLink() :void {
		$verification = new EmailDeliveryVerification();
		$this->requireController()->action_router->action(
			MfaCanEmailSendVerify::SLUG,
			[ MfaCanEmailSendVerify::FIELD_TOKEN => $verification->linkToken( $verification->sentAt() ) ],
			ActionRoutingController::ACTION_SHIELD
		);
	}

	private function guideStep( array $guide, string $slug ) :array {
		foreach ( $guide[ 'steps' ] as $step ) {
			if ( $step[ 'slug' ] === $slug ) {
				return $step;
			}
		}
		$this->fail( 'The guide has no step '.$slug );
	}
}
