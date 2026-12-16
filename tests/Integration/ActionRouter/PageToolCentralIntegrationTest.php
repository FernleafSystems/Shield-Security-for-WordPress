<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\PageToolCentral;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcutMenu;
use FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support\ConnectionStore;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter\Support\PluginAdminRouteRenderAssertions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class PageToolCentralIntegrationTest extends ShieldIntegrationTestCase {

	use PluginAdminRouteRenderAssertions;

	public function set_up() {
		parent::set_up();
		\delete_option( ConnectionStore::OPTION_KEY );
		$this->loginAsSecurityAdmin();
	}

	public function tear_down() {
		\delete_option( ConnectionStore::OPTION_KEY );
		\remove_filter( 'shield/central/enabled', '__return_true' );
		parent::tear_down();
	}

	public function test_central_shortcut_is_available_only_where_linking_is_enabled() :void {
		$menu = new SidebarShortcutMenu();
		$this->assertArrayNotHasKey( 'tools:central', $menu->destinations() );

		\add_filter( 'shield/central/enabled', '__return_true' );
		$this->assertArrayHasKey( 'tools:central', $menu->destinations() );
	}

	public function test_no_code_is_offered_where_linking_is_off() :void {
		[ $state, $html ] = $this->renderPage();

		$this->assertSame( 'off', $state );
		$this->assertStringNotContainsString( 'data-central-code-button', $html );
	}

	public function test_an_unlinked_site_is_offered_a_code_and_told_its_own_address() :void {
		\add_filter( 'shield/central/enabled', '__return_true' );

		[ $state, $html ] = $this->renderPage();

		$this->assertSame( 'unlinked', $state );
		$this->assertStringContainsString( 'data-central-code-button', $html );
		$this->assertStringContainsString( '<code>'.\untrailingslashit( \home_url() ).'</code>', $html );
	}

	public function test_a_linked_site_says_so_and_can_still_get_a_code_to_reconnect() :void {
		\add_filter( 'shield/central/enabled', '__return_true' );
		( new ConnectionStore() )->create( 'site-uuid' );

		[ $state, $html ] = $this->renderPage();

		$this->assertSame( 'linked', $state );
		$this->assertStringContainsString( 'shield-tool-status is-good', $html );
		$this->assertStringContainsString( 'data-central-code-button', $html );
	}

	/**
	 * @return array{string, string}
	 */
	private function renderPage() :array {
		$payload = $this->processActionPayloadWithAdminBypass( PageToolCentral::SLUG );
		return [
			(string)( $payload[ 'render_data' ][ 'flags' ][ 'state' ] ?? '' ),
			$this->assertRouteRenderOutputHealthy( $payload, PageToolCentral::class ),
		];
	}
}
