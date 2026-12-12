<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\ProfileRepository;

class ImportExportProfileCopyFromMaster extends BaseAction {

	use Traits\SecurityAdminRequired;

	public const SLUG = 'importexport_profile_copy_from_master';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$success = false;
		$message = __( 'Failed to copy master configuration to sync profile.', 'wp-simple-firewall' );

		try {
			$success = self::con()->comps->import_export->isSyncAvailable()
					   && ( new ProfileRepository() )->copyCurrentSiteConfigToDefaultProfile();
			if ( $success ) {
				$message = __( 'Sync profile copied from master configuration. Reloading...', 'wp-simple-firewall' );
			}
		}
		catch ( \Throwable $e ) {
		}

		$this->response()->setPayload( [
			'message'     => $message,
			'page_reload' => $success,
		] )->setPayloadSuccess( $success );
	}
}
