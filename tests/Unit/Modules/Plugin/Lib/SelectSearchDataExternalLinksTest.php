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
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\ExternalLinks;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SelectSearchData;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginControllerInstaller;

class SelectSearchDataExternalLinksTest extends BaseUnitTest {

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->alias(
			fn( string $text ) :string => $text
		);
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_external_links_use_the_shared_catalogue_and_open_elsewhere() :void {
		$this->installControllerStubs();

		$destinations = [];
		foreach ( ( new SelectSearchData() )->linkDestinations() as $destination ) {
			$destinations[ $destination[ 'id' ] ] = $destination;
		}

		$this->assertArrayHasKey( 'link:external_helpdesk', $destinations );
		$this->assertSame(
			( new ExternalLinks() )->url( ExternalLinks::HELPDESK ),
			$destinations[ 'link:external_helpdesk' ][ 'link' ][ 'href' ]
		);
		foreach ( $destinations as $destination ) {
			$this->assertSame( 'link', $destination[ 'kind' ] );
			$this->assertTrue( $destination[ 'link' ][ 'is_external' ] );
		}
	}

	private function installControllerStubs() :void {
		/** @var Controller $controller */
		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		$controller->labels = (object)[
			'url_helpdesk' => 'https://help.example.com',
			'Name'         => 'Shield Security',
		];
		PluginControllerInstaller::install( $controller );
	}
}
