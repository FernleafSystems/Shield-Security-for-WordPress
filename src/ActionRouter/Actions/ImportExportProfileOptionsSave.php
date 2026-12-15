<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\ResolveSubmittedOptionValues;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportProfiles\Ops\Record as ProfileRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\ProfileRepository;

class ImportExportProfileOptionsSave extends BaseAction {

	public const SLUG = 'importexport_profile_options_save';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$success = false;

		try {
			if ( !self::con()->isPluginAdmin() || !self::con()->comps->import_export->isSyncAvailable() ) {
				throw new \Exception();
			}

			$repo = new ProfileRepository();
			$profile = $repo->defaultProfile();
			if ( !( $profile instanceof ProfileRecord ) ) {
				throw new \Exception();
			}

			$form = $this->formParams();
			if ( empty( $form[ 'all_opts_keys' ] ) ) {
				throw new \Exception();
			}

			$resolved = ( new ResolveSubmittedOptionValues() )->resolve( $form );
			$success = $repo->saveOptionValues(
				$profile,
				$resolved[ 'values' ],
				( $form[ 'include_ip_rules' ] ?? '' ) === 'Y',
				( $form[ 'include_shortcuts' ] ?? '' ) === 'Y'
			);
		}
		catch ( \Throwable $e ) {
			$success = false;
		}

		$this->response()->setPayload( [
			'html'            => '',
			'page_reload'     => false,
			'share_shortcuts' => $success && self::con()->comps->import_export->sharesSidebarShortcuts(),
			'message'         => $success
				? __( 'Import/Export profile updated successfully.', 'wp-simple-firewall' )
				: __( 'Failed to update Import/Export profile.', 'wp-simple-firewall' ),
		] )->setPayloadSuccess( $success );
	}
}
