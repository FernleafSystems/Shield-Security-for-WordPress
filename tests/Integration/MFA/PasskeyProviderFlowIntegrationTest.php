<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\MFA;

use Dolondro\GoogleAuthenticator\GoogleAuthenticator;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Exceptions\OtpVerificationFailedException;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\LoginIntentRequestValidate;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\MfaController;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Provider\{
	BackupCodes,
	Email,
	GoogleAuth,
	Passkey
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Utilties\{
	MfaRecordsHandler,
	PasskeyBase64Url
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\MFA\Support\{
	PasskeyFixtureLoader,
	PasskeyTestEnvironmentTrait
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class PasskeyProviderFlowIntegrationTest extends ShieldIntegrationTestCase {

	use PasskeyTestEnvironmentTrait;

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'mfa' );
		$this->setUpPasskeyEnvironment();
	}

	public function tear_down() {
		$this->tearDownPasskeyEnvironment();
		parent::tear_down();
	}

	public function test_first_registration_persists_passkey_record_with_generated_handle() :void {
		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$this->assertSame( [], $this->persistedPasskeys( $user ) );

		$this->registerPasskey( $user );

		$records = $this->requireController()->db_con->mfa->getQuerySelector()->filterByUserID( $user->ID )->queryWithResult();
		$this->assertCount( 1, $records );
		$this->assertSame( Passkey::ProviderSlug(), $records[ 0 ]->slug );
		$this->assertSame( 'Desk Key', $records[ 0 ]->label );
		$this->assertTrue( (bool)$records[ 0 ]->passwordless );
		$this->assertSame( PasskeyFixtureLoader::registrationCredentialUniqueId(), $records[ 0 ]->unique_id );
		$this->assertCredentialRecordData(
			$records[ 0 ]->data,
			PasskeyFixtureLoader::registrationCredentialId(),
			PasskeyFixtureLoader::registrationExpectedCounter()
		);
	}

	public function test_repeated_registration_starts_retain_the_first_handle() :void {
		$user = \get_user_by( 'id', $this->createAdministratorUser() );
		$provider = $this->assertPasskeyProviderAvailableFor( $user );
		$first = PasskeyBase64Url::decode( $provider->startNewRegistration()[ 'user' ][ 'id' ] );
		$second = PasskeyBase64Url::decode( $provider->startNewRegistration()[ 'user' ][ 'id' ] );

		$this->assertSame( $first, $second );
		$this->assertSame( $first, $this->persistedPasskeys( $user )[ 'user_key' ] ?? null );
	}

	public function test_registration_after_profile_reset_persists_a_new_handle() :void {
		$user = \get_user_by( 'id', $this->createAdministratorUser() );
		$this->seedLegacyPasskey( $user );
		$this->assertPasskeyProviderActiveFor( $user )->removeFromProfile();

		$this->assertSame( [], $this->persistedPasskeys( $user ) );
		$this->assertEmpty( $this->passkeyRecords( $user ) );

		$this->assertNotSame( PasskeyFixtureLoader::userHandleRaw(), $this->registerPasskey( $user ) );
	}

	public function test_removing_last_passkey_deactivates_profile_and_keeps_handle_for_registration() :void {
		$user = \get_user_by( 'id', $this->createAdministratorUser() );
		$this->seedLegacyPasskey( $user );
		$provider = $this->assertPasskeyProviderActiveFor( $user );

		$this->assertTrue( $provider->deleteSource( PasskeyFixtureLoader::credentialUniqueId() ) );
		$this->assertEmpty( $this->passkeyRecords( $user ) );
		$this->assertFalse( $provider->isProfileActive() );
		$this->assertSame( PasskeyFixtureLoader::userHandleRaw(), $this->persistedPasskeys( $user )[ 'user_key' ] );
		$this->assertSame( PasskeyFixtureLoader::userHandleRaw(), $this->registerPasskey( $user ) );
		$this->assertTrue( $provider->isProfileActive() );
	}

	public function test_removing_an_already_deleted_passkey_refreshes_the_profile() :void {
		$user = \get_user_by( 'id', $this->createAdministratorUser() );
		$id = $this->seedLegacyPasskey( $user );
		$provider = $this->assertPasskeyProviderActiveFor( $user );

		// Simulate another request deleting the row after this request cached it.
		$this->assertTrue( $this->requireController()->db_con->mfa->getQueryDeleter()->deleteById( $id ) );
		$this->assertFalse( $provider->deleteSource( PasskeyFixtureLoader::credentialUniqueId() ) );
		$this->assertFalse( $provider->isProfileActive() );
	}

	public function test_removing_a_passkey_preserves_another_users_matching_record_and_cache() :void {
		$user = \get_user_by( 'id', $this->createAdministratorUser() );
		$other = \get_user_by( 'id', $this->createAdministratorUser() );
		$this->seedLegacyPasskey( $user );
		$this->seedLegacyPasskey( $other );
		$provider = $this->assertPasskeyProviderActiveFor( $user );
		$records = new MfaRecordsHandler();
		$cached = $records->loadFor( $other, Passkey::ProviderSlug() );
		$this->assertCount( 1, $cached );

		$this->assertTrue( $provider->deleteSource( PasskeyFixtureLoader::credentialUniqueId() ) );
		$this->assertEmpty( $this->passkeyRecords( $user ) );
		$this->assertCount( 1, $this->passkeyRecords( $other ) );
		$this->assertSame( $cached, $records->loadFor( $other, Passkey::ProviderSlug() ) );
	}

	public static function secondPasskeyScenarios() :array {
		return [
			'second key retained' => [ false ],
			'second key removed'  => [ true ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'secondPasskeyScenarios' )]
	public function test_adding_a_passkey_preserves_legacy_passkey_and_totp_logins( bool $removeSecondKey ) :void {
		$snapshot = $this->snapshotSelectedOptions( [ 'enable_google_authenticator' ] );
		try {
			$this->requireController()->opts->optSet( 'enable_google_authenticator', 'Y' )->store();
			$user = \get_user_by( 'id', $this->createAdministratorUser() );
			$this->seedLegacyPasskey( $user );
			$secret = 'JBSWY3DPEHPK3PXP';
			TestDataFactory::insertMfaRecord( $user->ID, GoogleAuth::ProviderSlug(), [], [ 'unique_id' => $secret ] );

			$this->assertSame( PasskeyFixtureLoader::userHandleRaw(), $this->registerPasskey( $user ) );
			$this->assertCount( 2, $this->passkeyRecords( $user ) );

			$provider = $this->assertPasskeyProviderActiveFor( $user );
			if ( $removeSecondKey ) {
				$this->assertTrue( $provider->deleteSource( PasskeyFixtureLoader::registrationCredentialUniqueId() ) );
				$this->assertCount( 1, $this->passkeyRecords( $user ) );
				$this->assertSame( PasskeyFixtureLoader::userHandleRaw(), $this->persistedPasskeys( $user )[ 'user_key' ] );
			}
			$this->seedLoginIntent( $user, 'legacy-passkey-login' );
			$options = $provider->startNewAuth();
			$this->assertCount( $removeSecondKey ? 1 : 2, $options[ 'allowCredentials' ] );
			$options[ 'challenge' ] = PasskeyFixtureLoader::authenticationOptions()[ 'challenge' ];
			$this->mergePasskeyMeta( $user, [ 'auth_challenge' => $options ] );
			$submitted = $this->passkeyLoginSubmission( $provider, PasskeyFixtureLoader::authenticationResponse() );
			$validatedSlug = ( new LoginIntentRequestValidate() )->setWpUser( $user )->run( 'legacy-passkey-login', $submitted );
			$this->assertSame( Passkey::ProviderSlug(), $validatedSlug );
			$this->assertSame( [], $this->requireController()->user_metas->for( $user )->login_intents );

			$this->seedLoginIntent( $user, 'totp-login' );
			$submitted = [
				( new GoogleAuth( $user ) )->getLoginIntentFormParameter() => ( new GoogleAuthenticator() )->calculateCode( $secret ),
			];
			$validatedSlug = ( new LoginIntentRequestValidate() )->setWpUser( $user )->run( 'totp-login', $submitted );
			$this->assertSame( GoogleAuth::ProviderSlug(), $validatedSlug );
			$this->assertSame( [], $this->requireController()->user_metas->for( $user )->login_intents );
		}
		finally {
			$this->restoreSelectedOptions( $snapshot );
		}
	}

	public function test_registration_verification_rejects_wrong_challenge() :void {
		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$options = PasskeyFixtureLoader::registrationOptions();
		$options[ 'challenge' ] = $this->randomBase64Url();
		$this->seedPasskeyRegistrationOptions( $user, $options );

		$provider = $this->createPasskeyProvider( $user );
		$result = $provider->verifyRegistrationResponse( PasskeyFixtureLoader::registrationResponse(), 'Desk Key' );

		$this->assertFalse( $result->success );
		$this->assertEmpty(
			$this->requireController()->db_con->mfa->getQuerySelector()->filterByUserID( $user->ID )->queryWithResult()
		);
	}

	public function test_registration_verification_rejects_wrong_origin() :void {
		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$this->seedPasskeyRegistrationOptions( $user );

		$provider = $this->assertPasskeyProviderAvailableFor( $user );
		$result = $provider->verifyRegistrationResponse(
			PasskeyFixtureLoader::registrationResponse( [], [
				'origin' => 'https://evil.example',
			] ),
			'Desk Key'
		);

		$this->assertFalse( $result->success );
		$this->assertEmpty(
			$this->requireController()->db_con->mfa->getQuerySelector()->filterByUserID( $user->ID )->queryWithResult()
		);
	}

	public function test_registration_verification_rejects_malformed_payload() :void {
		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$this->seedPasskeyRegistrationOptions( $user );

		$provider = $this->assertPasskeyProviderAvailableFor( $user );
		$result = $provider->verifyRegistrationResponse( '{"id":"broken"}', 'Desk Key' );

		$this->assertFalse( $result->success );
		$this->assertSame( $provider->getJavascriptVars()[ 'strings' ][ 'failed' ], $result->error_text );
		$this->assertEmpty(
			$this->requireController()->db_con->mfa->getQuerySelector()->filterByUserID( $user->ID )->queryWithResult()
		);
	}

	public function test_authentication_verification_updates_used_at_and_counter() :void {
		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$recordId = $this->seedLegacyPasskey( $user );
		$this->seedPasskeyAuthenticationOptions( $user );

		$provider = $this->assertPasskeyProviderActiveFor( $user );
		$result = $provider->verifyAuthResponse( PasskeyFixtureLoader::authenticationResponse() );

		$this->assertTrue( $result->success );

		$record = $this->requireController()->db_con->mfa->getQuerySelector()->byId( $recordId );
		$this->assertGreaterThan( 0, (int)$record->used_at );
		$this->assertCredentialRecordData(
			$record->data,
			PasskeyFixtureLoader::credentialId(),
			PasskeyFixtureLoader::authenticationExpectedCounter()
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'classLikeTrustPathTypesProvider' )]
	public function test_authentication_verification_normalizes_class_like_trust_path_type( string $trustPathType ) :void {
		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$recordId = $this->seedLegacyPasskey( $user, [
			'trustPath' => [
				'type' => $trustPathType,
			],
		] );
		$this->seedPasskeyAuthenticationOptions( $user );

		$provider = $this->assertPasskeyProviderActiveFor( $user );
		$result = $provider->verifyAuthResponse( PasskeyFixtureLoader::authenticationResponse() );

		$this->assertTrue( $result->success );

		$record = $this->requireController()->db_con->mfa->getQuerySelector()->byId( $recordId );
		$this->assertGreaterThan( 0, (int)$record->used_at );
		$this->assertCredentialRecordData(
			$record->data,
			PasskeyFixtureLoader::credentialId(),
			PasskeyFixtureLoader::authenticationExpectedCounter()
		);
	}

	public function test_authentication_verification_rejects_wrong_origin() :void {
		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$recordId = $this->seedLegacyPasskey( $user );
		$this->seedPasskeyAuthenticationOptions( $user );

		$provider = $this->assertPasskeyProviderActiveFor( $user );
		$result = $provider->verifyAuthResponse(
			PasskeyFixtureLoader::authenticationResponse( [], [
				'origin' => 'https://evil.example',
			] )
		);

		$this->assertFalse( $result->success );

		$record = $this->requireController()->db_con->mfa->getQuerySelector()->byId( $recordId );
		$this->assertSame( 0, (int)$record->used_at );
		$this->assertCredentialCounter( PasskeyFixtureLoader::legacyRecordCounter(), $record->data );
	}

	public function test_authentication_verification_rejects_wrong_challenge() :void {
		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$recordId = $this->seedLegacyPasskey( $user );
		$options = PasskeyFixtureLoader::authenticationOptions();
		$options[ 'challenge' ] = $this->randomBase64Url();
		$this->seedPasskeyAuthenticationOptions( $user, $options );

		$provider = $this->assertPasskeyProviderActiveFor( $user );
		$result = $provider->verifyAuthResponse( PasskeyFixtureLoader::authenticationResponse() );

		$this->assertFalse( $result->success );

		$record = $this->requireController()->db_con->mfa->getQuerySelector()->byId( $recordId );
		$this->assertSame( 0, (int)$record->used_at );
		$this->assertCredentialCounter( PasskeyFixtureLoader::legacyRecordCounter(), $record->data );
	}

	public function test_authentication_verification_rejects_mismatched_user_handle() :void {
		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$recordId = $this->seedLegacyPasskey( $user );
		$this->seedPasskeyAuthenticationOptions( $user );
		$this->mergePasskeyMeta( $user, [
			'user_key' => \bin2hex( \random_bytes( 16 ) ),
		] );

		$provider = $this->assertPasskeyProviderActiveFor( $user );
		$result = $provider->verifyAuthResponse( PasskeyFixtureLoader::authenticationResponse() );

		$this->assertFalse( $result->success );

		$record = $this->requireController()->db_con->mfa->getQuerySelector()->byId( $recordId );
		$this->assertSame( 0, (int)$record->used_at );
		$this->assertCredentialCounter( PasskeyFixtureLoader::legacyRecordCounter(), $record->data );
	}

	public function test_authentication_verification_rejects_unknown_credential() :void {
		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$recordId = $this->seedLegacyPasskey( $user );
		$this->seedPasskeyAuthenticationOptions( $user );

		$provider = $this->assertPasskeyProviderActiveFor( $user );
		$result = $provider->verifyAuthResponse( PasskeyFixtureLoader::authenticationResponse( [
			'id'    => $this->randomBase64Url(),
			'rawId' => $this->randomBase64Url(),
		] ) );

		$this->assertFalse( $result->success );

		$record = $this->requireController()->db_con->mfa->getQuerySelector()->byId( $recordId );
		$this->assertSame( 0, (int)$record->used_at );
		$this->assertCredentialCounter( PasskeyFixtureLoader::legacyRecordCounter(), $record->data );
	}

	public function test_authentication_verification_rejects_malformed_payload() :void {
		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$recordId = $this->seedLegacyPasskey( $user );
		$this->seedPasskeyAuthenticationOptions( $user );

		$provider = $this->assertPasskeyProviderActiveFor( $user );
		$result = $provider->verifyAuthResponse( '{"id":"broken"}' );

		$this->assertFalse( $result->success );

		$record = $this->requireController()->db_con->mfa->getQuerySelector()->byId( $recordId );
		$this->assertSame( 0, (int)$record->used_at );
		$this->assertCredentialCounter( PasskeyFixtureLoader::legacyRecordCounter(), $record->data );
	}

	public static function loginLayoutProvider() :array {
		return [
			'Shield'     => [ MfaController::LOGIN_INTENT_PAGE_FORMAT_SHIELD ],
			'WP replica' => [ MfaController::LOGIN_INTENT_PAGE_FORMAT_WP ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'loginLayoutProvider' )]
	public function test_render_preserves_pending_passkey_challenge_and_login_succeeds( string $format ) :void {
		$this->captureShieldEvents();

		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$this->seedLegacyPasskey( $user );
		$this->seedPasskeyAuthenticationOptions( $user );
		$this->seedLoginIntent( $user, 'fixture-passkey-login' );

		$provider = $this->assertPasskeyProviderActiveFor( $user );
		$field = $provider->renderLoginIntentFormField( $format );
		$this->assertStringContainsString( $provider->getLoginIntentFormParameter(), $field );
		$this->assertSame( PasskeyFixtureLoader::authenticationOptions(), $this->persistedPasskeys( $user )[ 'auth_challenge' ] );

		$submitted = $this->passkeyLoginSubmission( $provider, PasskeyFixtureLoader::authenticationResponse() );

		$validatedSlug = ( new LoginIntentRequestValidate() )
			->setWpUser( $user )
			->run( 'fixture-passkey-login', $submitted );

		$this->assertSame( Passkey::ProviderSlug(), $validatedSlug );
		$this->assertSame( [], $this->requireController()->user_metas->for( $user )->login_intents );
		$this->assertGreaterThan( 0, (int)$this->requireController()->user_metas->for( $user )->record->last_2fa_verified_at );
		$this->assertNotEmpty( $this->getCapturedEventsByKey( '2fa_verify_success' ) );
	}

	public function test_login_intent_validation_accepts_passkey_when_stale_invalid_email_otp_is_also_submitted() :void {
		$this->captureShieldEvents();
		$emailOptionSnapshot = $this->snapshotSelectedOptions( [
			'enable_email_authentication',
			'email_can_send_verified_at',
			'email_any_user_set',
			'two_factor_auth_user_roles',
			'suresend_emails',
		] );

		try {
			$this->requireController()->opts
				->optSet( 'enable_email_authentication', 'Y' )
				->optSet( 'email_can_send_verified_at', \time() )
				->optSet( 'email_any_user_set', 'Y' )
				->optSet( 'two_factor_auth_user_roles', [ 'administrator' ] )
				->optSet( 'suresend_emails', [] )
				->store();

			$userId = $this->createAdministratorUser();
			$user = \get_user_by( 'id', $userId );
			$this->seedLegacyPasskey( $user );
			$this->seedPasskeyAuthenticationOptions( $user );
			$this->seedLoginIntent( $user, 'fixture-email-passkey-login' );

			$hashedNonce = $this->requireController()->comps->mfa
				->findHashedNonce( $user, 'fixture-email-passkey-login' );
			TestDataFactory::insertMfaRecord( $user->ID, Email::ProviderSlug(), [
				'hashed_login_nonce' => $hashedNonce,
			], [
				'unique_id' => \wp_hash_password( 'AA11BB' ),
				'label'     => 'Fixture Email',
			] );

			$emailProvider = new Email( $user );
			$passkeyProvider = $this->assertPasskeyProviderActiveFor( $user );
			$submitted = [
				$emailProvider->getLoginIntentFormParameter()   => 'ZZ99YY',
				$passkeyProvider->getLoginIntentFormParameter() => \base64_encode( PasskeyFixtureLoader::authenticationResponse() ),
			];

			$validatedSlug = ( new LoginIntentRequestValidate() )
				->setWpUser( $user )
				->run( 'fixture-email-passkey-login', $submitted );

			$this->assertSame( Passkey::ProviderSlug(), $validatedSlug );
			$this->assertSame( [], $this->requireController()->user_metas->for( $user )->login_intents );
			$this->assertNotEmpty( $this->getCapturedEventsByKey( '2fa_verify_success' ) );
			$this->assertSame( [], $this->getCapturedEventsByKey( '2fa_verify_fail' ) );
		}
		finally {
			$this->restoreSelectedOptions( $emailOptionSnapshot );
		}
	}

	public function test_login_intent_validation_accepts_passkey_when_authenticator_and_backup_codes_are_active() :void {
		$this->captureShieldEvents();
		$optionSnapshot = $this->snapshotSelectedOptions( [
			'enable_google_authenticator',
			'allow_backupcodes',
		] );

		try {
			$this->requireController()->opts
				 ->optSet( 'enable_google_authenticator', 'Y' )
				 ->optSet( 'allow_backupcodes', 'Y' )
				 ->store();

			$userId = $this->createAdministratorUser();
			$user = \get_user_by( 'id', $userId );
			$this->seedLegacyPasskey( $user );
			$this->seedPasskeyAuthenticationOptions( $user );
			TestDataFactory::insertMfaRecord( $user->ID, GoogleAuth::ProviderSlug(), [], [
				'unique_id' => 'JBSWY3DPEHPK3PXP',
				'label'     => 'Google Auth',
			] );
			TestDataFactory::insertMfaRecord( $user->ID, BackupCodes::ProviderSlug(), [], [
				'unique_id' => \wp_hash_password( 'backup-code' ),
				'label'     => 'Backup Code',
			] );
			$this->seedLoginIntent( $user, 'fixture-passkey-login' );

			$provider = $this->assertPasskeyProviderActiveFor( $user );
			$submitted = $this->passkeyLoginSubmission( $provider, PasskeyFixtureLoader::authenticationResponse() );

			$validatedSlug = ( new LoginIntentRequestValidate() )
				->setWpUser( $user )
				->run( 'fixture-passkey-login', $submitted );

			$this->assertSame( Passkey::ProviderSlug(), $validatedSlug );
			$this->assertSame( [], $this->requireController()->user_metas->for( $user )->login_intents );
			$this->assertNotEmpty( $this->getCapturedEventsByKey( '2fa_verify_success' ) );
			$this->assertSame( [], $this->getCapturedEventsByKey( '2fa_verify_fail' ) );
		}
		finally {
			$this->restoreSelectedOptions( $optionSnapshot );
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'classLikeTrustPathTypesProvider' )]
	public function test_login_intent_validation_succeeds_for_class_like_passkey_record( string $trustPathType ) :void {
		$this->captureShieldEvents();

		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$recordId = $this->seedLegacyPasskey( $user, [
			'trustPath' => [
				'type' => $trustPathType,
			],
		] );
		$this->seedPasskeyAuthenticationOptions( $user );
		$this->seedLoginIntent( $user, 'fixture-passkey-login' );

		$provider = $this->assertPasskeyProviderActiveFor( $user );
		$submitted = $this->passkeyLoginSubmission( $provider, PasskeyFixtureLoader::authenticationResponse() );

		$validatedSlug = ( new LoginIntentRequestValidate() )
			->setWpUser( $user )
			->run( 'fixture-passkey-login', $submitted );

		$record =$this->requireController()->db_con->mfa->getQuerySelector()->byId( $recordId );
		$this->assertSame( Passkey::ProviderSlug(), $validatedSlug );
		$this->assertCredentialTrustPathType( 'empty', $record->data );
		$this->assertSame( [], $this->requireController()->user_metas->for( $user )->login_intents );
		$this->assertGreaterThan( 0, (int)$this->requireController()->user_metas->for( $user )->record->last_2fa_verified_at );
		$this->assertNotEmpty( $this->getCapturedEventsByKey( '2fa_verify_success' ) );
	}

	public function test_login_intent_validation_fails_for_invalid_passkey_payload() :void {
		$this->captureShieldEvents();

		$userId = $this->createAdministratorUser();
		$user = \get_user_by( 'id', $userId );
		$this->seedLegacyPasskey( $user );
		$this->seedPasskeyAuthenticationOptions( $user );
		$this->seedLoginIntent( $user, 'fixture-passkey-login' );

		$provider = $this->assertPasskeyProviderActiveFor( $user );
		$submitted = $this->passkeyLoginSubmission(
			$provider,
			PasskeyFixtureLoader::authenticationResponse( [], [
				'origin' => 'https://evil.example',
			] )
		);

		$this->expectException( OtpVerificationFailedException::class );

		try {
			( new LoginIntentRequestValidate() )
				->setWpUser( $user )
				->run( 'fixture-passkey-login', $submitted );
		}
		finally {
			$this->assertNotEmpty( $this->getCapturedEventsByKey( '2fa_verify_fail' ) );
			$this->assertNotEmpty( $this->requireController()->user_metas->for( $user )->login_intents );
		}
	}

	private function persistedPasskeys( \WP_User $user ) :array {
		return \get_user_meta( $user->ID, $this->requireController()->prefix().'-meta', true )[ 'passkeys' ] ?? [];
	}

	private function passkeyRecords( \WP_User $user ) :array {
		return $this->requireController()->db_con->mfa->getQuerySelector()
			->filterByUserID( $user->ID )
			->filterBySlug( Passkey::ProviderSlug() )
			->queryWithResult();
	}

	private function registerPasskey( \WP_User $user ) :string {
		$provider = $this->assertPasskeyProviderAvailableFor( $user );
		$options = $provider->startNewRegistration();
		$handle = PasskeyBase64Url::decode( $options[ 'user' ][ 'id' ] );
		$this->assertNotEmpty( $handle );
		$stored = $this->persistedPasskeys( $user );
		$this->assertSame( $handle, $stored[ 'user_key' ] ?? null );
		$this->assertSame( $options, $stored[ 'reg_start' ] );

		// Replay only the fixture challenge so verification uses the generated user and handle.
		$options[ 'challenge' ] = PasskeyFixtureLoader::registrationOptions()[ 'challenge' ];
		$this->mergePasskeyMeta( $user, [ 'reg_start' => $options ] );
		$result = $provider->verifyRegistrationResponse( PasskeyFixtureLoader::registrationResponse(), 'Desk Key' );
		$this->assertTrue( $result->success );
		$this->assertSame( $handle, $this->persistedPasskeys( $user )[ 'user_key' ] ?? null );

		$records = $this->requireController()->db_con->mfa->getQuerySelector()
			->filterByUserID( $user->ID )
			->filterByUniqueID( PasskeyFixtureLoader::registrationCredentialUniqueId() )
			->queryWithResult();
		$this->assertCount( 1, $records );
		$this->assertSame( $handle, PasskeyBase64Url::decode( $records[ 0 ]->data[ 'userHandle' ] ) );
		return $handle;
	}

	private function randomBase64Url( int $length = 32 ) :string {
		return PasskeyBase64Url::encode( \random_bytes( $length ) );
	}

	private function assertCredentialRecordData( array $credentialData, string $credentialId, int $counter ) :void {
		$this->assertArrayHasKey( 'publicKeyCredentialId', $credentialData );
		$this->assertSame( $credentialId, $credentialData[ 'publicKeyCredentialId' ] );
		$this->assertCredentialCounter( $counter, $credentialData );
		$this->assertCredentialTrustPathType( 'empty', $credentialData );
	}

	private function assertCredentialCounter( int $expectedCounter, array $credentialData ) :void {
		$this->assertArrayHasKey( 'counter', $credentialData );
		$this->assertIsInt( $credentialData[ 'counter' ] );
		$this->assertSame( $expectedCounter, $credentialData[ 'counter' ] );
	}

	private function assertCredentialTrustPathType( string $expectedType, array $credentialData ) :void {
		$this->assertArrayHasKey( 'trustPath', $credentialData );
		$this->assertIsArray( $credentialData[ 'trustPath' ] );
		$this->assertArrayHasKey( 'type', $credentialData[ 'trustPath' ] );
		$this->assertSame( $expectedType, $credentialData[ 'trustPath' ][ 'type' ] );
	}

	/**
	 * @return array<string, array{0:string}>
	 */
	public static function classLikeTrustPathTypesProvider() :array {
		return [
			'legacy unprefixed class'       => [ 'Webauthn\\TrustPath\\EmptyTrustPath' ],
			'legacy prefixed class'         => [ 'AptowebDeps\\Webauthn\\TrustPath\\EmptyTrustPath' ],
			'renamed implementation class'  => [ 'RenamedVendor\\PasskeyRuntime\\Storage\\CurrentTrustPath' ],
		];
	}
}
