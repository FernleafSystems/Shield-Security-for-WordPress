<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Config;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Ops\LoadConfig;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Exceptions\VersionMismatchException;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\{
	ServicesState,
	TempDirLifecycleTrait
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Core\Plugins;
use FernleafSystems\Wordpress\Services\Services;

class LoadConfigInvalidationIntegrationTest extends ShieldIntegrationTestCase {

	use TempDirLifecycleTrait;

	private string $storeKey = '';
	private string $pluginConfigPath = '';
	private $storedOptionSnapshot;

	public function set_up() {
		parent::set_up();

		$con = $this->requireController();
		$this->storeKey = 'aptoweb_controller_'.\substr( \hash( 'md5', \get_class( $con ) ), 0, 6 );
		$this->pluginConfigPath = $con->paths->forPluginItem( 'plugin.json' );
		$this->storedOptionSnapshot = Services::WpGeneral()->getOption( $this->storeKey );
	}

	public function tear_down() {
		if ( $this->storedOptionSnapshot === false ) {
			Services::WpGeneral()->deleteOption( $this->storeKey );
		}
		else {
			Services::WpGeneral()->updateOption( $this->storeKey, $this->storedOptionSnapshot );
		}
		$this->cleanupTrackedTempDirs();

		parent::tear_down();
	}

	public function test_loading_config_does_not_read_every_installed_plugin() :void {
		$stored = $this->requireController()->cfg->getRawData();
		$stored[ 'hash' ] = $this->buildCurrentSignature();
		Services::WpGeneral()->updateOption( $this->storeKey, $stored );

		// A fresh plugins service and an empty plugins cache, as at the start of a request.
		$servicesSnapshot = ServicesState::snapshot();
		ServicesState::mergeItems( [ 'service_wpplugins' => new Plugins() ] );
		\wp_cache_delete( 'plugins', 'plugins' );
		try {
			$cfg = $this->loadConfig();
			$pluginsCache = \wp_cache_get( 'plugins', 'plugins' );
		}
		finally {
			ServicesState::restore( $servicesSnapshot );
		}

		$this->assertFalse( $cfg->rebuilt, 'The installed version should match the stored config version.' );
		$this->assertFalse( $pluginsCache, 'get_plugins() should not run while loading config.' );
	}

	public function test_config_file_from_another_release_stops_loading() :void {
		$def = \json_decode( (string)\file_get_contents( $this->pluginConfigPath ), true );
		$def[ 'properties' ][ 'version' ] = '0.0.1';
		$otherReleaseConfig = $this->createTrackedTempFile( 'shield-plugin-', '.json', (string)\wp_json_encode( $def ) );

		$this->expectException( VersionMismatchException::class );
		( new LoadConfig( $otherReleaseConfig, $this->storeKey ) )->run();
	}

	public function test_mismatched_signature_forces_rebuild() :void {
		$stored = $this->requireController()->cfg->getRawData();
		$stored[ 'hash' ] = 'stale-signature';

		Services::WpGeneral()->updateOption( $this->storeKey, $stored );

		$cfg = $this->loadConfig();

		$this->assertTrue( $cfg->rebuilt );
		$this->assertTrue( $cfg->persist_required );
		$this->assertSame( $this->buildCurrentSignature(), $cfg->hash );
	}

	public function test_mismatched_version_forces_rebuild() :void {
		$stored = $this->requireController()->cfg->getRawData();
		$stored[ 'hash' ] = $this->buildCurrentSignature();
		$stored[ 'properties' ][ 'version' ] = '0.0.0';

		Services::WpGeneral()->updateOption( $this->storeKey, $stored );

		$cfg = $this->loadConfig();

		$this->assertTrue( $cfg->rebuilt );
		$this->assertSame( $this->requireController()->cfg->properties[ 'version' ], $cfg->properties[ 'version' ] );
	}

	public function test_same_content_with_another_modified_time_does_not_force_rebuild() :void {
		// A copy, as another server behind a load balancer might hold it.
		$config = $this->createStoredConfigCopy();

		\touch( $config, \filemtime( $config ) - \DAY_IN_SECONDS );
		\clearstatcache();

		$cfg = ( new LoadConfig( $config, $this->storeKey ) )->run();
		$this->assertFalse( $cfg->rebuilt );
		$this->assertFalse( $cfg->persist_required );
	}

	public function test_edit_of_the_same_size_and_modified_time_forces_rebuild() :void {
		$config = $this->createStoredConfigCopy();
		$modifiedAt = \filemtime( $config );

		$content = (string)\file_get_contents( $config );
		$edited = \preg_replace( '/\n/', ' ', $content, 1 );
		$this->assertNotSame( $content, $edited );
		\file_put_contents( $config, $edited );
		\touch( $config, $modifiedAt );
		\clearstatcache();

		$this->assertTrue( ( new LoadConfig( $config, $this->storeKey ) )->run()->rebuilt );
	}

	/**
	 * A copy of plugin.json, with the config loaded from it stored as current.
	 */
	private function createStoredConfigCopy() :string {
		$config = $this->createTrackedTempFile( 'shield-plugin-', '.json', (string)\file_get_contents( $this->pluginConfigPath ) );
		Services::WpGeneral()->updateOption( $this->storeKey, ( new LoadConfig( $config, $this->storeKey ) )->run()->getRawData() );
		return $config;
	}

	private function buildCurrentSignature() :string {
		return (string)\hash_file( 'crc32b', $this->pluginConfigPath );
	}

	private function loadConfig() {
		return ( new LoadConfig( $this->pluginConfigPath, $this->storeKey ) )->run();
	}
}
