<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\PluginNotices;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginDeleteForceOff;

class ForceOff extends Base {

	public function check() :?array {
		$con = self::con();
		return $con->this_req->is_force_off ?
			[
				'id'        => 'force_off_active',
				'type'      => 'danger',
				'text'      => [
					sprintf(
						'%s %s',
						sprintf(
							'%s: %s',
							esc_html__( 'Warning', 'wp-simple-firewall' ),
							sprintf(
								/* translators: %s: plugin name */
								esc_html__( '%s is not currently protecting your site.', 'wp-simple-firewall' ),
								$con->labels->Name
							)
						),
						sprintf( '<button type="button" data-notice_action="%s" class="shield_admin_notice_action shield-button-link">%s</button>',
							PluginDeleteForceOff::SLUG,
							esc_html__( "Delete 'forceoff' File", 'wp-simple-firewall' )
						)
					)
				],
				'locations' => [
					'shield_admin_top_page',
					'wp_admin',
				]
			]
			: null;
	}
}
