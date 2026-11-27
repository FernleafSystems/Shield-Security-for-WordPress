<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Provider;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\BackupCodeUsed;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\{
	MfaBackupCodeAdd,
	MfaBackupCodeDelete
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Email\EmailVO;
use FernleafSystems\Wordpress\Services\Services;

class BackupCodes extends AbstractShieldProviderMfaDB {

	protected const SLUG = 'backupcode';

	public static function ProviderEnabled() :bool {
		return parent::ProviderEnabled() && self::con()->opts->optIs( 'allow_backupcodes', 'Y' );
	}

	public function isProviderStandalone() :bool {
		return false;
	}

	public static function ProviderName() :string {
		return __( 'Backup Codes', 'wp-simple-firewall' );
	}

	public function getJavascriptVars() :array {
		return Services::DataManipulation()->mergeArraysRecursive(
			parent::getJavascriptVars(),
			[
				'ajax' => [
					'profile_backup_codes_gen' => ActionData::Build( MfaBackupCodeAdd::class ),
					'profile_backup_codes_del' => ActionData::Build( MfaBackupCodeDelete::class ),
				],
			]
		);
	}

	protected function getUserProfileFormRenderData() :array {
		$record = \current( $this->loadMfaRecords() );
		return Services::DataManipulation()->mergeArraysRecursive(
			parent::getUserProfileFormRenderData(),
			[
				'flags'   => [
					'has_other_method' => $this->hasOtherMethod(),
				],
				'strings' => [
					'title'       => __( 'Backup Login Code', 'wp-simple-firewall' ),
					/* translators: %s: date */
					'created_on'  => sprintf( __( 'Created on %s.', 'wp-simple-firewall' ),
						empty( $record ) ? '' : Services::WpGeneral()->getTimeStringForDisplay( $record->created_at, false ) ),
					'button_gen'  => __( 'Generate backup code', 'wp-simple-firewall' ),
					'desc_code'   => __( "A one-time code to log in with if you can't use your other methods.", 'wp-simple-firewall' ),
					'needs_other' => __( 'Available once another method is set up.', 'wp-simple-firewall' ),
					'your_code'   => __( 'Your backup code is:', 'wp-simple-firewall' ),
					'save_it'     => __( "Save it somewhere safe. You won't be able to see it again.", 'wp-simple-firewall' ),
				],
			]
		);
	}

	/**
	 * A backup code counts for nothing on its own, so it's offered only beside a method that does.
	 */
	private function hasOtherMethod() :bool {
		return !empty( \array_filter(
			self::con()->comps->mfa->getProvidersActiveForUser( $this->getUser() ),
			fn( $provider ) :bool => $provider->isProviderStandalone()
		) );
	}

	public function getFormField() :array {
		return [
			'slug'        => static::ProviderSlug(),
			'name'        => $this->getLoginIntentFormParameter(),
			'type'        => 'text',
			'value'       => '',
			'placeholder' => __( 'Supply Backup Code', 'wp-simple-firewall' ),
			'text'        => __( 'Backup Code', 'wp-simple-firewall' ),
			'help_link'   => '',
			'description' => __( "When you can't access your 2FA codes.", 'wp-simple-firewall' ),
		];
	}

	public function postSuccessActions() :void {
		parent::postSuccessActions();
		$this->sendBackupCodeUsedEmail();
	}

	protected function processOtp( string $otp ) :bool {
		$valid = false;
		$otpCandidates = $this->getNormalizedOtpCandidates( $otp );

		foreach ( $this->loadMfaRecords() as $loadMfaRecord ) {
			foreach ( $otpCandidates as $otpCandidate ) {
				if ( wp_check_password( $otpCandidate, $loadMfaRecord->unique_id ) ) {
					$valid = true;
					self::con()->db_con->mfa->getQueryDeleter()->deleteRecord( $loadMfaRecord );
					break 2;
				}
			}
		}
		return $valid;
	}

	protected function genNewSecret() :string {
		return wp_generate_password( 25, false );
	}

	public function isProviderEnabled() :bool {
		return static::ProviderEnabled();
	}

	public function resetSecret() :string {
		$this->removeFromProfile();
		$temp = $this->genNewSecret();
		$this->createNewSecretRecord( wp_hash_password( $temp ), 'Backup Code' );
		return $temp;
	}

	private function sendBackupCodeUsedEmail() {
		$user = $this->getUser();
		self::con()->email_con->sendVO(
			EmailVO::Factory(
				$user->user_email,
				/* translators: %s: short description of the event that happened */
				sprintf( __( "Notice: %s", 'wp-simple-firewall' ), __( "Backup Login Code Just Used", 'wp-simple-firewall' ) ),
				self::con()->action_router->render( BackupCodeUsed::class, [
					'home_url' => Services::WpGeneral()->getHomeUrl(),
					'username' => $user->user_login,
					'ip'       => self::con()->this_req->ip,
				] )
			)
		);
	}

	/**
	 * @return string[]
	 */
	private function getNormalizedOtpCandidates( string $otp ) :array {
		$normalized = (string)\preg_replace( '#[\s-]+#', '', $otp );
		$candidates = [ $normalized ];

		if ( \preg_match( '#^[a-f0-9]+$#i', $normalized ) === 1 ) {
			$candidates[] = \strtolower( $normalized );
		}

		return \array_values( \array_unique( \array_filter(
			$candidates,
			static fn( string $candidate ) => $candidate !== ''
		) ) );
	}
}
