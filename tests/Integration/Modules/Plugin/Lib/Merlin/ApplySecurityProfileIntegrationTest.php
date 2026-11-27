<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\Plugin\Lib\Merlin;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionRoutingController;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\MerlinAction;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Merlin\Steps\ApplySecurityProfile;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SetupGuideState;
use FernleafSystems\Wordpress\Plugin\Shield\Profiles\Levels;
use FernleafSystems\Wordpress\Plugin\Shield\Profiles\ProtectionLevelPicker;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * A level applied from Configure's Protection level tab opens Configure again on that tab, so every setting shows
 * the change; the setup guide keeps its own page as it is.
 */
class ApplySecurityProfileIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionSnapshot = [];

	public function set_up() {
		parent::set_up();
		$keys = [ SetupGuideState::OPT_KEY ];
		foreach ( $this->requireController()->comps->security_profiles->getStructure() as $section ) {
			$keys = \array_merge( $keys, \array_column( $section[ 'opts' ], 'opt_key' ) );
		}
		$this->optionSnapshot = $this->snapshotSelectedOptions( \array_values( \array_unique( $keys ) ) );
		$this->loginAsSecurityAdmin();
		$this->requireController()->this_req->wp_is_ajax = false;
	}

	public function tear_down() {
		if ( static::con() !== null ) {
			$this->restoreSelectedOptions( $this->optionSnapshot );
		}
		parent::tear_down();
	}

	public function test_a_level_applied_from_configure_opens_configure_again_on_its_tab() :void {
		$payload = $this->applyFrom( ProtectionLevelPicker::PLACE_CONFIGURE );

		$this->assertTrue( $payload[ 'success' ] );
		$this->assertTrue( $payload[ 'page_reload' ] );
		$this->assertSame( $this->requireController()->plugin_urls->protectionLevel(), $payload[ 'redirect_url' ] );
	}

	public function test_a_level_applied_from_the_setup_guide_leaves_the_page_as_it_is() :void {
		$payload = $this->applyFrom( ProtectionLevelPicker::PLACE_SETUP );

		$this->assertTrue( $payload[ 'success' ] );
		$this->assertFalse( $payload[ 'page_reload' ] );
		$this->assertSame( '', $payload[ 'redirect_url' ] );
	}

	private function applyFrom( string $place ) :array {
		return $this->requireController()->action_router->action(
			MerlinAction::SLUG,
			[
				ActionData::FIELD_FORM => [
					'step_slug'        => ApplySecurityProfile::SLUG,
					'picker_place'     => $place,
					'security_profile' => Levels::MEDIUM,
				],
			],
			ActionRoutingController::ACTION_REST
		)->payload();
	}
}
