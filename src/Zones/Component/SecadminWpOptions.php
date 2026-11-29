<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class SecadminWpOptions extends Base {

	public function title() :string {
		return __( 'WordPress Core Options Protection', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Prevent tampering and accidental changes to the core WordPress configuration.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Protect key WordPress settings with the Security Admin PIN', 'wp-simple-firewall' ),
			'why'    => __( 'Settings such as the site title, permalinks and the role new users are given shape the whole site. With this on, changing them needs the Security Admin PIN.', 'wp-simple-firewall' ),
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function status() :array {
		$status = parent::status();

		// Without a PIN there's no Security Admin to restrict them to, and the PIN's own topic says so.
		if ( !self::con()->comps->sec_admin->isEnabledSecAdmin() ) {
			$status[ 'level' ] = EnumEnabledStatus::OFF;
			$status[ 'exp' ][] = $this->explanationFixedBy( __( "A PIN needs to be set to enable the Security Admin.", 'wp-simple-firewall' ), 'admin_access_key' );
		}
		elseif ( self::con()->opts->optIs( 'admin_access_restrict_options', 'Y' ) ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = __( 'Turn on the option to restrict access to critical WordPress settings.', 'wp-simple-firewall' );
		}

		return $status;
	}
}
