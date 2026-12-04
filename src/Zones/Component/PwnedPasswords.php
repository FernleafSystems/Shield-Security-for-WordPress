<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class PwnedPasswords extends Base {

	public function title() :string {
		return __( 'Block Pwned Passwords', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Prevent use of Pwned Passwords.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Refuse passwords known to have leaked', 'wp-simple-firewall' ),
			'why'    => __( 'Passwords that have appeared in data breaches are the first ones attackers try. With this on, people can\'t choose a password that\'s known to have leaked.', 'wp-simple-firewall' ),
		];
	}

	protected function configItem() :string {
		return 'pass_prevent_pwned';
	}

	/**
	 * @inheritDoc
	 */
	protected function status() :array {
		$opts = self::con()->opts;

		$status = parent::status();

		$pwnedOn = $opts->optIs( 'pass_prevent_pwned', 'Y' );
		$policiesOn = self::con()->comps->opts_lookup->isPassPoliciesEnabled();

		if ( $pwnedOn && $policiesOn ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
		}
		else {
			// With policies off this only names them as the cause: raising it is said once, by the Password Policies
			// component. With them on, this setting being off or weak is Important.
			$status[ 'level' ] = $policiesOn ? EnumEnabledStatus::OKAY : EnumEnabledStatus::OFF;
			if ( $policiesOn ) {
				$exp = __( 'Users are allowed to re-use compromised passwords.', 'wp-simple-firewall' );
			}
			elseif ( $pwnedOn ) {
				$exp = __( 'Users may re-use compromised passwords because password policies are turned off.', 'wp-simple-firewall' );
			}
			else {
				$exp = __( 'Users may re-use compromised passwords because password policies and pwned password blocking are both turned off.', 'wp-simple-firewall' );
			}
			$status[ 'exp' ][] = $this->explanationFixedBy( $exp, 'pass_prevent_pwned' );
		}

		return $status;
	}
}
