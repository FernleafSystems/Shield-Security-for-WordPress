<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Services\Services;

class PluginImportExport_HandshakeConfirm extends PluginImportExport_Base {

	public const SLUG = 'importexport_handshake';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_ORDINARY => ExternalEntryGuard::PROOF_NONE,
		];
	}

	/**
	 * The import ID authorises exports, so the master sends only its hash. The address it calls may be plain http.
	 */
	public static function IdHash( string $importId ) :string {
		return \hash( 'sha256', $importId );
	}

	/**
	 * The master asks whether this site is pulling from it right now, with the hash of the import ID the pull carries
	 * (masters before 22.5.3 send none). Only a site that is answers. Any other request gets the site's ordinary page,
	 * so it tells no one which plugins the site runs.
	 */
	protected function exec() {
		$opts = self::con()->opts;
		$idHash = $this->fields()->string( 'id_hash', '' );
		if ( Services::Request()->ts() < $opts->optGet( 'importexport_handshake_expires_at' )
			 && ( $idHash === '' || \hash_equals( self::IdHash( (string)$opts->optGet( 'import_id' ) ), $idHash ) ) ) {
			\wp_send_json( [ 'success' => true ] );
		}
		$this->response()->setPayload()->setPayloadSuccess( false );
	}
}
