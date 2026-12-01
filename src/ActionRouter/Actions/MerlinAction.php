<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SetupGuideState;

class MerlinAction extends BaseAction {

	public const SLUG = 'merlin_action';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$form = $this->formParams();
		try {
			$response = self::con()->comps->wizards->processFormSubmit( $form );
			$success = $response->success;
			$msg = $response->getRelevantMsg();
		}
		catch ( \Exception $e ) {
			$success = false;
			$msg = $e->getMessage();
		}

		// The setup guide and the wizard share these steps, so a completed step counts in both. A form that was
		// processed named its step. A step left waiting, such as for an emailed link, isn't complete yet.
		$isWaiting = $response->data[ 'step_waiting' ] ?? false;
		if ( $success && !$isWaiting ) {
			( new SetupGuideState() )->markDone( $form[ 'step_slug' ] );
		}

		$this->response()->setPayload( [
			'message'      => $msg,
			'page_reload'  => $response->data[ 'page_reload' ] ?? false,
			'redirect_url' => $response->data[ 'redirect_url' ] ?? '',
			'step_waiting' => $isWaiting,
			'show_toast'   => true,
		] )->setPayloadSuccess( $success );
	}
}
