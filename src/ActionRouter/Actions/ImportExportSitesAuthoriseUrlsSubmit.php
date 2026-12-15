<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\{
	ExternalEntryGuard,
	RequestFields
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\SecurityAdminRequired;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;

class ImportExportSitesAuthoriseUrlsSubmit extends BaseAction {

	use SecurityAdminRequired;

	public const SLUG = 'importexport_sites_authorise_urls_submit';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$activeClientCountBefore = 0;
		try {
			$formData = $this->fields()->array( 'form_data', [] );
			if ( empty( $formData ) ) {
				throw new \RuntimeException( __( 'No data. Please retry', 'wp-simple-firewall' ) );
			}
			$form = new RequestFields( $formData );
			if ( $form->string( 'confirm', '' ) !== 'Y' ) {
				throw new \RuntimeException( __( 'Please check the box to confirm this action', 'wp-simple-firewall' ) );
			}

			$activeClientCountBefore = ( new SiteRepository() )->countActiveRows();
			$sendInvites = $form->string( 'send_invites', 'Y' ) === 'Y';
			$result = self::con()->comps->import_export->authoriseUrlsForSyncSites(
				\preg_split( '#\R#', $form->string( 'urls', '' ) ) ?: [],
				$sendInvites
			);

			foreach ( $result[ 'authorised_urls' ] as $url ) {
				self::con()->comps->events->fireEvent(
					'whitelist_site_added',
					[ 'audit_params' => [ 'site' => $url ] ]
				);
			}

			$message = $result[ 'authorised_count' ] > 0
				? sprintf(
					/* translators: %s: number of URLs */
					_n(
						'%s site added.',
						'%s sites added.',
						$result[ 'authorised_count' ],
						'wp-simple-firewall'
					),
					$result[ 'authorised_count' ]
				)
				: __( 'No new sites were added.', 'wp-simple-firewall' );
			if ( $sendInvites && $result[ 'authorised_count' ] > 0 ) {
				$message .= ' '.__( 'Invitations queued for new sites.', 'wp-simple-firewall' );
			}
			if ( $result[ 'already_authorised_count' ] > 0 ) {
				$message .= ' '.sprintf(
					/* translators: %s: number of URLs */
					_n(
						'%s site was already on the list.',
						'%s sites were already on the list.',
						$result[ 'already_authorised_count' ],
						'wp-simple-firewall'
					),
					$result[ 'already_authorised_count' ]
				);
			}
			$success = true;
		}
		catch ( \Throwable $e ) {
			$result = [
				'authorised_urls'          => [],
				'already_authorised_urls'  => [],
				'authorised_count'         => 0,
				'already_authorised_count' => 0,
				'total_count'              => 0,
			];
			$message = $e->getMessage();
			$success = false;
		}

		$this->response()->setPayload( \array_merge( [
			'page_reload' => $success && $result[ 'authorised_count' ] > 0 && $activeClientCountBefore === 0,
			'message'     => $message,
		], $result ) )->setPayloadSuccess( $success );
	}
}
