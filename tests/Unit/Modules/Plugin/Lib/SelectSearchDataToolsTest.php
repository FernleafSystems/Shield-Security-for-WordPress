<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\Plugin\Lib;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\StaticToolDefinitions;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SelectSearchData;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginControllerInstaller;

class SelectSearchDataToolsTest extends BaseUnitTest {

	private object $pluginUrls;

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->alias(
			fn( string $text ) :string => $text
		);
		$this->pluginUrls = $this->installControllerStubs();
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_every_searchable_page_links_to_its_own_page() :void {
		$destinations = [];
		foreach ( ( new SelectSearchData() )->pageDestinations() as $destination ) {
			$destinations[ $destination[ 'id' ] ] = $destination;
		}

		$definitions = StaticToolDefinitions::forSearch();
		$this->assertSame(
			\array_map( fn( array $definition ) :string => 'page:'.$definition[ 'id' ], $definitions ),
			\array_keys( $destinations )
		);
		foreach ( $definitions as $definition ) {
			$destination = $destinations[ 'page:'.$definition[ 'id' ] ];
			$this->assertSame( 'page', $destination[ 'kind' ] );
			$this->assertNull( $destination[ 'configure' ] );
			// The setup guide opens over the dashboard; every other page is its own.
			$this->assertSame(
				$definition[ 'id' ] === 'tool_guidedsetup'
					? $this->pluginUrls->setupGuide()
					: $this->pluginUrls->adminTopNav( $definition[ 'nav' ], $definition[ 'subnav' ] ),
				$destination[ 'link' ][ 'href' ]
			);
			$this->assertFalse( $destination[ 'link' ][ 'is_external' ] );
		}
	}

	public function test_configure_search_finds_only_the_pages_listed_under_configure() :void {
		$ids = \array_column( ( new SelectSearchData() )->pageDestinations( PluginNavs::MODE_CONFIGURE ), 'id' );

		foreach ( [ 'page:tool_loginhide', 'page:tool_whitelabel', 'page:tool_lockdown', 'page:tool_rules_manage', 'page:tool_importexport' ] as $id ) {
			$this->assertContains( $id, $ids );
		}
		foreach ( [ 'page:tool_activity_log', 'page:tool_ip_manager', 'page:tool_scan_run' ] as $id ) {
			$this->assertNotContains( $id, $ids );
		}
	}

	private function installControllerStubs() :object {
		/** @var Controller $controller */
		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		$controller->labels = (object)[
			'Name' => 'Shield Security',
		];
		$pluginUrls = new class {
			public function adminTopNav( string $nav, string $subnav = '' ) :string {
				return '/admin/'.$nav.'/'.$subnav;
			}

			public function setupGuide() :string {
				return '/admin/zones/overview?setup_guide=open';
			}
		};
		$controller->plugin_urls = $pluginUrls;
		PluginControllerInstaller::install( $controller );
		return $pluginUrls;
	}
}
