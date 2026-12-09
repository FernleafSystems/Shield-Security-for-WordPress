<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Rules\ConditionsVO;
use FernleafSystems\Wordpress\Plugin\Shield\Rules\Conditions;
use FernleafSystems\Wordpress\Plugin\Shield\Rules\Processors\ProcessConditions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

/**
 * The site's own paths go into these conditions' patterns, so they must match only as written. A condition's
 * result is cached for the request, so each test evaluates one path.
 */
class RequestPathConditionsIntegrationTest extends ShieldIntegrationTestCase {

	private const PLUGINS_URL = 'http://example.org/wp-content/plug.ins';

	private const STYLESHEET_URI = 'http://example.org/wp-content/the.mes/some-theme';

	private function conditionMatches( string $condition, string $path ) :bool {
		$con = $this->requireController();
		$con->this_req->path = $path;
		return ( new ProcessConditions( ( new ConditionsVO() )->applyFromArray( [ 'conditions' => $condition ] ) ) )
			->setThisRequest( $con->this_req )
			->process();
	}

	public function test_login_page_matches_its_path() :void {
		$this->assertTrue( $this->conditionMatches( Conditions\IsRequestToLoginPage::class, '/wp-login.php' ) );
	}

	public function test_login_page_does_not_treat_its_dot_as_any_character() :void {
		$this->assertFalse( $this->conditionMatches( Conditions\IsRequestToLoginPage::class, '/wp-loginXphp' ) );
	}

	public function test_plugin_asset_matches_the_plugins_path() :void {
		\add_filter( 'plugins_url', static fn() => self::PLUGINS_URL );
		$this->assertTrue( $this->conditionMatches( Conditions\IsRequestToPluginAsset::class, '/wp-content/plug.ins/some-plugin/app.js' ) );
	}

	public function test_plugin_asset_does_not_treat_a_dot_in_the_plugins_path_as_any_character() :void {
		\add_filter( 'plugins_url', static fn() => self::PLUGINS_URL );
		$this->assertFalse( $this->conditionMatches( Conditions\IsRequestToPluginAsset::class, '/wp-content/plugXins/some-plugin/app.js' ) );
	}

	public function test_theme_asset_matches_the_themes_path() :void {
		\add_filter( 'stylesheet_directory_uri', static fn() => self::STYLESHEET_URI );
		$this->assertTrue( $this->conditionMatches( Conditions\IsRequestToThemeAsset::class, '/wp-content/the.mes/some-theme/style.css' ) );
	}

	public function test_theme_asset_does_not_treat_a_dot_in_the_themes_path_as_any_character() :void {
		\add_filter( 'stylesheet_directory_uri', static fn() => self::STYLESHEET_URI );
		$this->assertFalse( $this->conditionMatches( Conditions\IsRequestToThemeAsset::class, '/wp-content/theXmes/some-theme/style.css' ) );
	}

	/**
	 * Backslashes, as in a Windows path, once made the pattern fail to compile, so nothing matched.
	 */
	public function test_plugin_asset_matches_a_plugins_path_with_backslashes() :void {
		\add_filter( 'plugins_url', static fn() => 'http://example.org/C:\Users\site\plugins' );
		$this->assertTrue( $this->conditionMatches( Conditions\IsRequestToPluginAsset::class, '/C:\Users\site\plugins/some-plugin/app.js' ) );
	}

	public function test_installed_plugin_asset_matches_under_the_plugins_path() :void {
		\add_filter( 'plugins_url', static fn() => self::PLUGINS_URL );
		$this->assertTrue( $this->conditionMatches(
			Conditions\IsRequestToValidPluginAsset::class,
			'/wp-content/plug.ins/'.$this->installedPluginDir().'/app.js'
		) );
	}

	public function test_installed_plugin_asset_does_not_treat_a_dot_in_the_plugins_path_as_any_character() :void {
		\add_filter( 'plugins_url', static fn() => self::PLUGINS_URL );
		$this->assertFalse( $this->conditionMatches(
			Conditions\IsRequestToValidPluginAsset::class,
			'/wp-content/plugXins/'.$this->installedPluginDir().'/app.js'
		) );
	}

	public function test_installed_theme_asset_matches_under_the_themes_path() :void {
		\add_filter( 'stylesheet_directory_uri', static fn() => self::STYLESHEET_URI );
		$this->assertTrue( $this->conditionMatches(
			Conditions\IsRequestToValidThemeAsset::class,
			'/wp-content/the.mes/'.$this->installedStylesheet().'/style.css'
		) );
	}

	public function test_installed_theme_asset_does_not_treat_a_dot_in_the_themes_path_as_any_character() :void {
		\add_filter( 'stylesheet_directory_uri', static fn() => self::STYLESHEET_URI );
		$this->assertFalse( $this->conditionMatches(
			Conditions\IsRequestToValidThemeAsset::class,
			'/wp-content/theXmes/'.$this->installedStylesheet().'/style.css'
		) );
	}

	private function installedPluginDir() :string {
		foreach ( Services::WpPlugins()->getInstalledPluginFiles() as $pluginFile ) {
			if ( \dirname( (string)$pluginFile ) !== '.' ) {
				return \dirname( (string)$pluginFile );
			}
		}
		$this->fail( 'The test site has no plugin in a folder of its own.' );
	}

	private function installedStylesheet() :string {
		$stylesheets = Services::WpThemes()->getInstalledStylesheets();
		$this->assertNotEmpty( $stylesheets );
		return (string)\reset( $stylesheets );
	}
}
