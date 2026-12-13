<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\SecurityAdmin\Lib\SecurityAdmin\Restrictions;

use FernleafSystems\Wordpress\Services\Services;

class WpOptions extends Base {

	protected function canRun() :bool {
		return self::con()->opts->optIs( 'admin_access_restrict_options', 'Y' )
			   && !Services::WpGeneral()->isLoginRequest();
	}

	protected function run() {
		add_filter( 'pre_update_option', [ $this, 'blockOptionsSaves' ], 1, 3 );
		// On multisite, Shield keeps its settings as a network option.
		add_filter( 'pre_update_site_option_'.$this->settingsKey(), [ $this, 'blockSettingsNetworkSaves' ], 1, 3 );
	}

	/**
	 * @param mixed  $newValue
	 * @param mixed  $oldValue
	 * @param string $key
	 * @return mixed
	 */
	public function blockSettingsNetworkSaves( $newValue, $oldValue, $key ) {
		return $this->blockOptionsSaves( $newValue, $key, $oldValue );
	}

	/**
	 * Need to always re-test isPluginAdmin() because there's a dynamic filter in there to
	 * permit saving by the plugin itself.
	 *
	 * Right before a plugin option is due to update it will check that we have permissions to do so
	 * and if not, will * revert the option to save to the previous one.
	 * @param mixed  $newValue
	 * @param string $key
	 * @param mixed  $oldValue
	 * @return mixed
	 */
	public function blockOptionsSaves( $newValue, $key, $oldValue ) {

		if ( !self::con()->isPluginAdmin() ) {
			if ( \in_array( $key, self::con()->comps->opts_lookup->getSecAdminWpOptionsToRestrict() ) || $this->isPluginOption( $key ) ) {
				$newValue = $oldValue;
			}
		}

		return $newValue;
	}

	private function isPluginOption( string $key ) :bool {
		return $key === $this->settingsKey();
	}

	private function settingsKey() :string {
		return self::con()->prefix( 'opts_all', '_' );
	}
}