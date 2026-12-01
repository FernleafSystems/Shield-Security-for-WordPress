<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Provider\{
	AbstractShieldProvider,
	Email,
	GoogleAuth,
	Passkey,
	Yubikey
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\EmailDeliveryVerification;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Utilties\PasskeyCompatibilityCheck;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class TwoFactorAuth extends Base {

	public function title() :string {
		return __( '2-Factor Authentication', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( "It's best practice to protect user access with at least one 2FA method.", 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Turn on two-factor authentication', 'wp-simple-firewall' ),
			'why'    => __( 'With two-factor authentication, logging in takes a second check as well as the password, such as a code from an app on a phone, so a stolen password alone can\'t be used to log in. Turn on at least one method, then each person sets it up for their own account.', 'wp-simple-firewall' ),
		];
	}

	public function configureRows() :array {
		$generalStatus = $this->configureStatus();
		$emailStatus = $this->emailConfigureStatus();
		$otpPasskeyStatus = $this->otpPasskeysConfigureStatus();
		return [
			$this->buildConfigureRowInput(
				'two_factor_general',
				__( '2FA General Settings', 'wp-simple-firewall' ),
				$generalStatus[ 'level' ],
				__( 'Configure the core login-verification flow and backup access behaviour.', 'wp-simple-firewall' ),
				$generalStatus[ 'exp' ],
				$this->buildConfigureRowScope(
					$this->configZoneComponentSlugs(),
					$this->configureRowOptionsForSections( [ 'section_twofactor_auth' ] ),
					'',
					__( 'Edit 2FA general settings', 'wp-simple-firewall' )
				)
			),
			$this->buildConfigureRowInput(
				'two_factor_email',
				__( 'Email Authentication', 'wp-simple-firewall' ),
				$emailStatus[ 'level' ],
				__( 'Configure email-based verification and role enforcement.', 'wp-simple-firewall' ),
				$emailStatus[ 'exp' ],
				$this->buildConfigureRowScope(
					$this->configZoneComponentSlugs(),
					$this->configureRowOptionsForSections( [ 'section_2fa_email' ] ),
					'',
					__( 'Edit email authentication settings', 'wp-simple-firewall' )
				)
			),
			$this->buildConfigureRowInput(
				'two_factor_otp_passkeys',
				__( 'OTP & Passkeys', 'wp-simple-firewall' ),
				$otpPasskeyStatus[ 'level' ],
				__( 'Configure authenticator apps, Yubikey OTP, and passkey support.', 'wp-simple-firewall' ),
				$otpPasskeyStatus[ 'exp' ],
				$this->buildConfigureRowScope(
					$this->configZoneComponentSlugs(),
					$this->configureRowOptionsForSections( [ 'section_2fa_otp', 'section_2fa_passkeys' ] ),
					'',
					__( 'Edit OTP and passkey settings', 'wp-simple-firewall' )
				)
			),
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function status() :array {
		$status = parent::status();
		$providers = $this->usablePrimaryProviderNames();

		// No method at all is Important: a strong recommendation, not one Shield forces. These general settings
		// aren't rated with the two-factor topic, so the app and passkey row raises it there too.
		if ( $this->hasNoMethod() ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = $this->noMethodExplanation();
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
			if ( \count( $providers ) === 1 ) {
				$status[ 'exp' ][] = sprintf(
					/* translators: %s: name of the 2FA provider */
					__( 'Only 1 usable primary 2FA provider is available: %s.', 'wp-simple-firewall' ),
					$providers[ 0 ]
				);
			}
		}

		return $status;
	}

	/**
	 * @return array{level:string,exp:list<string>}
	 */
	private function emailConfigureStatus() :array {
		$status = parent::status();
		$emailVerificationStatus = ( new EmailDeliveryVerification() )->status();

		// Each reason means email verification isn't in effect. That's only said while another method works.
		if ( $emailVerificationStatus === EmailDeliveryVerification::STATUS_DISABLED ) {
			$status[ 'level' ] = EnumEnabledStatus::OFF;
			$status[ 'exp' ][] = $this->explanationFixedBy( __( 'Email-based verification is disabled.', 'wp-simple-firewall' ), 'enable_email_authentication' );
		}
		elseif ( $this->isTakenOut( Email::class, 'enable_email_authentication' ) ) {
			$status[ 'level' ] = EnumEnabledStatus::OFF;
			$status[ 'exp' ][] = $this->takenOutExplanation( Email::class );
		}
		elseif ( $emailVerificationStatus !== EmailDeliveryVerification::STATUS_VERIFIED ) {
			// Said beside the switch that's on, as what it's waiting for: the verification dialog says where it went.
			$status[ 'level' ] = EnumEnabledStatus::OFF;
			$status[ 'exp' ][] = $this->explanationFixedBy( __( 'Waiting for email delivery to be verified: email-based verification turns on once the link in the verification email is opened.', 'wp-simple-firewall' ), 'enable_email_authentication' );
		}
		elseif ( !$this->hasEmailAudience() ) {
			$status[ 'level' ] = EnumEnabledStatus::OFF;
			$status[ 'exp' ][] = $this->explanationFixedBy( __( 'Email-based verification is enabled, but no user audience is allowed or enforced to use it.', 'wp-simple-firewall' ), 'two_factor_auth_user_roles' );
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
		}

		// With no method at all, setting up email is one way to fix that, so it's Important with the rest.
		if ( $status[ 'level' ] === EnumEnabledStatus::OFF && $this->hasNoMethod() ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
		}

		return $status;
	}

	/**
	 * @return array{level:string,exp:list<string>}
	 */
	private function otpPasskeysConfigureStatus() :array {
		$status = parent::status();
		$usableProviders = [];
		$reasons = [];
		$takenOut = [];

		if ( $this->isUsable( GoogleAuth::class ) ) {
			$usableProviders[] = GoogleAuth::ProviderName();
		}
		elseif ( $this->isTakenOut( GoogleAuth::class, 'enable_google_authenticator' ) ) {
			$takenOut[] = $this->takenOutExplanation( GoogleAuth::class );
		}
		else {
			$reasons[] = $this->explanationFixedBy( __( 'TOTP authenticator apps are disabled.', 'wp-simple-firewall' ), 'enable_google_authenticator' );
		}

		if ( $this->isUsable( Yubikey::class ) ) {
			$usableProviders[] = Yubikey::ProviderName();
		}
		elseif ( $this->isTakenOut( Yubikey::class, 'enable_yubikey' ) ) {
			$takenOut[] = $this->takenOutExplanation( Yubikey::class );
		}
		elseif ( self::con()->opts->optIs( 'enable_yubikey', 'Y' ) ) {
			// Both credentials sit beneath the switch, so the switch is where this is put right: either may be missing.
			$reasons[] = $this->explanationFixedBy( __( 'Yubikey OTP is enabled but the Yubico application credentials are incomplete.', 'wp-simple-firewall' ), 'enable_yubikey' );
		}
		// Yubikey and passkeys switched off aren't said: to have a method at all, email or an authenticator app is
		// what's put forward.

		if ( $this->isUsable( Passkey::class ) ) {
			$usableProviders[] = Passkey::ProviderName();
		}
		elseif ( $this->isTakenOut( Passkey::class, 'enable_passkeys' ) ) {
			$takenOut[] = $this->takenOutExplanation( Passkey::class );
		}
		elseif ( self::con()->opts->optIs( 'enable_passkeys', 'Y' ) ) {
			$reasons[] = ( new PasskeyCompatibilityCheck() )->run()
				? __( 'Passkeys are enabled but not currently usable.', 'wp-simple-firewall' )
				: __( 'Passkeys are enabled but the current server does not support them.', 'wp-simple-firewall' );
		}

		// A method that's switched off is a choice, so it doesn't matter while another works. One that something else
		// has taken out isn't, so it's always said. Only having no method at all, email included, is raised.
		if ( empty( $usableProviders ) ) {
			$status[ 'exp' ] = \array_merge( $takenOut, $reasons );
			if ( $this->hasNoMethod() ) {
				$status[ 'level' ] = EnumEnabledStatus::OKAY;
				\array_unshift( $status[ 'exp' ], $this->noMethodExplanation() );
			}
			else {
				$status[ 'level' ] = EnumEnabledStatus::OFF;
			}
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
			$status[ 'exp' ] = $takenOut;
		}

		return $status;
	}

	/**
	 * No email or authenticator app that works, and neither Yubikey nor passkeys switched on and offered at login.
	 * Switching either of those on is a choice made, so whether it's complete is said on its own, not raised here.
	 * The setup guide's two-factor step is in place exactly when this isn't so.
	 */
	public function hasNoMethod() :bool {
		return empty( $this->usablePrimaryProviderNames() )
			   && !$this->isSwitchedOnAndOffered( Yubikey::class, 'enable_yubikey' )
			   && !$this->isSwitchedOnAndOffered( Passkey::class, 'enable_passkeys' );
	}

	/**
	 * @param class-string<AbstractShieldProvider> $provider
	 */
	private function isSwitchedOnAndOffered( string $provider, string $switchOptKey ) :bool {
		return self::con()->opts->optIs( $switchOptKey, 'Y' ) && self::con()->comps->mfa->isProviderOffered( $provider );
	}

	private function noMethodExplanation() :string {
		return __( 'No two-factor authentication method is turned on and working.', 'wp-simple-firewall' );
	}

	private function hasEmailAudience() :bool {
		return Email::AnyUserCanTurnOn()
			   || \count( self::con()->comps->opts_lookup->getLoginGuardEmailAuth2FaRoles() ) > 0;
	}

	private function isEmailProviderUsable() :bool {
		return $this->isUsable( Email::class ) && $this->hasEmailAudience();
	}

	/**
	 * Enabled here, and offered at login.
	 * @param class-string<AbstractShieldProvider> $provider
	 */
	private function isUsable( string $provider ) :bool {
		return $provider::ProviderEnabled() && self::con()->comps->mfa->isProviderOffered( $provider );
	}

	/**
	 * Switched on here, but another plugin or custom code has left it out of the methods login offers. The admin
	 * two-factor drawer says the same of the same methods.
	 * @param class-string<AbstractShieldProvider> $provider
	 */
	private function isTakenOut( string $provider, string $switchOptKey ) :bool {
		return self::con()->opts->optIs( $switchOptKey, 'Y' ) && !self::con()->comps->mfa->isProviderOffered( $provider );
	}

	/**
	 * Configure can't put back a method that something else has taken out, so there's nothing here to link to.
	 * @param class-string<AbstractShieldProvider> $provider
	 */
	private function takenOutExplanation( string $provider ) :string {
		return sprintf(
			/* translators: %s: name of a two-factor method, such as "Email" */
			__( 'Another plugin or custom code has removed %s from the methods offered at login.', 'wp-simple-firewall' ),
			$provider::ProviderName()
		);
	}

	/**
	 * @return list<string>
	 */
	private function usablePrimaryProviderNames() :array {
		$providers = [];

		if ( $this->isEmailProviderUsable() ) {
			$providers[] = Email::ProviderName();
		}
		foreach ( [ GoogleAuth::class, Yubikey::class, Passkey::class ] as $provider ) {
			if ( $this->isUsable( $provider ) ) {
				$providers[] = $provider::ProviderName();
			}
		}

		return $providers;
	}
}
