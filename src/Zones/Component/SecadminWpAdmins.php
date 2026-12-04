<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class SecadminWpAdmins extends Base {

	public function title() :string {
		return __( 'Administrator Accounts Protection', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Prevent creation, deletion, or demotion of WordPress administrator accounts.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Protect administrator accounts with the Security Admin PIN', 'wp-simple-firewall' ),
			'why'    => __( 'Someone in one administrator account could create, remove or demote other administrators. With this on, those changes need the Security Admin PIN.', 'wp-simple-firewall' ),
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
		elseif ( self::con()->opts->optIs( 'admin_access_restrict_admin_users', 'Y' ) ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = $this->explanationFixedBy( __( "Turn on the option to restrict access to WordPress admin accounts.", 'wp-simple-firewall' ), 'admin_access_restrict_admin_users' );
		}

		return $status;
	}
}
