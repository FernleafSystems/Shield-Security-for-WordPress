<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\NavMenuBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter\Support\PluginAdminRouteRenderAssertions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * Wherever a mode is named (its breadcrumb, a parent breadcrumb, a dashboard card), it shows the icon its sidebar
 * item shows.
 */
class ModeIconsIntegrationTest extends ShieldIntegrationTestCase {

	use PluginAdminRouteRenderAssertions;

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'scans' );
		$this->requireDb( 'scan_results' );
		$this->requireDb( 'scan_result_items' );
		$this->requireDb( 'scan_result_item_meta' );
		$this->requireDb( 'events' );
		$this->loginAsSecurityAdmin();
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'modeLandings' )]
	public function test_a_mode_breadcrumb_shows_its_sidebar_icon( string $renderer, string $mode ) :void {
		$shell = $this->processActionPayloadWithAdminBypass( $renderer::SLUG )[ 'render_data' ][ 'vars' ][ 'mode_shell' ];

		$this->assertSame( $this->sidebarIconClass( $mode ), $shell[ 'root_step' ][ 'icon_class' ] );
		$this->assertSame( '', $shell[ 'parent_icon_class' ] );
	}

	public static function modeLandings() :array {
		return [
			'actions queue' => [ PluginAdminPages\PageActionsQueueLanding::class, PluginNavs::MODE_ACTIONS ],
			'investigate'   => [ PluginAdminPages\PageInvestigateLanding::class, PluginNavs::MODE_INVESTIGATE ],
			'configure'     => [ PluginAdminPages\PageConfigureLanding::class, PluginNavs::MODE_CONFIGURE ],
			'reports'       => [ PluginAdminPages\PageReportsLanding::class, PluginNavs::MODE_REPORTS ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'pagesWithinAMode' )]
	public function test_a_parent_mode_breadcrumb_shows_its_sidebar_icon( string $renderer, string $mode ) :void {
		$shell = $this->processActionPayloadWithAdminBypass( $renderer::SLUG )[ 'render_data' ][ 'vars' ][ 'mode_shell' ];

		$this->assertSame( $this->sidebarIconClass( $mode ), $shell[ 'parent_icon_class' ] );
	}

	public static function pagesWithinAMode() :array {
		return [
			'scan runner, within the actions queue' => [ PluginAdminPages\PageScansRun::class, PluginNavs::MODE_ACTIONS ],
			'debug, within configure'               => [ PluginAdminPages\PageDebug::class, PluginNavs::MODE_CONFIGURE ],
		];
	}

	public function test_dashboard_mode_cards_show_their_sidebar_icons() :void {
		$cards = $this->processActionPayloadWithAdminBypass( PluginAdminPages\PageOperatorModeLanding::SLUG )
			[ 'render_data' ][ 'vars' ][ 'destination_cards' ];

		$this->assertNotEmpty( $cards );
		foreach ( $cards as $card ) {
			$this->assertSame( $this->sidebarIconClass( $card[ 'mode' ] ), $card[ 'icon_class' ], $card[ 'mode' ] );
		}
	}

	private function sidebarIconClass( string $mode ) :string {
		foreach ( ( new NavMenuBuilder() )->build()[ 'navigation_links' ] as $item ) {
			if ( ( $item[ 'mode' ] ?? '' ) === $mode ) {
				return $item[ 'img' ];
			}
		}
		$this->fail( 'The sidebar has no item for mode '.$mode );
	}
}
