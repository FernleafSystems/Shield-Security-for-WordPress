<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\PluginNotices\IpStatus;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SetupGuideState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\PluginPathsTrait;

/**
 * Validates the source-controlled WordPress.org preview blueprint.
 */
class WordpressOrgBlueprintTest extends BaseUnitTest {

	use PluginPathsTrait;

	private function skipWhenTestingPackage() :void {
		if ( $this->isTestingPackage() ) {
			$this->markTestSkipped( 'WordPress.org blueprint source checks run only in source mode.' );
		}
	}

	public function testBlueprintOpensShieldDashboardAsAdmin() :void {
		$this->skipWhenTestingPackage();
		$blueprint = $this->decodePluginJsonFile( 'infrastructure/wordpress-org/blueprints/blueprint.json', 'WordPress.org blueprint' );

		$this->assertArrayHasKey( '$schema', $blueprint );
		$this->assertSame( '/wp-admin/admin.php', parse_url( $blueprint['landingPage'], PHP_URL_PATH ) );
		parse_str( parse_url( $blueprint['landingPage'], PHP_URL_QUERY ), $query );
		$this->assertSame( 'icwp-wpsf-plugin', $query['page'] );
		$this->assertSame( 'dashboard', $query['nav'] );
		$this->assertSame( 'overview', $query['nav_sub'] );

		$steps = array_column( $blueprint['steps'], null, 'step' );
		$this->assertSame( [ 'installPlugin', 'runPHP', 'login' ], array_keys( $steps ) );
		$install = $steps['installPlugin'];
		$this->assertSame( 'wordpress.org/plugins', $install['pluginData']['resource'] );
		$this->assertSame( 'wp-simple-firewall', $install['pluginData']['slug'] );
		$this->assertTrue( $install['options']['activate'] );
		$this->assertSame( 'admin', $steps['login']['username'] );
		$this->assertArrayNotHasKey( 'password', $steps['login'] );
	}

	public function testPreviewCustomisationsAreStillCallable() :void {
		$this->skipWhenTestingPackage();

		// The SVN blueprint uses these methods independently of the plugin release cycle.
		$this->assertIsCallable( [ IpStatus::class, 'dismissNotPublicForCurrentUser' ] );
		$this->assertIsCallable( [ new SetupGuideState(), 'minimise' ] );
	}
}
