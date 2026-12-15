<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Import;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\ObservationPresenter;

class PluginImportFromSite extends BaseAction {

	public const SLUG = 'import_from_site';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$formParams = \array_merge( [
			'confirm'             => 'N',
			'trust'               => 'N',
			'ShieldNetwork'       => 'NC',
			'MasterSiteUrl'       => '',
			'MasterSiteSecretKey' => '',
		], $this->formParams() );

		if ( $formParams[ 'confirm' ] !== 'Y' || $formParams[ 'trust' ] !== 'Y' ) {
			$success = false;
			$msg = __( 'Confirm both that you trust this master site and that it can overwrite your settings.', 'wp-simple-firewall' );
		}
		else {
			$doNetwork = ( $formParams[ 'ShieldNetwork' ] === 'Y' ) ? true : ( ( $formParams[ 'ShieldNetwork' ] === 'N' ) ? false : null );
			$import = new Import();
			try {
				$import->fromSite(
					(string)$formParams[ 'MasterSiteUrl' ],
					(string)$formParams[ 'MasterSiteSecretKey' ],
					$doNetwork
				);
				$success = true;
				$msg = __( 'Options imported successfully', 'wp-simple-firewall' );
			}
			catch ( \Exception $e ) {
				$success = false;
				$msg = ( new ObservationPresenter() )->failureMessage( $import->latestObservation(), $e->getMessage() );
			}
		}

		$this->response()->setPayload( [
			'message'     => $msg,
			'page_reload' => $success,
		] )->setPayloadSuccess( $success );
	}
}
