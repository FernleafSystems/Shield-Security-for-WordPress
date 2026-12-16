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
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcutMenu;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcuts;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginControllerInstaller;

class SidebarShortcutsTest extends BaseUnitTest {

	private const DESTINATIONS = [
		'tools:importexport' => [ 'label' => 'Import', 'href' => '/import', 'parent' => '' ],
		'import:file'        => [ 'label' => 'File', 'href' => '/import#file', 'parent' => 'Import' ],
	];

	protected function setUp() :void {
		parent::setUp();
		PluginControllerInstaller::install( new class extends Controller {
			public function __construct() {
				$this->cfg = (object)[ 'properties' => [ 'slug_parent' => 'test', 'slug_plugin' => 'shield' ] ];
			}
		} );
		$options = [];
		Functions\when( 'get_option' )->alias( static function ( $key, $default ) use ( &$options ) {
			return $options[ $key ] ?? $default;
		} );
		Functions\when( 'update_option' )->alias( static function ( $key, $value ) use ( &$options ) {
			$options[ $key ] = $value;
			return true;
		} );
		Functions\when( 'delete_option' )->alias( static function ( $key ) use ( &$options ) {
			unset( $options[ $key ] );
			return true;
		} );
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_only_known_destinations_can_be_added_once_and_removed_independently() :void {
		$store = new SidebarShortcuts();
		$this->assertFalse( $store->change( 'add', 'https://other.example/', self::DESTINATIONS ) );
		$this->assertTrue( $store->change( 'add', 'tools:importexport', self::DESTINATIONS ) );
		$this->assertTrue( $store->change( 'add', 'import:file', self::DESTINATIONS ) );
		$this->assertFalse( $store->change( 'add', 'import:file', self::DESTINATIONS ) );
		$this->assertFalse( $store->change( 'replace', 'import:file', self::DESTINATIONS ) );
		$this->assertSame( [ 'tools:importexport', 'import:file' ], $store->local() );
		$this->assertTrue( $store->change( 'remove', 'tools:importexport', self::DESTINATIONS ) );
		$this->assertSame( [ 'import:file' ], $store->local() );
	}

	public function test_sync_collision_is_managed_once_and_the_local_choice_survives_withdrawal() :void {
		$store = new SidebarShortcuts();
		$menu = new SidebarShortcutMenu();
		$store->change( 'add', 'import:file', self::DESTINATIONS );
		$store->replaceSynced( [ 'import:file', 'import:file', 'tools:importexport', 'future:tab', [ 'href' => '/other' ] ] );
		$items = $menu->items( self::DESTINATIONS );
		$this->assertSame( [ '/import#file', '/import' ], \array_column( $items, 'href' ) );
		$this->assertSame( [ true, true ], \array_column( $items, 'synced' ) );
		$this->assertFalse( $store->change( 'add', 'tools:importexport', self::DESTINATIONS ) );
		$this->assertFalse( $store->change( 'remove', 'import:file', self::DESTINATIONS ) );
		$store->replaceSynced( [] );
		$this->assertSame( [ 'import:file' ], $store->local() );
		$this->assertSame( [ false ], \array_column( $menu->items( self::DESTINATIONS ), 'synced' ) );
	}
}
