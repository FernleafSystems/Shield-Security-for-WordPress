<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;

class BeaconContact extends BaseAction {

	// Administrators may need support to recover a forgotten PIN. Only send what they enter.
	use Traits\SecurityAdminNotRequired;

	public const SLUG = 'beacon_contact';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$con = self::con();
		$this->response()->setPayloadSuccess( false );
		if ( !\defined( 'SHIELD_BEACON_DOCS_ORIGIN' ) || !$con->isPremiumActive() || $con->labels->is_whitelabelled ) {
			return;
		}

		$form = $this->formFields();
		$email = $form->string( 'email' );
		$subject = $form->string( 'subject' );
		$message = $form->string( 'message' );
		if ( \strlen( $email ) > 254 || !is_email( $email )
			 || \preg_match( '/[\x00-\x1F\x7F]/', $email.$subject )
			 || \trim( $subject ) === '' || \trim( $message ) === '' || \str_contains( $message, "\0" ) ) {
			return;
		}

		$accepted = wp_mail( 'support@getshieldsecurity.com', $subject, $message, [
			'Reply-To: '.$email,
			'Content-Type: text/plain; charset=UTF-8',
		] );
		$this->response()->setPayloadSuccess( $accepted === true );
	}
}
