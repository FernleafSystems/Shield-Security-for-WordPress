<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\LoginGuard\Lib\TwoFactor;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Provider\{
	Email,
	GoogleAuth,
	Passkey,
	Yubikey
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\TwoFactorMethodFacts;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Utilties\PasskeyCompatibilityCheck;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginControllerInstaller;

class TwoFactorMethodFactsTest extends BaseUnitTest {

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_nothing_switched_on_is_no_method() :void {
		$this->installController();
		$facts = new TwoFactorMethodFacts();

		foreach ( \array_keys( TwoFactorMethodFacts::SWITCHES ) as $provider ) {
			$this->assertSame( TwoFactorMethodFacts::SWITCHED_OFF, $facts->state( $provider ), $provider );
		}
		$this->assertTrue( $facts->hasNoMethod() );
	}

	public function test_a_method_switched_on_and_offered_works() :void {
		$this->installController( [ 'enable_google_authenticator' => 'Y' ] );
		$facts = new TwoFactorMethodFacts();

		$this->assertTrue( $facts->works( GoogleAuth::class ) );
		$this->assertFalse( $facts->hasNoMethod() );
	}

	public function test_a_method_login_does_not_offer_is_taken_out_and_no_method() :void {
		$this->installController( [ 'enable_google_authenticator' => 'Y' ], [ Email::class ] );
		$facts = new TwoFactorMethodFacts();

		$this->assertSame( TwoFactorMethodFacts::TAKEN_OUT, $facts->state( GoogleAuth::class ) );
		$this->assertTrue( $facts->hasNoMethod() );
	}

	public function test_email_works_only_once_delivery_is_verified_and_it_reaches_someone() :void {
		$this->installController( [ 'enable_email_authentication' => 'Y' ] );
		$this->assertSame( TwoFactorMethodFacts::EMAIL_UNVERIFIED, ( new TwoFactorMethodFacts() )->state( Email::class ) );

		$this->installController( [ 'enable_email_authentication' => 'Y', 'email_can_send_verified_at' => 12345 ] );
		$this->assertSame( TwoFactorMethodFacts::EMAIL_FOR_NOBODY, ( new TwoFactorMethodFacts() )->state( Email::class ) );
		$this->assertTrue( ( new TwoFactorMethodFacts() )->hasNoMethod() );

		$this->installController( [ 'enable_email_authentication' => 'Y', 'email_can_send_verified_at' => 12345 ], null, [ 'administrator' ] );
		$this->assertTrue( ( new TwoFactorMethodFacts() )->works( Email::class ) );

		$this->installController( [
			'enable_email_authentication' => 'Y',
			'email_can_send_verified_at'  => 12345,
			'email_any_user_set'          => 'Y',
		] );
		$this->assertTrue( ( new TwoFactorMethodFacts() )->works( Email::class ) );
	}

	/**
	 * Yubikey switched on is a method chosen that Configure completes, so it isn't no method while its credentials
	 * are missing.
	 */
	public function test_yubikey_waiting_for_its_credentials_is_still_a_method() :void {
		$this->installController( [ 'enable_yubikey' => 'Y' ] );
		$facts = new TwoFactorMethodFacts();

		$this->assertSame( TwoFactorMethodFacts::YUBIKEY_CREDENTIALS_INCOMPLETE, $facts->state( Yubikey::class ) );
		$this->assertFalse( $facts->hasNoMethod() );
	}

	/**
	 * Nothing in Configure makes passkeys work on a server that can't use them, so they aren't a method there.
	 */
	public function test_passkeys_on_a_server_that_cannot_use_them_are_no_method() :void {
		// The check itself differs by PHP version, so the server's answer is faked at the check rather than below it.
		\Patchwork\redefine( PasskeyCompatibilityCheck::class.'::run', fn() => false );
		$this->installController( [ 'enable_passkeys' => 'Y' ] );
		$facts = new TwoFactorMethodFacts();

		$this->assertSame( TwoFactorMethodFacts::SERVER_UNSUPPORTED, $facts->state( Passkey::class ) );
		$this->assertTrue( $facts->hasNoMethod() );
	}

	public function test_a_method_switched_on_while_shield_is_switched_off_is_not_working() :void {
		$this->installController( [ 'enable_google_authenticator' => 'Y', 'global_enable_plugin_features' => 'N' ] );

		$this->assertSame( TwoFactorMethodFacts::NOT_WORKING, ( new TwoFactorMethodFacts() )->state( GoogleAuth::class ) );
	}

	/**
	 * @param ?list<class-string> $offered the methods login offers: all of them by default
	 * @param list<string>        $emailRoles
	 */
	private function installController( array $optValues = [], ?array $offered = null, array $emailRoles = [] ) :void {
		$optValues = \array_merge( [ 'global_enable_plugin_features' => 'Y' ], $optValues );

		/** @var Controller $controller */
		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		$controller->opts = new class( $optValues ) {
			private array $values;

			public function __construct( array $values ) {
				$this->values = $values;
			}

			public function optGet( string $key ) {
				return $this->values[ $key ] ?? null;
			}

			public function optIs( string $key, $value ) :bool {
				return $this->optGet( $key ) == $value;
			}
		};
		$controller->comps = (object)[
			'mfa'         => new class( $offered ?? \array_keys( TwoFactorMethodFacts::SWITCHES ) ) {
				private array $offered;

				public function __construct( array $offered ) {
					$this->offered = $offered;
				}

				public function isProviderOffered( string $provider ) :bool {
					return \in_array( $provider, $this->offered, true );
				}
			},
			'opts_lookup' => new class( $controller, $emailRoles ) {
				private Controller $controller;

				private array $emailRoles;

				public function __construct( Controller $controller, array $emailRoles ) {
					$this->controller = $controller;
					$this->emailRoles = $emailRoles;
				}

				public function isPluginEnabled() :bool {
					return $this->controller->opts->optIs( 'global_enable_plugin_features', 'Y' );
				}

				public function getLoginGuardEmailAuth2FaRoles() :array {
					return $this->emailRoles;
				}
			},
		];

		PluginControllerInstaller::install( $controller );
	}
}
