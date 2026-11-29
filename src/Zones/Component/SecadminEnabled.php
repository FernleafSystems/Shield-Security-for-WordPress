<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class SecadminEnabled extends Base {

	public function title() :string {
		return __( 'Security Admin Protection', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		/* translators: %s: plugin name */
		return sprintf( __( 'The Security Admin system protects WordPress and the %s plugin against tampering.', 'wp-simple-firewall' ), self::con()->labels->Name );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Set a Security Admin PIN', 'wp-simple-firewall' ),
			'why'    => sprintf(
				/* translators: %1$s: plugin name */
				__( 'Anyone who gets into an administrator account could turn %1$s off or change how it protects this site. Once a PIN is set, %1$s asks for it before any of its settings can be changed.', 'wp-simple-firewall' ),
				self::con()->labels->Name
			),
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function status() :array {
		$status = parent::status();

		if ( self::con()->comps->sec_admin->isEnabledSecAdmin() ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::BAD;
			$status[ 'exp' ][] = $this->explanationFixedBy( __( "A PIN needs to be set to enable the Security Admin.", 'wp-simple-firewall' ), 'admin_access_key' );
		}

		return $status;
	}
}
