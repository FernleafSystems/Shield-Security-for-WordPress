<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\I18n;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\I18n\LoadTextDomain;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	UnitTestControllerFactory
};

class LoadTextDomainTest extends BaseUnitTest {

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function testRunRegistersLoadTextdomainFilter() :void {
		Functions\expect( 'add_filter' )
				 ->once()
				 ->withArgs(
					 function ( $tag, $callback, $priority, $acceptedArgs ) {
						 return $tag === 'load_textdomain_mofile'
								&& \is_array( $callback )
								&& isset( $callback[ 1 ] )
								&& $callback[ 1 ] === 'onLoadTextdomainMofile'
								&& $priority === 100
								&& $acceptedArgs === 2;
					 }
				 )
				 ->andReturn( true );

		( new LoadTextDomain() )->run();
		$this->assertTrue( true );
	}

	/**
	 * Deleting the plugin removes its scheduled jobs, so a download queued at the end of that request would be
	 * scheduled again.
	 */
	public function test_no_download_is_queued_while_the_plugin_is_deleted() :void {
		$downloads = new class {
			public array $queued = [];

			public function getLocaleMoFilePath( string $locale ) :?string {
				return null;
			}

			public function enqueueLocaleForDownload( string $locale ) :void {
				$this->queued[] = $locale;
			}
		};
		$controller = UnitTestControllerFactory::install( null, null, (object)[
			'comps' => (object)[
				'translation_downloads' => $downloads,
			],
		] );
		$loader = new LoadTextDomain();
		$locales = new \ReflectionProperty( LoadTextDomain::class, 'localesToQueue' );
		$locales->setAccessible( true );

		$locales->setValue( $loader, [ 'de_DE' ] );
		$controller->plugin_deleting = true;
		$loader->queueLocalesForDownload();
		$this->assertSame( [], $downloads->queued );

		$controller->plugin_deleting = false;
		$loader->queueLocalesForDownload();
		$this->assertSame( [ 'de_DE' ], $downloads->queued );
	}
}
