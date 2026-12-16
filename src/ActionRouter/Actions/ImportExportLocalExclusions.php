<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\ProfileOptionsCatalog;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\OptsHandler;

class ImportExportLocalExclusions extends BaseAction {

	use Traits\SecurityAdminRequired;

	public const SLUG = 'importexport_local_exclusions';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$con = self::con();
		$status = $this->fields()->string( 'status', '' );
		$keys = \explode( ',', $this->fields()->string( 'keys', '' ) );
		$success = false;
		if ( $con->isPluginAdmin() && $con->comps->import_export->isSyncEnabled()
			 && \in_array( $status, [ 'include', 'exclude' ], true )
			 && empty( \array_diff( $keys, ( new ProfileOptionsCatalog() )->profileableKeys() ) ) ) {
			// Keep any existing exclusions outside the network settings catalog, including legacy file exclusions.
			$excluded = $con->comps->opts_lookup->getXferExcluded();
			$excluded = \array_values( $status === 'exclude'
				? \array_unique( \array_merge( $excluded, $keys ) )
				: \array_diff( $excluded, $keys ) );
			$con->opts->optSet( 'xfer_excluded', $excluded )->store();
			// The current handler has the proposed value in memory even if WordPress rejected the write.
			$success = ( new OptsHandler() )->optGet( 'xfer_excluded' ) === $excluded;
		}

		$this->response()->setPayload( [
			'page_reload' => false,
			'message'     => $success
				? __( 'Options import exclusions saved for this site.', 'wp-simple-firewall' )
				: __( 'Could not save options import exclusions for this site.', 'wp-simple-firewall' ),
		] )->setPayloadSuccess( $success );
	}
}
