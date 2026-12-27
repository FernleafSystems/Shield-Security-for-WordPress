<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Exceptions\{
	CouldNotValidate2FA,
	InvalidLoginIntentException,
	LoginCancelException,
	NoActiveProvidersForUserException,
	OtpVerificationFailedException,
	TooManyAttemptsException
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Consumer\WpUserConsumer;

class LoginIntentRequestValidate {

	use PluginControllerConsumer;
	use WpUserConsumer;

	/**
	 * @throws CouldNotValidate2FA
	 * @throws InvalidLoginIntentException
	 * @throws LoginCancelException
	 * @throws NoActiveProvidersForUserException
	 * @throws OtpVerificationFailedException
	 * @throws TooManyAttemptsException
	 * @param array $submitted the login form's submitted fields, passed to each provider to read its own field
	 */
	public function run( string $plainNonce, array $submitted, bool $isCancel = false ) :string {
		$mfaCon = self::con()->comps->mfa;
		$user = $this->getWpUser();

		if ( !$mfaCon->verifyLoginNonce( $user, $plainNonce ) ) {
			throw new InvalidLoginIntentException();
		}

		if ( $isCancel ) {
			// only allowed to cancel if the intent is verified.
			throw new LoginCancelException();
		}

		$providers = $mfaCon->getProvidersActiveForUser( $user );
		if ( empty( $providers ) ) {
			throw new NoActiveProvidersForUserException();
		}

		$validatedSlug = null;
		/** @var OtpVerificationFailedException|null $failedOtpException */
		$failedOtpException = null;
		$failedProviderName = '';
		foreach ( $providers as $provider ) {
			try {
				\ob_start();
				if ( $provider->validateLoginIntent( $mfaCon->findHashedNonce( $user, $plainNonce ), $submitted ) ) {
					if ( \method_exists( $provider, 'postSuccessActions' ) ) {
						$provider->postSuccessActions();
					}
					$this->auditLoginIntent( true, $provider->getProviderName() );
					$validatedSlug = $provider::ProviderSlug();
					break;
				}
			}
			catch ( Exceptions\OtpNotPresentException|Exceptions\ProviderNotActiveForUserException $e ) {
				// Nothing to do here.
			}
			catch ( OtpVerificationFailedException $e ) {
				if ( !$failedOtpException instanceof OtpVerificationFailedException ) {
					$failedOtpException = $e;
					$failedProviderName = $provider->getProviderName();
				}
			}
			finally {
				\ob_end_clean();
			}
		}

		if ( empty( $validatedSlug ) ) {
			if ( $failedOtpException instanceof OtpVerificationFailedException ) {
				$this->auditLoginIntent( false, $failedProviderName );
				throw $failedOtpException;
			}
			throw new CouldNotValidate2FA();
		}

		// Always remove intents after success.
		self::con()->user_metas->for( $user )->login_intents = [];

		return $validatedSlug;
	}

	protected function auditLoginIntent( bool $success, string $providerName ) {
		$user = $this->getWpUser();
		self::con()->comps->events->fireEvent(
			$success ? '2fa_verify_success' : '2fa_verify_fail',
			[
				'audit_params' => [
					'user_login'      => $user->user_login,
					'subject_user_id' => $user->ID,
					'method'          => $providerName,
				]
			]
		);
	}
}
