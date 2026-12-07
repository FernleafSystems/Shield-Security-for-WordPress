<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\CentralController;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Linking the site to a Shield Central account: whether it's linked now, and the one-use code that Central asks
 * for to link it.
 */
class PageToolCentral extends PageModeLandingBase {

	public const SLUG = 'admin_plugin_page_tools_central';
	public const TEMPLATE = '/wpadmin/plugin_pages/inner/tool_central.twig';

	protected function getRenderData() :array {
		$central = self::con()->comps->central;
		$linkedAt = $central->linkedAt();

		return \array_replace_recursive( parent::getRenderData(), [
			'strings' => [
				'lede'             => __( 'Shield Central is where you manage all your sites in one place. Link this site to your account with a one-use code.', 'wp-simple-firewall' ),
				'unlinked_title'   => __( "This site isn't linked", 'wp-simple-firewall' ),
				'unlinked_desc'    => __( 'Get a code below, then enter it in Shield Central.', 'wp-simple-firewall' ),
				'unlinked_pill'    => __( 'Not linked', 'wp-simple-firewall' ),
				'linked_title'     => __( 'This site is linked to Shield Central', 'wp-simple-firewall' ),
				/* translators: %s: how long ago, such as "3 days ago" */
				'linked_desc'      => __( 'Linked %s. If Shield Central asks you to reconnect this site, get a new code below.', 'wp-simple-firewall' ),
				'linked_pill'      => __( 'Linked', 'wp-simple-firewall' ),
				'off_title'        => __( "Linking isn't available on this site", 'wp-simple-firewall' ),
				'off_desc'         => __( 'Shield Central is switched off here.', 'wp-simple-firewall' ),
				'off_pill'         => __( 'Off', 'wp-simple-firewall' ),
				'code_heading'     => __( 'Link this site', 'wp-simple-firewall' ),
				'step_code_title'  => __( 'Get a linking code', 'wp-simple-firewall' ),
				/* translators: %s: a number of minutes */
				'step_code_desc'   => __( 'It works once, and for %s minutes.', 'wp-simple-firewall' ),
				'step_enter_title' => __( 'Enter it in Shield Central', 'wp-simple-firewall' ),
				/* translators: %s: this site's address */
				'step_enter_desc'  => __( 'Under Sites, choose Connect Site, then enter %s as the site URL, and the code.', 'wp-simple-firewall' ),
				'button_code'      => __( 'Get a linking code', 'wp-simple-firewall' ),
				'button_new_code'  => __( 'Get a new code', 'wp-simple-firewall' ),
				'code_label'       => __( 'Your linking code', 'wp-simple-firewall' ),
				'button_copy'      => __( 'Copy', 'wp-simple-firewall' ),
				'copied'           => __( 'Copied', 'wp-simple-firewall' ),
				/* translators: %s: a time of day, such as 14:35 */
				'code_expires'     => __( 'Use it before %s. After that, get a new one.', 'wp-simple-firewall' ),
				'code_failed'      => __( "The code couldn't be made. Reload the page and try again.", 'wp-simple-firewall' ),
			],
			'flags'   => [
				'state' => $central->isEnabled() ? ( $linkedAt > 0 ? 'linked' : 'unlinked' ) : 'off',
			],
			'vars'    => [
				'site_address' => \untrailingslashit( \home_url() ),
				'linked_since' => $linkedAt > 0 ? Services::Request()->carbon()->setTimestamp( $linkedAt )->diffForHumans() : '',
				'code_minutes' => (int)( CentralController::PAIRING_TOKEN_TTL/60 ),
			],
		] );
	}

	protected function getLandingTitle() :string {
		return __( 'Shield Central', 'wp-simple-firewall' );
	}

	protected function getLandingSubtitle() :string {
		return __( 'Link this site to your Shield Central account.', 'wp-simple-firewall' );
	}

	protected function getLandingIcon() :string {
		return 'link-45deg';
	}

	protected function getLandingMode() :string {
		return PluginNavs::MODE_CONFIGURE;
	}

	protected function hasOperatorModeParent() :bool {
		return true;
	}
}
