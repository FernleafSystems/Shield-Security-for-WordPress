<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\{
	ActionData,
	Constants
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\MerlinAction;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Merlin\Steps\ApplySecurityProfile;
use FernleafSystems\Wordpress\Plugin\Shield\Profiles\ProtectionLevelPicker;

class PageConfigureLanding extends PageDrillDownLandingBase {

	use BuildsConfigureLandingData;

	public const SLUG = 'plugin_admin_page_configure_landing';
	public const TEMPLATE = '/wpadmin/plugin_pages/inner/configure_landing.twig';

	protected function getLandingTitle() :string {
		return __( 'Configure', 'wp-simple-firewall' );
	}

	protected function getLandingSubtitle() :string {
		return __( 'Check coverage and move from zone review into focused settings changes.', 'wp-simple-firewall' );
	}

	protected function getLandingIcon() :string {
		return PluginNavs::modeIcon( PluginNavs::MODE_CONFIGURE );
	}

	protected function getLandingMode() :string {
		return PluginNavs::MODE_CONFIGURE;
	}

	protected function getLandingVars() :array {
		$diagnosisAction = $this->buildAjaxRenderActionData( ConfigureDrillDownDiagnosis::class, [
			Constants::NAV_ID     => PluginNavs::NAV_ZONES,
			Constants::NAV_SUB_ID => PluginNavs::SUBNAV_ZONES_OVERVIEW,
		] );
		$searchAction = $this->buildAjaxRenderActionData( ConfigureSearchResults::class, [
			Constants::NAV_ID     => PluginNavs::NAV_ZONES,
			Constants::NAV_SUB_ID => PluginNavs::SUBNAV_ZONES_OVERVIEW,
		] );
		return \array_merge(
			parent::getLandingVars(),
			[
				'configure_ajax'                  => [
					'diagnosis_render_action_json' => OperatorChromeContract::encodeJson( $diagnosisAction ),
					'search_render_action_json'    => OperatorChromeContract::encodeJson( $searchAction ),
				],
				'configure_focus_request_json'    => $this->buildRequestedConfigureFocusRequestJson(),
				'configure_tabs'                  => $this->buildConfigureTabs(),
				'configure_current_tab'           => $this->getRequestedConfigureTab(),
				'protection_level'                => $this->buildProtectionLevelPicker(),
			]
		);
	}

	protected function getLandingStrings() :array {
		return [
			'diagnosis_loading'   => __( 'Loading diagnosis...', 'wp-simple-firewall' ),
			'settings_loading'    => __( 'Loading settings.', 'wp-simple-firewall' ),
			'layer_load_error'    => __( 'Unable to load this step right now.', 'wp-simple-firewall' ),
			'layer_retry'         => __( 'Try again', 'wp-simple-firewall' ),
			'search_label'        => __( 'Search every setting', 'wp-simple-firewall' ),
			'search_placeholder'  => __( 'Search every setting, such as "2FA", "login" or "email"', 'wp-simple-firewall' ),
			'search_tab'          => __( 'Search', 'wp-simple-firewall' ),
			'tabs_label'          => __( 'Configure', 'wp-simple-firewall' ),
			'search_loading'      => __( 'Searching Configure...', 'wp-simple-firewall' ),
			'protection_level'    => __( 'Protection level', 'wp-simple-firewall' ),
			'protection_level_intro' => __( 'A level sets many options at once. Nothing changes until you apply it.', 'wp-simple-firewall' ),
		];
	}

	/**
	 * A goal asked for opens on its tab; otherwise the Protection level tab when that's asked for, or Search.
	 */
	private function getRequestedConfigureTab() :string {
		$goal = $this->getValidRequestedConfigureZoneKey();
		if ( $goal !== '' ) {
			return $goal;
		}
		return sanitize_key( $this->getTextInputFromActionData( 'tab' ) ) === 'protection_level' ? 'protection_level' : 'search';
	}

	/**
	 * The setup guide's own picker, with nothing chosen: Configure shows the site as it is. A level applied here is
	 * the setup guide's step done too, and Configure opens again on this tab so everything shows the new settings.
	 */
	protected function buildProtectionLevelPicker() :array {
		$picker = ( new ProtectionLevelPicker() )->build( ProtectionLevelPicker::PLACE_CONFIGURE );
		$picker[ 'vars' ][ 'step_slug' ] = ApplySecurityProfile::SLUG;
		$picker[ 'form_data' ] = [
			'protection-levels-action' => ActionData::BuildJson( MerlinAction::class ),
		];
		return $picker;
	}

	protected function getOperatorRootStep() :array {
		return \array_replace(
			parent::getOperatorRootStep(),
			$this->buildConfigureOperatorRootStep()
		);
	}

	protected function getLayers() :array {
		$selectedZoneKey = $this->getValidRequestedConfigureZoneKey();
		$selectedDiagnosis = $selectedZoneKey !== ''
			? $this->getConfigureZoneDiagnosis( $selectedZoneKey )
			: [];

		return [
			[
				'key'    => 'zones',
				'body'   => $this->renderConfigureZonesLayer(),
				'header' => [
					'breadcrumb_label'   => __( 'Zones', 'wp-simple-firewall' ),
					'title'              => __( 'Zones', 'wp-simple-firewall' ),
					'summary'            => __( 'Review posture by zone and choose where to focus next.', 'wp-simple-firewall' ),
					'next_step'          => __( 'Open one zone to continue.', 'wp-simple-firewall' ),
					'icon_class'         => 'bi bi-grid-1x2',
					'badge_status'       => 'good',
					'color_key'          => 'good',
				],
			],
			[
				'key'    => 'diagnosis',
				'body'   => $selectedZoneKey !== ''
					? $this->renderConfigureDiagnosisLayer( $selectedZoneKey )
					: '',
				'header' => $selectedZoneKey !== ''
					? $selectedDiagnosis[ 'header' ]
					: [
						'breadcrumb_label'   => __( 'Review findings', 'wp-simple-firewall' ),
						'title'              => __( 'Review findings', 'wp-simple-firewall' ),
						'summary'            => __( 'Open one zone to continue.', 'wp-simple-firewall' ),
						'next_step'          => __( 'Choose the zone that needs the next settings change.', 'wp-simple-firewall' ),
						'icon_class'         => 'bi bi-sliders',
						'badge'              => __( 'Select', 'wp-simple-firewall' ),
						'badge_status'       => 'neutral',
						'color_key'          => 'neutral',
					],
			],
		];
	}

	protected function getActiveLayerIndex() :int {
		return $this->getValidRequestedConfigureZoneKey() !== '' ? 1 : 0;
	}

	/**
	 * @param class-string<\FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\BaseRender> $renderAction
	 * @param array<string,mixed> $auxData
	 * @return array<string,mixed>
	 */
	protected function buildAjaxRenderActionData( string $renderAction, array $auxData = [] ) :array {
		return ActionData::BuildAjaxRender( $renderAction, $auxData );
	}
}
