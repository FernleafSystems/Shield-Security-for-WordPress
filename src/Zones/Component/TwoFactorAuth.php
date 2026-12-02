<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Provider\{
	AbstractShieldProvider,
	Email,
	GoogleAuth,
	Passkey,
	Yubikey
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\TwoFactorMethodFacts;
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
		$methods = new TwoFactorMethodFacts();
		$providers = $this->workingMethodNames( $methods );

		// No method at all is Important: a strong recommendation, not one Shield forces. These general settings
		// aren't rated with the two-factor topic, so the app and passkey row raises it there too.
		if ( $methods->hasNoMethod() ) {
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
		$methods = new TwoFactorMethodFacts();
		$state = $methods->state( Email::class );

		// Each reason means email verification isn't in effect. That's only said while another method works.
		$status[ 'level' ] = $state === TwoFactorMethodFacts::WORKS ? EnumEnabledStatus::GOOD : EnumEnabledStatus::OFF;
		switch ( $state ) {
			case TwoFactorMethodFacts::SWITCHED_OFF:
				$status[ 'exp' ][] = $this->explanationFixedBy( __( 'Email-based verification is disabled.', 'wp-simple-firewall' ), 'enable_email_authentication' );
				break;
			case TwoFactorMethodFacts::TAKEN_OUT:
				$status[ 'exp' ][] = $this->takenOutExplanation( Email::class );
				break;
			case TwoFactorMethodFacts::EMAIL_UNVERIFIED:
				// Said beside the switch that's on, as what it's waiting for: the verification dialog says where it went.
				$status[ 'exp' ][] = $this->explanationFixedBy( __( 'Waiting for email delivery to be verified: email-based verification turns on once the link in the verification email is opened.', 'wp-simple-firewall' ), 'enable_email_authentication' );
				break;
			case TwoFactorMethodFacts::EMAIL_FOR_NOBODY:
				$status[ 'exp' ][] = $this->explanationFixedBy( __( 'Email-based verification is enabled, but no user audience is allowed or enforced to use it.', 'wp-simple-firewall' ), 'two_factor_auth_user_roles' );
				break;
			default:
				break;
		}

		// With no method at all, setting up email is one way to fix that, so it's Important with the rest.
		if ( $status[ 'level' ] === EnumEnabledStatus::OFF && $methods->hasNoMethod() ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
		}

		return $status;
	}

	/**
	 * @return array{level:string,exp:list<string>}
	 */
	private function otpPasskeysConfigureStatus() :array {
		$status = parent::status();
		$methods = new TwoFactorMethodFacts();
		$usableProviders = [];
		$reasons = [];
		$takenOut = [];

		foreach ( [ GoogleAuth::class, Yubikey::class, Passkey::class ] as $provider ) {
			$state = $methods->state( $provider );
			if ( $state === TwoFactorMethodFacts::WORKS ) {
				$usableProviders[] = $provider::ProviderName();
			}
			elseif ( $state === TwoFactorMethodFacts::TAKEN_OUT ) {
				$takenOut[] = $this->takenOutExplanation( $provider );
			}
			else {
				$reason = $this->otpPasskeyReason( $provider, $state );
				if ( $reason !== '' ) {
					$reasons[] = $reason;
				}
			}
		}

		// A method that's switched off is a choice, so it doesn't matter while another works. One that something else
		// has taken out isn't, so it's always said. Only having no method at all, email included, is raised.
		if ( empty( $usableProviders ) ) {
			$status[ 'exp' ] = \array_merge( $takenOut, $reasons );
			if ( $methods->hasNoMethod() ) {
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
	 * Why an authenticator app, Yubikey or passkeys don't work, other than being taken out. Yubikey and passkeys
	 * switched off aren't said: to have a method at all, email or an authenticator app is what's put forward.
	 * @param class-string<AbstractShieldProvider> $provider
	 * @param string                               $state a TwoFactorMethodFacts state
	 */
	private function otpPasskeyReason( string $provider, string $state ) :string {
		if ( $state === TwoFactorMethodFacts::SWITCHED_OFF ) {
			$reason = $provider === GoogleAuth::class
				? $this->explanationFixedBy( __( 'TOTP authenticator apps are disabled.', 'wp-simple-firewall' ), 'enable_google_authenticator' )
				: '';
		}
		elseif ( $state === TwoFactorMethodFacts::YUBIKEY_CREDENTIALS_INCOMPLETE ) {
			// Both credentials sit beneath the switch, so the switch is where this is put right: either may be missing.
			$reason = $this->explanationFixedBy( __( 'Yubikey OTP is enabled but the Yubico application credentials are incomplete.', 'wp-simple-firewall' ), 'enable_yubikey' );
		}
		elseif ( $state === TwoFactorMethodFacts::SERVER_UNSUPPORTED ) {
			$reason = __( 'Passkeys are enabled but the current server does not support them.', 'wp-simple-firewall' );
		}
		elseif ( $provider === Passkey::class ) {
			$reason = __( 'Passkeys are enabled but not currently usable.', 'wp-simple-firewall' );
		}
		else {
			$reason = '';
		}
		return $reason;
	}

	private function noMethodExplanation() :string {
		return __( 'No two-factor authentication method is turned on and working.', 'wp-simple-firewall' );
	}

	/**
	 * Configure can't put back a method that something else has taken out, so there's nothing here to link to. The
	 * admin two-factor drawer says the same of the same methods.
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
	private function workingMethodNames( TwoFactorMethodFacts $methods ) :array {
		$names = [];
		foreach ( \array_keys( TwoFactorMethodFacts::SWITCHES ) as $provider ) {
			if ( $methods->works( $provider ) ) {
				$names[] = $provider::ProviderName();
			}
		}
		return $names;
	}
}
