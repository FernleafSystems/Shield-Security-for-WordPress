<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules {

	if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
		function shield_security_get_plugin() {
			return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
		}
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\AuditTrail\Auditors {

use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Auditors\{
	Plugins,
	Themes
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	ServicesState,
	UnitTestControllerFactory,
	UnitTestPluginUrls
};
use FernleafSystems\Wordpress\Services\Core;
use FernleafSystems\Wordpress\Services\Core\VOs\Assets\{
	WpPluginVo,
	WpThemeVo
};

/**
 * The plugin and theme auditors need the installed versions from before an install or upgrade, but must not
 * read every plugin and theme header on requests that don't install or upgrade anything.
 */
class UpgraderBeforeStateAuditTest extends BaseUnitTest {

	private UpgraderAuditEventsRecorder $events;

	private UpgraderAuditPluginsService $plugins;

	private UpgraderAuditThemesService $themes;

	private array $servicesSnapshot = [];

	protected function setUp() :void {
		parent::setUp();

		$this->servicesSnapshot = ServicesState::snapshot();
		$this->events = new UpgraderAuditEventsRecorder();
		$this->plugins = new UpgraderAuditPluginsService( [ 'akismet/akismet.php' => '5.0' ] );
		$this->themes = new UpgraderAuditThemesService( [ 'twentytwenty' => '2.1' ] );

		ServicesState::installItems( [
			'service_wpplugins' => $this->plugins,
			'service_wpthemes'  => $this->themes,
		] );

		UnitTestControllerFactory::install(
			new UnitTestPluginUrls(),
			null,
			(object)[
				'comps' => (object)[
					'events'       => $this->events,
					'activity_log' => new UpgraderAuditActivityLogStub(),
				],
			]
		);
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		ServicesState::restore( $this->servicesSnapshot );
		parent::tearDown();
	}

	public function test_starting_auditors_reads_no_plugin_or_theme_headers() :void {
		$plugins = new Plugins();
		$themes = new Themes();
		$plugins->execute();
		$themes->execute();

		$this->assertSame( 0, $this->plugins->reads );
		$this->assertSame( 0, $this->themes->reads );
		$this->assertNotFalse( has_filter( 'upgrader_pre_install', [ $plugins, 'captureInstalledBeforeChange' ] ) );
		$this->assertNotFalse( has_filter( 'upgrader_pre_install', [ $themes, 'captureInstalledBeforeChange' ] ) );
	}

	public function test_plugin_upgrade_logs_version_from_before_files_changed() :void {
		$auditor = new Plugins();

		$this->assertTrue( $auditor->captureInstalledBeforeChange( true ) );
		$this->plugins->versions[ 'akismet/akismet.php' ] = '5.1';
		$auditor->auditUpgrades( null, [
			'action'  => 'update',
			'type'    => 'plugin',
			'plugins' => [ 'akismet/akismet.php' ],
		] );

		$this->assertSame( [
			[
				'event'  => 'plugin_upgraded',
				'params' => [ 'plugin' => 'akismet/akismet.php', 'from' => '5.0', 'to' => '5.1' ],
			],
		], $this->events->fired );
	}

	public function test_bulk_plugin_upgrade_keeps_versions_from_first_change() :void {
		$auditor = new Plugins();
		$this->plugins->versions[ 'hello/hello.php' ] = '1.0';

		$auditor->captureInstalledBeforeChange( true );
		$this->plugins->versions[ 'akismet/akismet.php' ] = '5.1';
		$auditor->captureInstalledBeforeChange( true );
		$this->plugins->versions[ 'hello/hello.php' ] = '1.1';
		$auditor->auditUpgrades( null, [
			'action'  => 'update',
			'type'    => 'plugin',
			'plugins' => [ 'akismet/akismet.php', 'hello/hello.php' ],
		] );

		$this->assertSame(
			[ [ '5.0', '5.1' ], [ '1.0', '1.1' ] ],
			\array_map( fn( array $e ) => [ $e[ 'params' ][ 'from' ], $e[ 'params' ][ 'to' ] ], $this->events->fired )
		);
	}

	public function test_plugin_install_logs_only_the_new_plugin() :void {
		$auditor = new Plugins();

		$auditor->captureInstalledBeforeChange( true );
		$this->plugins->versions[ 'hello/hello.php' ] = '1.0';
		$auditor->auditInstall();

		$this->assertSame( [
			[
				'event'  => 'plugin_installed',
				'params' => [ 'plugin' => 'hello/hello.php', 'version' => '1.0', 'name' => 'hello/hello.php' ],
			],
		], $this->events->fired );
	}

	public function test_upgrader_finishing_without_changing_files_logs_nothing() :void {
		$plugins = new Plugins();
		$themes = new Themes();
		$this->plugins->versions[ 'hello/hello.php' ] = '1.0';
		$this->themes->versions[ 'twentyone' ] = '1.0';

		$plugins->auditInstall();
		$themes->auditInstall();

		$this->assertSame( [], $this->events->fired );
	}

	public function test_capture_passes_upgrader_response_through() :void {
		$error = new \WP_Error( 'blocked', 'Blocked.' );

		$this->assertSame( $error, ( new Plugins() )->captureInstalledBeforeChange( $error ) );
		$this->assertSame( $error, ( new Themes() )->captureInstalledBeforeChange( $error ) );
	}

	public function test_theme_upgrade_logs_version_from_before_files_changed() :void {
		$auditor = new Themes();

		$auditor->captureInstalledBeforeChange( true );
		$this->themes->versions[ 'twentytwenty' ] = '2.2';
		$auditor->auditUpgrades( null, [
			'action' => 'update',
			'type'   => 'theme',
			'themes' => [ 'twentytwenty' ],
		] );

		$this->assertSame( [
			[
				'event'  => 'theme_upgraded',
				'params' => [ 'theme' => 'twentytwenty', 'from' => '2.1', 'to' => '2.2' ],
			],
		], $this->events->fired );
	}

	public function test_theme_install_logs_only_the_new_theme() :void {
		$auditor = new Themes();

		$auditor->captureInstalledBeforeChange( true );
		$this->themes->versions[ 'twentyone' ] = '1.0';
		$auditor->auditInstall();

		$this->assertSame( [
			[
				'event'  => 'theme_installed',
				'params' => [ 'theme' => 'twentyone', 'version' => '1.0', 'name' => 'twentyone' ],
			],
		], $this->events->fired );
	}
}

class UpgraderAuditEventsRecorder {

	public array $fired = [];

	public function fireEvent( string $event, array $meta = [] ) :void {
		$this->fired[] = [
			'event'  => $event,
			'params' => $meta[ 'audit_params' ] ?? [],
		];
	}
}

class UpgraderAuditActivityLogStub {

	public function updateStoredSnapshot( object $auditor ) :void {
	}
}

class UpgraderAuditPluginsService extends Core\Plugins {

	/** @var array<string,string> plugin file => version */
	public array $versions;

	public int $reads = 0;

	public function __construct( array $versions ) {
		$this->versions = $versions;
	}

	public function getPlugins() :array {
		$this->reads++;
		return \array_map( fn( string $version ) => [ 'Version' => $version ], $this->versions );
	}

	public function getPluginAsVo( string $file, bool $reload = false ) :?WpPluginVo {
		return isset( $this->versions[ $file ] ) ? UpgraderAuditPluginVo::make( $file, $this->versions[ $file ] ) : null;
	}
}

class UpgraderAuditPluginVo extends WpPluginVo {

	public function __construct() {
	}

	public static function make( string $file, string $version ) :self {
		$vo = new self();
		$vo->file = $file;
		$vo->Name = $file;
		$vo->Version = $version;
		return $vo;
	}
}

class UpgraderAuditThemesService extends Core\Themes {

	/** @var array<string,string> stylesheet => version */
	public array $versions;

	public int $reads = 0;

	public function __construct( array $versions ) {
		$this->versions = $versions;
	}

	public function getThemes() :array {
		$this->reads++;
		$themes = [];
		foreach ( $this->versions as $stylesheet => $version ) {
			$themes[ $stylesheet ] = new UpgraderAuditWpTheme( $stylesheet, $version );
		}
		return $themes;
	}

	public function getThemeAsVo( string $stylesheet, bool $reload = false ) :?WpThemeVo {
		return isset( $this->versions[ $stylesheet ] ) ? UpgraderAuditThemeVo::make( $stylesheet, $this->versions[ $stylesheet ] ) : null;
	}
}

class UpgraderAuditWpTheme {

	private string $stylesheet;

	private string $version;

	public function __construct( string $stylesheet, string $version ) {
		$this->stylesheet = $stylesheet;
		$this->version = $version;
	}

	public function get_stylesheet() :string {
		return $this->stylesheet;
	}

	public function get( string $header ) {
		return [ 'Name' => $this->stylesheet, 'Version' => $this->version ][ $header ] ?? false;
	}
}

class UpgraderAuditThemeVo extends WpThemeVo {

	public function __construct() {
	}

	public static function make( string $stylesheet, string $version ) :self {
		$vo = new self();
		$vo->stylesheet = $stylesheet;
		$vo->wp_theme = new UpgraderAuditWpTheme( $stylesheet, $version );
		return $vo;
	}
}

}
