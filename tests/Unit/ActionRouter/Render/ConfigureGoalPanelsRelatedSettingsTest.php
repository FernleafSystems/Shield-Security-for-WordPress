<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ConfigureGoalPanels;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

/**
 * A setting shown on its own brings the switch it sits beneath and everything beneath it, in panel order, and nothing
 * else of its topic.
 */
class ConfigureGoalPanelsRelatedSettingsTest extends BaseUnitTest {

	public function test_a_switch_brings_everything_beneath_it() :void {
		$this->assertSame(
			[ 'enable_password_policies', 'pass_min_strength', 'pass_force_existing', 'pass_prevent_pwned', 'pass_expire', 'auto_password' ],
			ConfigureGoalPanels::withRelatedSettings( 'accounts', 'passwords', [ 'enable_password_policies' ] )
		);
	}

	public function test_a_setting_beneath_a_switch_brings_the_switch_but_not_its_other_settings() :void {
		$this->assertSame(
			[ 'enable_yubikey', 'yubikey_app_id' ],
			ConfigureGoalPanels::withRelatedSettings( 'accounts', 'two_factor', [ 'yubikey_app_id' ] )
		);
	}

	public function test_settings_beside_each_other_bring_only_themselves_in_panel_order() :void {
		$this->assertSame(
			[ 'enable_google_authenticator', 'enable_passkeys' ],
			ConfigureGoalPanels::withRelatedSettings( 'accounts', 'two_factor', [ 'enable_passkeys', 'enable_google_authenticator' ] )
		);
	}

	public function test_an_unknown_topic_has_no_settings() :void {
		$this->assertSame( [], ConfigureGoalPanels::withRelatedSettings( 'accounts', 'not_a_topic', [ 'enable_passkeys' ] ) );
	}

	/**
	 * The password rules apply only while password policies are on, so each sits beneath that switch.
	 */
	public function test_every_password_rule_sits_beneath_the_policies_switch() :void {
		$this->assertSame(
			ConfigureGoalPanels::topicOptionKeys( 'accounts', 'passwords' ),
			ConfigureGoalPanels::withRelatedSettings( 'accounts', 'passwords', [ 'enable_password_policies' ] )
		);
	}
}
