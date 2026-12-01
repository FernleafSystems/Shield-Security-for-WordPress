<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Merlin\Steps;

use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Response;

/**
 * Refuses passwords known to have leaked in data breaches. It turns on password policies with only this check: the
 * other policies are off until they're chosen in Configure.
 */
class LeakedPasswords extends Base {

	public const SLUG = 'leaked_passwords';

	public function getName() :string {
		return __( 'Leaked Passwords', 'wp-simple-firewall' );
	}

	public function skipStep() :bool {
		return self::con()->comps->opts_lookup->isPassPreventPwned();
	}

	public function processStepFormSubmit( array $form ) :Response {
		self::con()->opts
			->optSet( 'enable_password_policies', 'Y' )
			->optSet( 'pass_prevent_pwned', 'Y' )
			->store();

		$resp = parent::processStepFormSubmit( $form );
		$resp->success = true;
		$resp->message = __( 'Leaked passwords are now refused', 'wp-simple-firewall' );
		return $resp;
	}

	protected function getStepRenderData() :array {
		return [
			'strings' => [
				'step_title'    => __( 'Refuse Passwords That Have Leaked', 'wp-simple-firewall' ),
				'text_1'        => __( 'Passwords that have appeared in data breaches are the first ones attackers try. Shield checks each new password against a list of leaked passwords and refuses any that are on it.', 'wp-simple-firewall' ),
				'text_2'        => __( 'Only a short, anonymous fragment of the password is sent for the check. The password itself never leaves your site.', 'wp-simple-firewall' ),
				'submit_button' => __( 'Refuse leaked passwords', 'wp-simple-firewall' ),
			],
		];
	}
}
