<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Utilties\PasskeyCompatibilityCheck;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * Where each of Shield's own two-factor methods stands on this site: whether it works, and if not, why not. A method
 * works when login uses it: its provider is enabled, login offers it, and for email, a role is required to use it or
 * anyone may turn it on. Configure, the admin two-factor drawer, the administrator coverage count and the setup guide
 * read these, and each decides for itself what they mean for it.
 *
 * Backup codes only work beside another method, so they aren't one of these.
 */
class TwoFactorMethodFacts {

	use PluginControllerConsumer;

	public const WORKS = 'works';

	public const SWITCHED_OFF = 'switched_off';

	/**
	 * Switched on, but another plugin or custom code has left it out of the methods login offers.
	 */
	public const TAKEN_OUT = 'taken_out';

	/**
	 * Email is switched on and waits for the site to show it can send email.
	 */
	public const EMAIL_UNVERIFIED = 'email_unverified';

	/**
	 * Email would work, but no role is required to use it and nobody else may turn it on.
	 */
	public const EMAIL_FOR_NOBODY = 'email_for_nobody';

	public const YUBIKEY_CREDENTIALS_INCOMPLETE = 'yubikey_credentials_incomplete';

	/**
	 * Passkeys are switched on, but this server lacks what they need.
	 */
	public const SERVER_UNSUPPORTED = 'server_unsupported';

	/**
	 * Switched on and offered, but not working for a reason other than those above, such as all of Shield's
	 * protection being switched off.
	 */
	public const NOT_WORKING = 'not_working';

	/**
	 * Each method and the setting that switches it on.
	 */
	public const SWITCHES = [
		Provider\Email::class      => 'enable_email_authentication',
		Provider\GoogleAuth::class => 'enable_google_authenticator',
		Provider\Yubikey::class    => 'enable_yubikey',
		Provider\Passkey::class    => 'enable_passkeys',
	];

	/**
	 * @param key-of<self::SWITCHES> $provider
	 * @return self::WORKS|self::SWITCHED_OFF|self::TAKEN_OUT|self::EMAIL_UNVERIFIED|self::EMAIL_FOR_NOBODY|self::YUBIKEY_CREDENTIALS_INCOMPLETE|self::SERVER_UNSUPPORTED|self::NOT_WORKING
	 */
	public function state( string $provider ) :string {
		$con = self::con();
		$opts = $con->opts;

		if ( !$opts->optIs( self::SWITCHES[ $provider ], 'Y' ) ) {
			$state = self::SWITCHED_OFF;
		}
		elseif ( !$con->comps->mfa->isProviderOffered( $provider ) ) {
			$state = self::TAKEN_OUT;
		}
		elseif ( $provider::ProviderEnabled() ) {
			$state = $provider === Provider\Email::class && !$this->hasEmailAudience() ? self::EMAIL_FOR_NOBODY : self::WORKS;
		}
		elseif ( $provider === Provider\Email::class
				 && ( new EmailDeliveryVerification() )->status() !== EmailDeliveryVerification::STATUS_VERIFIED ) {
			$state = self::EMAIL_UNVERIFIED;
		}
		elseif ( $provider === Provider\Yubikey::class
				 && ( empty( $opts->optGet( 'yubikey_app_id' ) ) || empty( $opts->optGet( 'yubikey_api_key' ) ) ) ) {
			$state = self::YUBIKEY_CREDENTIALS_INCOMPLETE;
		}
		elseif ( $provider === Provider\Passkey::class && !( new PasskeyCompatibilityCheck() )->run() ) {
			$state = self::SERVER_UNSUPPORTED;
		}
		else {
			$state = self::NOT_WORKING;
		}

		return $state;
	}

	/**
	 * @param key-of<self::SWITCHES> $provider
	 */
	public function works( string $provider ) :bool {
		return $this->state( $provider ) === self::WORKS;
	}

	/**
	 * No method works, and Yubikey isn't switched on waiting only for its credentials. Switching Yubikey on is a
	 * choice made that Configure completes, so whether it's complete is said on its own. Passkeys on a server that
	 * can't use them are no method, as nothing in Configure completes them. Configure raises having no method, and
	 * the setup guide's two-factor step isn't in place while there's none.
	 */
	public function hasNoMethod() :bool {
		$hasMethod = false;
		foreach ( \array_keys( self::SWITCHES ) as $provider ) {
			$hasMethod = \in_array( $this->state( $provider ), [ self::WORKS, self::YUBIKEY_CREDENTIALS_INCOMPLETE ], true );
			if ( $hasMethod ) {
				break;
			}
		}
		return !$hasMethod;
	}

	/**
	 * The roles that must use email two-factor authentication, by their translated names in the setting's order. A role
	 * WordPress doesn't know (one added by filter) keeps its slug.
	 * @return list<string>
	 */
	public function emailRequiredRoleNames() :array {
		$roleNames = wp_roles()->get_names();
		return \array_map(
			fn( string $role ) :string => isset( $roleNames[ $role ] ) ? translate_user_role( $roleNames[ $role ] ) : $role,
			\array_values( self::con()->comps->opts_lookup->getLoginGuardEmailAuth2FaRoles() )
		);
	}

	/**
	 * Whether email reaches anyone: a role is required to use it, or anyone may turn it on for themselves.
	 */
	private function hasEmailAudience() :bool {
		return Provider\Email::AnyUserCanTurnOn()
			   || \count( self::con()->comps->opts_lookup->getLoginGuardEmailAuth2FaRoles() ) > 0;
	}
}
