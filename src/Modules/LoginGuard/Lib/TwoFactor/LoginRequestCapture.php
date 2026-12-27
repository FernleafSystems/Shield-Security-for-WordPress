<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\FullPageDisplay\FullPageDisplayDynamic;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\FullPage\Mfa\{
	ShieldLoginIntentPage,
	WpReplicaLoginIntentPage
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Exceptions\ActionException;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Consumer\WpLoginCapture;
use FernleafSystems\Wordpress\Services\Services;

class LoginRequestCapture {

	use ExecOnce;
	use PluginControllerConsumer;
	use WpLoginCapture;

	protected function canRun() :bool {
		return !self::con()->this_req->wp_is_ajax;
	}

	protected function run() {
		$this->setupLoginCaptureHooks();
	}

	protected function captureLogin( \WP_User $user ) {
		$con = self::con();
		$mfaCon = $con->comps->mfa;
		if ( $mfaCon->isSubjectToLoginIntent( $user ) && !Services::WpUsers()->isAppPasswordAuth() ) {

			if ( !$this->canUserMfaSkip( $user ) ) {
				$loginNonce = \bin2hex( \random_bytes( 32 ) );
				$loginNonceHashed = wp_hash_password( $loginNonce.$user->ID );

				$intents = $mfaCon->getActiveLoginIntents( $user );
				$meta = $con->user_metas->for( $user );
				$passkeys = $meta->passkeys;
				// A pending challenge can still be needed by another active login.
				if ( empty( $intents ) && isset( $passkeys[ 'auth_challenge' ] ) ) {
					unset( $passkeys[ 'auth_challenge' ] );
					$meta->passkeys = $passkeys;
				}

				$intents[ $loginNonceHashed ] = [
					'hash'     => $loginNonceHashed,
					'start'    => Services::Request()->ts(),
					'attempts' => 0,
				];

				$meta->login_intents = $intents;

				$loggedInCookie = $this->getLoggedInCookie();
				if ( !empty( $loggedInCookie ) ) {
					$parsed = \wp_parse_auth_cookie( $loggedInCookie );
					if ( !empty( $parsed[ 'token' ] ) ) {
						\WP_Session_Tokens::get_instance( $user->ID )->destroy( $parsed[ 'token' ] );
					}
				}

				Services::WpUsers()->logoutUser( true );
				$req = Services::Request();
				$redirectFallback = $req->getPath();
				try {
					$con->action_router->action( FullPageDisplayDynamic::class, [
						'render_slug' => $con->opts->optIs( 'mfa_verify_page', MfaController::LOGIN_INTENT_PAGE_FORMAT_SHIELD ) ?
							ShieldLoginIntentPage::SLUG : WpReplicaLoginIntentPage::SLUG,
						'render_data' => LoginRequestValues::buildLoginIntentRenderData( [
							'user_id'           => $user->ID,
							'include_body'      => true,
							'plain_login_nonce' => $loginNonce,
							'interim_login'     => $req->request( 'interim-login', false, '' ),
							'redirect_to'       => $req->request( 'redirect_to', false, '' ),
							'rememberme'        => $req->request( 'rememberme', false, '' ),
							'cancel_href'       => $req->request( 'cancel_href', false, '' ),
						], $redirectFallback ),
					] );
				}
				catch ( ActionException $e ) {
					die( esc_html( $e->getMessage() ) );
				}
			}
		}
	}

	private function canUserMfaSkip( \WP_User $user ) :bool {
		$canSkip = apply_filters( 'shield/2fa_skip', ( new MfaSkip() )->canMfaSkip( $user ) );
		return \is_bool( $canSkip ) ? $canSkip : false;
	}

	/**
	 * We override the trait as we don't want to process the 2fa login on the cookie setting
	 * just the wp_login action. But we DO need to capture the cookie being set here.
	 *
	 * @param string $cookie
	 * @param int    $expire
	 * @param int    $expiration
	 * @param int    $userID
	 */
	public function onWpSetLoggedInCookie( $cookie, $expire, $expiration, $userID ) {
		if ( \is_string( $cookie ) ) {
			$this->setLoggedInCookie( $cookie );
		}
	}

	protected function getHookPriority() :int {
		return 15;
	}
}
