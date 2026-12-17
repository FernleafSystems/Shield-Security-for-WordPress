<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginImportExport_HandshakeConfirm;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportSites\Ops\Handler as ImportExportSitesDB;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportSites\Ops\Record as ImportExportSiteRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\LoadIpRules;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcuts;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\{
	HttpOutcome,
	ObservationStore,
	SyncObservation
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\ProfileRepository;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportProfiles\Ops\Record as ImportExportProfileRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\ScopedTargetHostRequest;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SyncSiteUrlValidator;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\URL;

class Export {

	use PluginControllerConsumer;

	private const VERIFY_OK = 'ok';
	private const VERIFY_FAILED = 'failed';
	/**
	 * Well within the time a pulling site on 22.5.3 or later waits for its export (Import::EXPORT_REQUEST_TIMEOUT).
	 * Earlier versions wait WordPress's default 5 seconds; for them the import ID kept on confirmation lets the next
	 * pull skip this callback.
	 */
	private const HANDSHAKE_TIMEOUT = 10;

	/**
	 * @param array{url?:string,id?:string,network?:string,secret?:string} $params the export request's data, already
	 *                                                                           checked as text by the caller
	 */
	public function run( string $method, array $params ) {
		try {
			if ( $method === 'json' ) {
				$this->toJson( $params );
			}
		}
		catch ( \Exception $e ) {
		}
	}

	/**
	 * @param array{url?:string,id?:string,network?:string,secret?:string} $params
	 */
	public function toJson( array $params ) :void {
		$ieCon = self::con()->comps->import_export;
		if ( !$ieCon->isSyncEnabled() ) {
			return;
		}

		$evt = self::con()->comps->events;
		$success = false;
		$data = [];

		$repo = new SiteRepository();
		try {
			$repo->ensureLegacyImported( false );
		}
		catch ( \Throwable $e ) {
		}

		$url = ( new SyncSiteUrlValidator() )->canonicalize( $params[ 'url' ] ?? '' );
		$id = $params[ 'id' ] ?? '';
		$networkOpt = empty( $url ) ? '' : ( $params[ 'network' ] ?? '' );
		$verification = $this->verifyUrl( $repo, $url, $id, $params[ 'secret' ] ?? '' );

		if ( $verification[ 'status' ] !== self::VERIFY_OK ) {
			return;
		}

		$row = $verification[ 'row' ];
		$operationRow = $row;
		if ( $verification[ 'secret' ] && !$operationRow instanceof ImportExportSiteRecord ) {
			$operationRow = $repo->findByUrlOrAlias( $url );
			// verifyUrl records the request of a pull it checks; a pull with the secret key isn't checked there.
			if ( $operationRow instanceof ImportExportSiteRecord ) {
				$repo->recordExportRequested( $operationRow );
			}
		}
		$diagnosticRow = $row;

		try {
			$code = 0;
			$data = $this->getExportDataForProfile( ( new ProfileRepository() )->profileForSite( $operationRow ) );
			$success = true;
			$msg = 'Options Exported Successfully';

			$evt->fireEvent(
				'options_exported',
				[ 'audit_params' => [ 'site' => $url ] ]
			);

			if ( $networkOpt === 'Y' ) {
				$enrolledRow = $ieCon->addSyncSiteExportUrl( $url, $id );
				if ( $enrolledRow instanceof ImportExportSiteRecord ) {
					$operationRow = $enrolledRow;
					$diagnosticRow = $enrolledRow;
				}
			}

			if ( $operationRow instanceof ImportExportSiteRecord ) {
				$repo->recordExportSuccess( $operationRow, ImportExportSitesDB::EXPORT_RESULT_SUCCESS, $id );
				$repo->adoptUrl( $operationRow, $url );
			}
			if ( $diagnosticRow instanceof ImportExportSiteRecord ) {
				$this->saveRowObservation( $repo, $diagnosticRow, SyncObservation::PHASE_EXPORT,
					SyncObservation::RESULT_EXPORT_SERVED, SyncObservation::VERIFICATION_ESTABLISHED );
			}

			if ( $networkOpt === 'Y' ) {
				$evt->fireEvent(
					'whitelist_site_added',
					[ 'audit_params' => [ 'site' => $url ] ]
				);
			}
			elseif ( !empty( $networkOpt ) ) {
				$ieCon->removeSyncSiteExportUrl( $url );
				$evt->fireEvent(
					'whitelist_site_removed',
					[ 'audit_params' => [ 'site' => $url ] ]
				);
			}
		}
		catch ( \Throwable $e ) {
			$code = 4;
			$success = false;
			$data = [];
			$msg = 'Unable to prepare settings.';
			$repo->recordExportFailure( $url, ImportExportSitesDB::EXPORT_RESULT_EXCEPTION, $e->getMessage() );
			if ( $diagnosticRow instanceof ImportExportSiteRecord ) {
				$this->saveRowObservation( $repo, $diagnosticRow, SyncObservation::PHASE_EXPORT,
					SyncObservation::RESULT_EXPORT_EXCEPTION,
					SyncObservation::VERIFICATION_ESTABLISHED,
					[ 'error_category' => SyncObservation::ERROR_REMOTE_EXPORT_EXCEPTION ]
				);
			}
		}

		if ( !\defined( 'DONOTCACHEPAGE' ) ) {
			\define( 'DONOTCACHEPAGE', true );
		}
		if ( !\headers_sent() ) {
			nocache_headers();
			// Older WordPress versions omit no-store on anonymous requests.
			\header( 'Cache-Control: no-store, private, no-cache, must-revalidate, max-age=0' );
		}
		wp_send_json( [
			'success' => $success,
			'code'    => $code,
			'message' => $msg,
			'data'    => $data,
		], $success ? 200 : 500 );
	}

	/**
	 * @return string[]
	 * @throws \Exception
	 */
	public function toStandardArray() :array {
		if ( !self::con()->caps->canImportExportFile() ) {
			throw new \Exception( __( 'Import/export by file is not available on this plan.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: the file download action returns it as JSON text.
		}
		$export = \wp_json_encode( $this->getExportData() );
		return [
			'# Site URL: '.Services::WpGeneral()->getHomeUrl(),
			'# Export Date: '.Services::WpGeneral()->getTimeStringForDisplay(),
			'# Hash: '.\hash( 'sha1', $export ),
			$export
		];
	}

	/**
	 * @throws \Exception
	 */
	public function toFile() :array {
		return [
			'name'    => sprintf( 'shieldexport-%s-%s.json',
				Services::Data()->urlStripSchema( Services::WpGeneral()->getHomeUrl() ),
				gmdate( 'Ymd_His' )
			),
			'content' => \implode( "\n", $this->toStandardArray() )
		];
	}

	public function getExportData() :array {
		return $this->buildExportData( $this->getFullTransferableOptionsExport(), true );
	}

	public function getExportDataForProfile( ?ImportExportProfileRecord $profile ) :array {
		if ( !$profile instanceof ImportExportProfileRecord ) {
			throw new \RuntimeException( 'Sync profile unavailable.' );
		}
		$config = ( new ProfileRepository() )->exportForProfile( $profile );
		$data = $this->buildExportData( $config[ 'options' ], $config[ 'include_ip_rules' ] );
		// An explicit empty list withdraws previously shared shortcuts on the next sync.
		$data[ 'sidebar_shortcuts' ] = $config[ 'include_shortcuts' ] ? ( new SidebarShortcuts() )->local() : [];
		return $data;
	}

	private function buildExportData( array $options, bool $includeIpRules ) :array {
		$all = [
			'site_url'      => Services::WpGeneral()->getHomeUrl(),
			'exported_at'   => Services::Request()->ts(),
			'exported_date' => (string)\wp_date( 'c', Services::Request()->ts() ),
			'slug'          => 'wp-simple-firewall',
			'version'       => self::con()->cfg->version(),
			'options'       => $options,
		];

		if ( apply_filters( 'shield/export_include_ip_rules', $includeIpRules ) && $includeIpRules ) {
			$loader = new LoadIpRules();
			$loader->wheres = [
				sprintf( "`ir`.`type`='%s'", self::con()->db_con->ip_rules::T_MANUAL_BYPASS ),
				"`ir`.`can_export`='1'"
			];
			$loader->limit = 100;

			$all[ 'ip_rules' ] = \array_map(
				function ( $rule ) {
					return [
						'ip'    => $rule->ipAsSubnetRange(),
						'label' => $rule->label,
						'type'  => $rule->type,
					];
				},
				$loader->select()
			);
		}

		return $all;
	}

	public function getFullTransferableOptionsExport() :array {
		$all = [];
		foreach ( self::con()->cfg->configuration->transferableOptions() as $optKey => $optDef ) {
			$all[ $optKey ] = self::con()->opts->optGet( $optKey );
		}
		return $all;
	}

	/**
	 * Kept for code from the previous release still running during an in-place upgrade. Options import exclusions only
	 * protect settings from imports, so exports no longer leave them out.
	 * @deprecated 22.5.3 Use getFullTransferableOptionsExport().
	 */
	public function getRawOptionsExport() :array {
		return $this->getFullTransferableOptionsExport();
	}

	/**
	 * A secret key proves the request on its own. Otherwise the site must be one of the master's client sites and send
	 * its import ID. A site that has connected before must send the ID stored then; a site that hasn't (new, re-added
	 * or reset with Repair connection) proves itself by confirming, at the address it was added under, that it's
	 * pulling right now with that ID, which is then stored.
	 *
	 * @return array{status:string,row:?ImportExportSiteRecord,secret:bool}
	 */
	private function verifyUrl( SiteRepository $repo, string $url, string $id, string $secret ) :array {
		if ( empty( $url ) ) {
			$this->saveUnassociatedObservation( SyncObservation::RESULT_INVALID_CLAIMED_URL );
			return $this->verifyResult( self::VERIFY_FAILED );
		}

		if ( self::con()->comps->import_export->verifySecretKey( $secret ) ) {
			return $this->verifyResult( self::VERIFY_OK, null, true );
		}

		$row = $repo->findByUrlOrAlias( $url );
		if ( !$row instanceof ImportExportSiteRecord ) {
			$this->saveUnassociatedObservation( SyncObservation::RESULT_NO_AUTHORIZED_ROW );
			return $this->verifyResult( self::VERIFY_FAILED, $row );
		}
		// Recorded on arrival, so a pull that's refused, or cut off during the handshake, still shows it was made.
		$repo->recordExportRequested( $row );
		if ( !$this->syncSiteRowAllowsExportTrust( $row, $url ) ) {
			$this->saveRowObservation( $repo, $row, SyncObservation::PHASE_VERIFICATION,
				SyncObservation::RESULT_TRUSTED_TARGET_VALIDATION_FAILED,
				SyncObservation::VERIFICATION_FAILED
			);
			return $this->verifyResult( self::VERIFY_FAILED, $row );
		}

		if ( $id === '' ) {
			$this->saveRowObservation( $repo, $row, SyncObservation::PHASE_VERIFICATION,
				SyncObservation::RESULT_MISSING_ID,
				SyncObservation::VERIFICATION_FAILED
			);
			return $this->verifyResult( self::VERIFY_FAILED, $row );
		}
		if ( $row->import_id !== '' ) {
			if ( !\hash_equals( $row->import_id, $id ) ) {
				$this->saveRowObservation( $repo, $row, SyncObservation::PHASE_VERIFICATION,
					SyncObservation::RESULT_MISMATCHED_ID,
					SyncObservation::VERIFICATION_FAILED
				);
				return $this->verifyResult( self::VERIFY_FAILED, $row );
			}
			$this->saveRowObservation( $repo, $row, SyncObservation::PHASE_VERIFICATION,
				SyncObservation::RESULT_VERIFICATION_PASSED,
				SyncObservation::VERIFICATION_ESTABLISHED
			);
			return $this->verifyResult( self::VERIFY_OK, $row );
		}

		try {
			$callbackUrl = ( new SyncSiteUrlValidator() )->validateTrustedSyncUrl( $row->url );
		}
		catch ( \InvalidArgumentException $e ) {
			$this->saveRowObservation( $repo, $row, SyncObservation::PHASE_VERIFICATION,
				SyncObservation::RESULT_TRUSTED_TARGET_VALIDATION_FAILED,
				SyncObservation::VERIFICATION_FAILED
			);
			return $this->verifyResult( self::VERIFY_FAILED, $row );
		}

		$handshake = $this->handshake( $callbackUrl, $id );
		$this->saveRowObservation( $repo, $row, SyncObservation::PHASE_VERIFICATION,
			$handshake[ 'result' ],
			$handshake[ 'verified' ]
				? SyncObservation::VERIFICATION_ESTABLISHED
				: SyncObservation::VERIFICATION_FAILED,
			$handshake[ 'fields' ]
		);
		if ( !$handshake[ 'verified' ] ) {
			return $this->verifyResult( self::VERIFY_FAILED, $row );
		}
		$repo->recordConfirmedImportId( $row, $id );
		return $this->verifyResult( self::VERIFY_OK, $row );
	}

	/**
	 * @return array{status:string,row:?ImportExportSiteRecord,secret:bool}
	 */
	private function verifyResult( string $status, ?ImportExportSiteRecord $row = null, bool $secret = false ) :array {
		return [
			'status' => $status,
			'row'    => $row,
			'secret' => $secret,
		];
	}

	private function syncSiteRowAllowsExportTrust( ImportExportSiteRecord $row, string $url ) :bool {
		if ( $row->source !== ImportExportSitesDB::SOURCE_MANUAL ) {
			return true;
		}

		try {
			( new SyncSiteUrlValidator() )->validateTrustedSyncUrl( $url );
			return true;
		}
		catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * @return array{verified:bool,result:string,fields:array}
	 */
	private function handshake( string $url, string $id ) :array {
		$targetUrl = URL::Build( $url, ActionData::Build( PluginImportExport_HandshakeConfirm::class, false, [
			'id_hash' => PluginImportExport_HandshakeConfirm::IdHash( $id ),
		], true ) );
		$request = static function () use ( $targetUrl ) :HttpOutcome {
			$http = Services::HttpRequest();
			$body = $http->getContent( $targetUrl, [
				'timeout'            => self::HANDSHAKE_TIMEOUT,
				'reject_unsafe_urls' => true,
			] );
			return HttpOutcome::fromRequest( $body, $http );
		};
		$outcome = ( new ScopedTargetHostRequest() )->run( $targetUrl, $request );
		if ( !$outcome->hasResponse() ) {
			return [
				'verified' => false,
				'result'   => SyncObservation::RESULT_CALLBACK_TRANSPORT_FAILURE,
				'fields'   => $outcome->observationFields(),
			];
		}
		$dec = @\json_decode( $outcome->body(), true );
		if ( !\is_array( $dec ) ) {
			return [
				'verified' => false,
				'result'   => SyncObservation::RESULT_CALLBACK_INVALID_RESPONSE,
				'fields'   => $outcome->observationFields(),
			];
		}
		$verified = isset( $dec[ 'success' ] ) && $dec[ 'success' ] === true;
		return [
			'verified' => $verified,
			'result'   => $verified
				? SyncObservation::RESULT_VERIFICATION_PASSED
				: SyncObservation::RESULT_CALLBACK_DID_NOT_CONFIRM,
			'fields'   => $outcome->observationFields(),
		];
	}

	private function saveRowObservation(
		SiteRepository $repo,
		ImportExportSiteRecord $row,
		string $phase,
		string $result,
		string $verification,
		array $optional = []
	) :void {
		$observation = SyncObservation::create( Services::Request()->ts(), $phase, $result, $verification, $optional );
		if ( $observation !== null ) {
			$repo->saveObservation( $row, $phase, $observation );
		}
	}

	private function saveUnassociatedObservation( string $result ) :void {
		$observation = SyncObservation::create(
			Services::Request()->ts(),
			SyncObservation::PHASE_VERIFICATION,
			$result,
			SyncObservation::VERIFICATION_FAILED
		);
		if ( $observation !== null ) {
			( new ObservationStore() )->saveUnassociatedRejection( $observation );
		}
	}
}
