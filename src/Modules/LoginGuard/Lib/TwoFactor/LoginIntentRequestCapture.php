<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\{
	Actions\FullPageDisplay\FullPageDisplayDynamic,
	Actions\Render\FullPage\Mfa\ShieldLoginIntentPage,
	Actions\Render\FullPage\Mfa\WpReplicaLoginIntentPage,
	Exceptions\ActionDoesNotExistException,
	Exceptions\ActionException,
	Exceptions\ActionTypeDoesNotExistException,
	Utility\RequestFields
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Exceptions\{
	CouldNotValidate2FA,
	InvalidLoginIntentException,
	LoginCancelException,
	NoActiveProvidersForUserException,
	NotValidUserException,
	OtpVerificationFailedException,
	TooManyAttemptsException
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

class LoginIntentRequestCapture {

	use PluginControllerConsumer;

	private \WP_User $user;

	private string $loginNonce;

	public function runCapture() {
		$con = self::con();
		$req = Services::Request();

		try {
			$userID = RequestFields::PositiveIntFrom( $req->post( 'wp_user_id' ) );
			$loginNonce = LoginRequestValues::nonEmptyString( $req->post( 'login_nonce' ) );
			if ( $userID === null || $loginNonce === null ) {
				throw new NotValidUserException();
			}
			$user = Services::WpUsers()->getUserById( $userID );
			if ( !$user instanceof \WP_User ) {
				throw new NotValidUserException();
			}
			$this->user = $user;
			$this->loginNonce = $loginNonce;
			$this->capture();
		}
		catch ( NotValidUserException $e ) {
			// output error about no login intent so there's no way to discern externally whether such a user exists
			Services::Response()->redirectToLogin( [
				'shield_msg' => 'no_user_login_intent'
			] );
		}
		catch ( InvalidLoginIntentException $e ) {
			Services::Response()->redirectToLogin( [
				'shield_msg' => 'no_user_login_intent'
			] );
		}
		catch ( LoginCancelException $e ) {
			// This should always be a user since we can only throw this exception after loading the user
			$con->user_metas->for( $this->user )->login_intents = [];
			$redirect = LoginRequestValues::safeRedirect( $req->post( 'cancel_href' ), '' );
			$redirect === '' ? Services::Response()->redirectToLogin() : Services::Response()->redirect( $redirect );
		}
		catch ( TooManyAttemptsException $e ) {
			$con->user_metas->for( $this->user )->login_intents = [];
			Services::Response()->redirectToLogin( [
				'shield_msg' => 'too_many_attempts'
			] );
		}
		catch ( NoActiveProvidersForUserException $e ) {
			$con->user_metas->for( $this->user )->login_intents = [];
			Services::Response()->redirectToLogin( [
				'shield_msg' => 'no_providers'
			] );
		}
		catch ( OtpVerificationFailedException|CouldNotValidate2FA $e ) {
			// Allow a further attempt to 2FA
			try {
				$redirectFallback = $req->getPath();
				$con->action_router->action( FullPageDisplayDynamic::class, [
					'render_slug' => $con->opts->optIs( 'mfa_verify_page', MfaController::LOGIN_INTENT_PAGE_FORMAT_SHIELD ) ? ShieldLoginIntentPage::SLUG : WpReplicaLoginIntentPage::SLUG,
					'render_data' => LoginRequestValues::buildLoginIntentRenderData( [
						'user_id'           => $this->user->ID,
						'include_body'      => true,
						'plain_login_nonce' => $this->loginNonce,
						'interim_login'     => $req->request( 'interim-login', false, '' ),
						'redirect_to'       => $req->request( 'redirect_to', false, '' ),
						'rememberme'        => $req->request( 'rememberme', false, '' ),
						'cancel_href'       => $req->request( 'cancel_href', false, '' ),
						'msg_error'         => __( 'Could not verify your 2FA codes', 'wp-simple-firewall' ),
					], $redirectFallback ),
				] );
			}
			catch ( ActionException $e ) {
				die( esc_html( $e->getMessage() ) );
			}
		}
		catch ( ActionException $e ) {
		}
	}

	/**
	 * @throws ActionException
	 * @throws CouldNotValidate2FA
	 * @throws InvalidLoginIntentException
	 * @throws LoginCancelException
	 * @throws NoActiveProvidersForUserException
	 * @throws OtpVerificationFailedException
	 * @throws ActionDoesNotExistException
	 * @throws ActionTypeDoesNotExistException
	 * @throws TooManyAttemptsException
	 */
	private function capture() {
		$con = self::con();
		$req = Services::Request();

		// The login form is read here, and only here: providers receive its fields rather than reading the request.
		// A posted field takes precedence over the same field in the query.
		$submitted = \array_merge(
			$req->query,
			$req->post
		);
		$validatedSlug = ( new LoginIntentRequestValidate() )
			->setWpUser( $this->user )
			->run( $this->loginNonce, $submitted, LoginRequestValues::isToken( $req->post( 'cancel' ), '1' ) );

		if ( $validatedSlug ) {
			wp_set_auth_cookie( $this->user->ID, LoginRequestValues::isToken( $req->post( 'rememberme' ), 'forever' ) );

			if ( LoginRequestValues::isToken( $req->post( 'skip_mfa' ), 'Y' ) ) {
				( new MfaSkip() )->addMfaSkip( $this->user );
			}

			$con->comps->events->fireEvent( '2fa_success', [
				'audit_params' => [ 'subject_user_id' => $this->user->ID ],
			] );
			$con->comps->login_success->recordSuccessfulLogin( $this->user );

			global $interim_login;
			$interim_login = LoginRequestValues::isToken( $req->request( 'interim-login' ), '1' );
			if ( $interim_login ) {
				add_filter( 'login_message', '__return_empty_string', 100, 0 );

				$redirectFallback = $req->getPath();
				$con->action_router->action( FullPageDisplayDynamic::class, [
					'render_slug' => WpReplicaLoginIntentPage::SLUG,
					'render_data' => LoginRequestValues::buildLoginIntentRenderData( [
						'user_id'           => $this->user->ID,
						'include_body'      => false,
						'interim_message'   => __( '2FA authentication verified successfully.', 'wp-simple-firewall' ),
						'plain_login_nonce' => $this->loginNonce,
						'interim_login'     => $req->request( 'interim-login', false, '' ),
						'redirect_to'       => $req->request( 'redirect_to', false, '' ),
						'rememberme'        => $req->request( 'rememberme', false, '' ),
						'cancel_href'       => $req->request( 'cancel_href', false, '' ),
					], $redirectFallback ),
				] );
			}

			$fallback = $req->getPath();
			$redirect = LoginRequestValues::safeRedirect( $req->request( 'redirect_to', false, $fallback ), $fallback );
			Services::Response()->redirect(
				LoginRequestValues::safeRedirect(
					apply_filters( 'login_redirect', $redirect, $redirect, $this->user ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's login_redirect filter, applied once 2FA completes so callbacks can still choose where the user goes.
					$fallback
				),
				[], true, false
			);
		}
	}
}
