<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Component\FileEditingBlock;

/**
 * With Shield's own setting off, file editing is rated on WordPress's own decision for an administrator, so a site
 * that blocks it some other way isn't told to turn it off.
 */
class FileEditingBlockStatusTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		if ( \is_multisite() ) {
			$this->markTestSkipped( 'Covers a single site, where any administrator may use the file editors.' );
		}
		if ( ( \defined( 'DISALLOW_FILE_EDIT' ) && \DISALLOW_FILE_EDIT ) || !\wp_is_file_mod_allowed( 'capability_edit_themes' ) ) {
			$this->markTestSkipped( 'This test site already blocks file editing.' );
		}
		$this->requireController()->opts->optSet( 'disable_file_editing', 'N' );
		self::factory()->user->create( [ 'role' => 'administrator' ] );
		\wp_set_current_user( 0 );
	}

	public function tear_down() {
		\wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_raised_when_an_administrator_can_edit_files() :void {
		$this->assertSame( EnumEnabledStatus::OKAY, ( new FileEditingBlock() )->enabledStatus() );
	}

	public function test_good_when_file_changes_are_blocked_through_wordpress() :void {
		// What DISALLOW_FILE_MODS does, and what hosts often do through the same filter.
		\add_filter( 'file_mod_allowed', '__return_false' );

		$this->assertSame( EnumEnabledStatus::GOOD, ( new FileEditingBlock() )->enabledStatus() );
	}

	public function test_good_when_another_plugin_removes_both_editors() :void {
		$this->removeCapabilities( [ 'edit_plugins', 'edit_themes' ] );

		$this->assertSame( EnumEnabledStatus::GOOD, ( new FileEditingBlock() )->enabledStatus() );
	}

	public function test_raised_while_either_editor_is_still_open() :void {
		$this->removeCapabilities( [ 'edit_plugins' ] );

		$this->assertSame( EnumEnabledStatus::OKAY, ( new FileEditingBlock() )->enabledStatus() );
	}

	public function test_rated_on_an_administrator_not_whoever_is_logged_in() :void {
		\wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->assertSame( EnumEnabledStatus::OKAY, ( new FileEditingBlock() )->enabledStatus() );
	}

	public function test_good_when_shields_setting_is_on() :void {
		$this->requireController()->opts->optSet( 'disable_file_editing', 'Y' );

		$this->assertSame( EnumEnabledStatus::GOOD, ( new FileEditingBlock() )->enabledStatus() );
	}

	/**
	 * As another plugin would, through WordPress's own filter.
	 * @param list<string> $capabilities
	 */
	private function removeCapabilities( array $capabilities ) :void {
		\add_filter( 'user_has_cap', static function ( array $allCaps ) use ( $capabilities ) :array {
			foreach ( $capabilities as $capability ) {
				$allCaps[ $capability ] = false;
			}
			return $allCaps;
		} );
	}
}
