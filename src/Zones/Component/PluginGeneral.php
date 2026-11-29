<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;
use FernleafSystems\Wordpress\Services\Services;

class PluginGeneral extends Base {

	public function title() :string {
		return __( 'General Plugin Configuration', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Configure non-security related options of the plugin.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Check the source of visitor IP addresses', 'wp-simple-firewall' ),
			'why'    => sprintf(
				/* translators: %s: plugin name */
				__( '%s uses each visitor\'s IP address to block attackers. With the current source, a visitor may be able to fake their address, so a block could miss them or catch someone else.', 'wp-simple-firewall' ),
				self::con()->labels->Name
			),
		];
	}

	protected function status() :array {
		$status = parent::status();
		$source = Services::Request()->getIpDetector()->getPublicRequestSource();

		$status[ 'level' ] = EnumEnabledStatus::GOOD;
		// No source means no visitor to read one from, such as a scheduled run: nothing to judge.
		if ( $source !== '' && !\in_array( $source, [ 'REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP' ], true ) ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = $this->explanationFixedBy(
				/* translators: %s: name of the server setting the visitor IP address is read from */
				sprintf( __( "Visitor IP addresses may be spoofed because the current source is %s.", 'wp-simple-firewall' ), $source ),
				'visitor_address_source'
			);
		}
		if ( empty( $status[ 'exp' ] ) ) {
			$status[ 'exp' ][] = __( 'Plugin-level operational settings are configured appropriately.', 'wp-simple-firewall' );
		}
		return $status;
	}
}
