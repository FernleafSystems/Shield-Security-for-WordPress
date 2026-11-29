<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class PasswordPolicies extends Base {

	public function title() :string {
		return __( 'Password Policies', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Restrict password parameters to ensure higher user account security.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Turn on password policies', 'wp-simple-firewall' ),
			'why'    => sprintf(
				/* translators: %s: plugin name */
				__( "Weak and leaked passwords are one of the most common ways into a WordPress account. With password policies on, %s checks the passwords people choose against the rules beneath the switch, such as refusing ones known to have leaked.", 'wp-simple-firewall' ),
				self::con()->labels->Name
			),
		];
	}

	protected function configItem() :string {
		return 'enable_password_policies';
	}

	protected function status() :array {
		$status = parent::status();
		if ( self::con()->comps->opts_lookup->isPassPoliciesEnabled() ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
			$status[ 'exp' ][] = __( 'Password policies are enabled to help promote good password hygiene.', 'wp-simple-firewall' );
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = $this->explanationFixedBy( __( "Password policies aren't enabled which may lead to poor password hygiene.", 'wp-simple-firewall' ), 'enable_password_policies' );
		}
		return $status;
	}
}
