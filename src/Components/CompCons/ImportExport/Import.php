<?php

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\AlertPreferences;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginImportExport_Export;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\Ops\Handler as IpRulesDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules\AddRule;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SetupGuideState;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SidebarShortcuts;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\HttpOutcome;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\ObservationStore;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\SyncObservation;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\ProfileOptionsCatalog;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\ScopedTargetHostRequest;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SyncSiteUrlValidator;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

class Import {

	use PluginControllerConsumer;

	public const REQUEST_SAFETY_LEGACY_PRIVATE_ALLOWED = 'legacy_private_allowed';
	public const REQUEST_SAFETY_PUBLIC_ONLY = 'public_only';
	public const REQUEST_SAFETY_TRUSTED_SYNC = 'trusted_sync';
	/**
	 * The master may call this site back to confirm the pull before it builds the export, so it needs longer than
	 * WordPress's default 5 seconds.
	 */
	public const EXPORT_REQUEST_TIMEOUT = 20;

	private ?array $latestObservation = null;

	public function latestObservation() :?array {
		return $this->latestObservation;
	}

	/**
	 * @throws \Exception
	 */
	public function fromFile( string $path, bool $delete = true ) {
		if ( !self::con()->caps->canImportExportFile() ) {
			throw new \Exception( __( 'Import/export by file is not available on this plan.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: shown as text by the import AJAX action and WP-CLI; the flag-file import ignores it.
		}
		$FS = Services::WpFs();

		if ( !$FS->isAccessibleFile( $path ) ) {
			throw new \Exception( "The import file specified isn't a valid file." );
		}

		$content = $FS->getFileContent( $path );
		if ( $delete ) {
			$FS->deleteFile( $path );
			if ( $FS->exists( $path ) ) {
				throw new \Exception( __( 'Not importing a file that cannot be deleted', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: shown as text by the import AJAX action and WP-CLI; the flag-file import ignores it.
			}
		}

		if ( empty( $content ) ) {
			throw new \Exception( __( 'Import file was empty', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: shown as text by the import AJAX action and WP-CLI; the flag-file import ignores it.
		}

		{//filter any comment lines
			$parts = \array_filter(
				\array_map( '\trim', \explode( "\n", $content ) ),
				function ( $line ) {
					return \str_starts_with( $line, '{' );
				}
			);
			if ( empty( $parts ) ) {
				throw new \Exception( __( 'Options data could not be found in uploaded file', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: shown as text by the import AJAX action and WP-CLI; the flag-file import ignores it.
			}
		}
		{//parse the options json
			$data = @\json_decode( \array_shift( $parts ), true );
			if ( empty( $data ) || !\is_array( $data ) ) {
				throw new \Exception( __( "Options data in the file wasn't of the correct format.", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: shown as text by the import AJAX action and WP-CLI; the flag-file import ignores it.
			}
		}

		$this->applyDataImport( $this->normaliseImportData( $data ), __( 'import file', 'wp-simple-firewall' ) );
	}

	/**
	 * @throws \Exception
	 */
	public function fromFileUpload( array $form ) {
		if ( !self::con()->isPluginAdmin() ) {
			throw new \Exception( __( 'Not currently logged-in as security admin.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: only the file upload import action reaches these checks, and its AJAX response shows the message as text.
		}
		if ( ( $form[ 'confirm' ] ?? '' ) !== 'Y' ) {
			throw new \Exception( __( 'Please check the box to confirm.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: only the file upload import action reaches these checks, and its AJAX response shows the message as text.
		}

		$FS = Services::WpFs();
		$upload = $_FILES[ 'import_file' ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The action router verifies the nonce before this runs, and only a security admin gets here; the upload fields used below are validated, and the original filename and type aren't used.
		if ( !\is_array( $upload )
			 || !\is_string( $upload[ 'tmp_name' ] ?? null )
			 || \trim( $upload[ 'tmp_name' ] ) === '' ) {
			throw new \Exception( __( 'Please select a file to upload', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: only the file upload import action reaches these checks, and its AJAX response shows the message as text.
		}
		$path = $upload[ 'tmp_name' ];

		if ( !\is_int( $upload[ 'error' ] ?? null )
			 || $upload[ 'error' ] !== UPLOAD_ERR_OK
			 || !\is_int( $upload[ 'size' ] ?? null )
			 || $upload[ 'size' ] < 0
			 || !$FS->isAccessibleFile( $path ) ) {
			throw new \Exception( __( 'Uploading of file failed', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: only the file upload import action reaches these checks, and its AJAX response shows the message as text.
		}

		if ( $upload[ 'size' ] === 0 || filesize( $path ) === 0 ) {
			throw new \Exception( __( "The file appears to be empty or couldn't be uploaded properly", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: only the file upload import action reaches these checks, and its AJAX response shows the message as text.
		}

		$this->fromFile( $path );
	}

	public function autoImportFromMaster() {
		try {
			$this->fromSite();
		}
		catch ( \Exception $e ) {
		}
	}

	/**
	 * @throws \Exception
	 */
	public function fromSite(
		string $masterURL = '',
		string $secretKey = '',
		?bool $enableNetwork = null,
		string $requestSafety = self::REQUEST_SAFETY_LEGACY_PRIVATE_ALLOWED
	) :void {
		$this->latestObservation = null;
		$con = self::con();
		if ( !$con->comps->import_export->isSyncAvailable() ) {
			throw new \Exception( __( 'Import/export sync is not available on this plan.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: shown as text by the import AJAX actions and WP-CLI; the daily auto-import ignores it.
		}
		$optsCon = $con->opts;
		$originalImportExportEnabled = (string)$optsCon->optGet( 'importexport_enable' );
		try {
			$requestSafety = $this->normaliseRequestSafety( $requestSafety );

			if ( empty( $masterURL ) ) {
				$masterURL = $con->comps->import_export->getImportExportMasterImportUrl();
				if ( empty( $masterURL ) ) {
					throw new \Exception( "No Master Site URL provided.", 4 );
				}
			}

			$secretKey = sanitize_key( $secretKey );

			if ( !empty( $secretKey ) && \strlen( $secretKey ) !== 40 ) {
				throw new \Exception( "Secret key isn't of the correct format", 2 );
			}

			$masterURL = $this->validateMasterUrlForImport( $masterURL, $requestSafety );
		}
		catch ( \Throwable $e ) {
			$this->recordObservation( SyncObservation::RESULT_LOCAL_INPUT_VALIDATION_FAILED );
			throw $e;
		}

		$canonicalMasterURL = ( new SyncSiteUrlValidator() )->canonicalize( $masterURL );

		try {
			// Begin the handshake process.
			$optsCon->optSet(
				'importexport_handshake_expires_at',
				Services::Request()->ts() + 20*\MINUTE_IN_SECONDS
			);

			$optsCon->store();

			// Don't send the network setup request if it's the cron.
			$data = [
				'url'    => Services::WpGeneral()->getHomeUrl(),
				'id'     => $this->getImportID(),
				'method' => 'json',
			];
			if ( !empty( $secretKey ) ) {
				$data[ 'secret' ] = $secretKey;
			}
			if ( !\is_null( $enableNetwork ) && !Services::WpGeneral()->isCron() ) {
				$data[ 'network' ] = $enableNetwork ? 'Y' : 'N';
			}

			// Bust caches on the target export site
			$data[ 'uniq' ] = wp_generate_password( 4, false );
		}
		catch ( \Throwable $e ) {
			$this->recordObservation( SyncObservation::RESULT_LOCAL_IMPORT_EXCEPTION, $canonicalMasterURL );
			throw $e;
		}

		{ // Send the export request
			try {
				$targetExportURL = $con->plugin_urls->noncedPluginAction(
					PluginImportExport_Export::class,
					$masterURL,
					$data
				);
			}
			catch ( \Throwable $e ) {
				$this->recordObservation( SyncObservation::RESULT_LOCAL_IMPORT_EXCEPTION, $canonicalMasterURL );
				throw $e;
			}

			try {
				$outcome = $this->fetchExportOutcome( $targetExportURL, $requestSafety );
			}
			catch ( \Throwable $e ) {
				$this->recordObservation( SyncObservation::RESULT_TRANSPORT_FAILURE, $canonicalMasterURL );
				throw $e;
			}
			finally {
				// The master asks this site to confirm the pull while it's in progress, and not after.
				$optsCon->optSet( 'importexport_handshake_expires_at', 0 )->store();
			}

			if ( !$outcome->hasResponse() ) {
				$this->recordObservation( SyncObservation::RESULT_TRANSPORT_FAILURE, $canonicalMasterURL, $outcome );
				throw new \Exception( "Request failed as we couldn't parse the response.", 5 );
			}
			if ( $outcome->body() === '' ) {
				$this->recordObservation( SyncObservation::RESULT_EMPTY_RESPONSE, $canonicalMasterURL, $outcome );
				throw new \Exception( "Request failed as we couldn't parse the response.", 5 );
			}

			$response = $this->decodeExportReply( $outcome->body() );
			if ( $response === null ) {
				$this->recordObservation( SyncObservation::RESULT_INVALID_RESPONSE, $canonicalMasterURL, $outcome );
				throw new \Exception( "Request failed as we couldn't parse the response.", 5 );
			}
		}

		if ( empty( $response[ 'success' ] ) ) {
			$optional = [];
			if ( ( $response[ 'code' ] ?? null ) === 3 ) {
				$optional[ 'error_category' ] = SyncObservation::ERROR_REMOTE_COOLDOWN;
			}
			elseif ( ( $response[ 'code' ] ?? null ) === 4 ) {
				$optional[ 'error_category' ] = SyncObservation::ERROR_REMOTE_EXPORT_EXCEPTION;
			}
			$this->recordObservation( SyncObservation::RESULT_PARSED_REJECTION, $canonicalMasterURL, $outcome, $optional );
			$message = $response[ 'message' ] ?? null;
			if ( !\is_string( $message ) || empty( $message ) ) {
				throw new \Exception( "Request failed with no error message from the source site.", 6 );
			}
			else {
				throw new \Exception( "The source site rejected the import request.", 7 );
			}
		}

		if ( empty( $response[ 'data' ] ) || !\is_array( $response[ 'data' ] ) ) {
			$this->recordObservation( SyncObservation::RESULT_INVALID_EXPORT_DATA, $canonicalMasterURL, $outcome );
			throw new \Exception( "Response data was empty", 8 );
		}

		try {
			$importData = $this->normaliseImportData( $response[ 'data' ] );
		}
		catch ( \Throwable $e ) {
			$this->recordObservation( SyncObservation::RESULT_INVALID_EXPORT_DATA, $canonicalMasterURL, $outcome );
			throw $e;
		}

		try {
			// Only an explicit one-time import with the master's secret can replace local firewall settings.
			if ( empty( $secretKey ) || $enableNetwork !== null || Services::WpGeneral()->isCron() ) {
				$importData[ 'options' ] = ProfileOptionsCatalog::withoutManualOnlyOptions( $importData[ 'options' ] );
			}
			// Only the local connection choice may change the master and its managed shortcuts.
			unset( $importData[ 'options' ][ 'importexport_masterurl' ] );
			$this->applyDataImport( $importData, $masterURL );

			$optsCon->optSet( 'importexport_enable', Services::WpGeneral()->isCron() ? $originalImportExportEnabled : 'Y' );

			// Restore local sync state after imported options have been applied.
			if ( $enableNetwork === true ) {
				$optsCon->optSet( 'importexport_masterurl', $masterURL );
				( new SetupGuideState() )->dismiss();
				$con->comps->events->fireEvent(
					'master_url_set',
					[ 'audit_params' => [ 'site' => $masterURL ] ]
				);
			}
			elseif ( $enableNetwork === false ) {
				$optsCon->optSet( 'importexport_masterurl', '' );
			}

			// Apply shortcuts only after the connection has been saved. Importing once from a different
			// site must not take ownership of the current master's list.
			$optsCon->store();
			if ( $optsCon->optGet( 'importexport_masterurl' ) === $masterURL ) {
				( new SidebarShortcuts() )->replaceSynced( $importData[ 'sidebar_shortcuts' ] );
			}
		}
		catch ( \Throwable $e ) {
			$this->recordObservation( SyncObservation::RESULT_LOCAL_IMPORT_EXCEPTION, $canonicalMasterURL, $outcome );
			throw $e;
		}

		$this->recordObservation( SyncObservation::RESULT_NETWORK_IMPORT_COMPLETED, $canonicalMasterURL, $outcome );
	}

	/**
	 * @param array{options:array,ip_rules:array<array>,sidebar_shortcuts:array} $data
	 */
	private function applyDataImport( array $data, string $source ) :void {
		$con = self::con();
		$opts = $con->opts;

		// Only what an export can contain: internal state, such as the firewall's compiled file path, is never imported.
		$importable = \array_diff_key(
			\array_intersect_key( $data[ 'options' ], $con->cfg->configuration->transferableOptions() ),
			\array_flip( $con->comps->opts_lookup->getXferExcluded() )
		);
		foreach ( $importable as $optKey => $value ) {
			$opts->optSet( $optKey, $value );
		}

		if ( $opts->hasChanges() ) {
			$con->comps->events->fireEvent(
				'options_imported',
				[ 'audit_params' => [ 'site' => $source ] ]
			);
		}

		$opts->store();

		if ( !empty( $data[ 'ip_rules' ] ) ) {
			$dbh = $con->db_con->ip_rules;
			$now = Services::Request()->ts();
			foreach ( $data[ 'ip_rules' ] as $rule ) {
				try {
					if ( ( $rule[ 'type' ] ?? '' ) === $dbh::T_MANUAL_BYPASS ) {
						( new AddRule() )
							->setIP( $rule[ 'ip' ] )
							->toManualWhitelist(
								sprintf( '%s- %s', __( 'Imported', 'wp-simple-firewall' ), $rule[ 'label' ] ),
								[
									'imported_at' => $now,
								]
							);
					}
				}
				catch ( \Exception $e ) {
				}
			}
		}
	}

	/**
	 * @return array{options:array,ip_rules:array<array>,sidebar_shortcuts:array}
	 * @throws \Exception
	 */
	private function normaliseImportData( array $data ) :array {
		$options = $data[ 'options' ] ?? [];
		$ipRules = $data[ 'ip_rules' ] ?? [];
		if ( !\is_array( $options ) ) {
			throw new \Exception( __( "Imported options weren't of the correct format.", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: shown as text by the import AJAX actions and WP-CLI; never printed as HTML.
		}
		if ( !\is_array( $ipRules ) ) {
			throw new \Exception( __( "Imported IP rules weren't of the correct format.", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: shown as text by the import AJAX actions and WP-CLI; never printed as HTML.
		}

		foreach ( $ipRules as $rule ) {
			if ( !\is_array( $rule ) ) {
				throw new \Exception( __( "An imported IP rule wasn't of the correct format.", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: shown as text by the import AJAX actions and WP-CLI; never printed as HTML.
			}
			if ( ( $rule[ 'type' ] ?? '' ) === IpRulesDB::T_MANUAL_BYPASS
				 && ( !\is_string( $rule[ 'ip' ] ?? null ) || !\is_string( $rule[ 'label' ] ?? null ) ) ) {
				throw new \Exception( __( "An imported manual whitelist rule wasn't of the correct format.", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: shown as text by the import AJAX actions and WP-CLI; never printed as HTML.
			}
		}

		$shortcuts = $data[ 'sidebar_shortcuts' ] ?? [];
		if ( !\is_array( $shortcuts ) ) {
			throw new \Exception( __( 'The imported sidebar shortcuts were invalid.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text import error.
		}

		// Older exports can contain their own exclusions. Only this site chooses which settings to keep.
		unset( $options[ 'xfer_excluded' ] );
		return [
			'options'           => AlertPreferences::migrate( $options ),
			'ip_rules'          => $ipRules,
			'sidebar_shortcuts' => $shortcuts,
		];
	}

	private function getImportID() :string {
		$id = self::con()->opts->optGet( 'import_id' );
		if ( empty( $id ) ) {
			$id = \bin2hex( \random_bytes( 8 ) );
			self::con()
				->opts
				->optSet( 'import_id', $id )
				->store();
		}
		return $id;
	}

	private function validateMasterUrlForImport( string $masterURL, string $requestSafety ) :string {
		if ( \in_array( $requestSafety, [ self::REQUEST_SAFETY_PUBLIC_ONLY, self::REQUEST_SAFETY_TRUSTED_SYNC ], true ) ) {
			try {
				$validator = new SyncSiteUrlValidator();
				return $requestSafety === self::REQUEST_SAFETY_PUBLIC_ONLY ?
					$validator->validatePublicOutbound( $masterURL )
					: $validator->validateTrustedSyncUrl( $masterURL );
			}
			catch ( \Throwable $e ) {
				throw new \Exception( $e->getMessage(), 4, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries the URL validator's message unchanged; the import AJAX actions and WP-CLI show it as text.
			}
		}

		// Ensure we have entries for 'scheme' and 'host'
		$urlParts = wp_parse_url( \strtolower( $masterURL ) );
		$hasParts = !empty( $urlParts )
					&& \count(
						   \array_filter( \array_intersect_key(
							   $urlParts,
							   \array_flip( [ 'scheme', 'host' ] )
						   ) )
					   ) === 2;

		if ( !$hasParts ) {
			throw new \Exception( "Master Site doesn't appear to be a valid URL.", 4 );
		}
		if ( !\preg_match( '#^https?$#', $urlParts[ 'scheme' ] ) ) {
			throw new \Exception( "Master Site URL doesn't contain 'http' or 'https'.", 4 );
		}
		$masterURL = Services::Data()->validateSimpleHttpUrl( $masterURL ); // final clean
		if ( empty( $masterURL ) ) {
			throw new \Exception( "Couldn't validate the URL.", 4 );
		}
		return $masterURL;
	}

	/**
	 * The master's reply to an export request, whether it serves or refuses it, is JSON carrying at least its
	 * result. A body that doesn't decode to that isn't the master's reply.
	 */
	private function decodeExportReply( string $body ) :?array {
		$reply = @\json_decode( $body, true );
		return \is_array( $reply ) && !empty( $reply ) ? $reply : null;
	}

	/**
	 * A request the master won't answer gets its ordinary page. An error reply that isn't the master's was written
	 * by something else, such as a firewall in front of it. WordPress names this site's address in its user agent,
	 * and such rules can match on it, so the request is made once more without the address.
	 */
	private function fetchExportOutcome( string $targetExportURL, string $requestSafety ) :HttpOutcome {
		$outcome = $this->requestExport( $targetExportURL, $requestSafety );
		if ( (int)$outcome->status() >= 400 && $this->decodeExportReply( $outcome->body() ) === null ) {
			$outcome = $this->requestExport( $targetExportURL, $requestSafety, [
				'user-agent' => 'WordPress/'.Services::WpGeneral()->getVersion(),
			] );
		}
		return $outcome;
	}

	private function requestExport( string $targetExportURL, string $requestSafety, array $args = [] ) :HttpOutcome {
		$http = Services::HttpRequest();
		$args[ 'timeout' ] = self::EXPORT_REQUEST_TIMEOUT;
		if ( $requestSafety === self::REQUEST_SAFETY_PUBLIC_ONLY ) {
			$body = $http->getContent( $targetExportURL, \array_merge( $args, [
				'reject_unsafe_urls' => true,
			] ) );
			return HttpOutcome::fromRequest( $body, $http );
		}
		if ( $requestSafety === self::REQUEST_SAFETY_TRUSTED_SYNC ) {
			$body = ( new ScopedTargetHostRequest() )->run(
				$targetExportURL,
				static fn() :string => $http->getContent( $targetExportURL, \array_merge( $args, [
					'reject_unsafe_urls' => true,
				] ) )
			);
			return HttpOutcome::fromRequest( $body, $http );
		}

		add_filter( 'http_request_host_is_external', '\__return_true', 11 );
		try {
			$body = $http->getContent( $targetExportURL, $args );
			return HttpOutcome::fromRequest( $body, $http );
		}
		finally {
			remove_filter( 'http_request_host_is_external', '\__return_true', 11 );
		}
	}

	private function recordObservation(
		string $result,
		string $canonicalMasterURL = '',
		?HttpOutcome $outcome = null,
		array $optional = []
	) :void {
		try {
			if ( $outcome !== null ) {
				$optional = \array_merge( $outcome->observationFields(), $optional );
			}
			if ( $canonicalMasterURL !== '' ) {
				$optional[ 'target_fingerprint' ] = SyncObservation::targetFingerprint( $canonicalMasterURL );
			}

			$observation = SyncObservation::create(
				Services::Request()->ts(),
				SyncObservation::PHASE_CLIENT_IMPORT,
				$result,
				SyncObservation::VERIFICATION_NOT_APPLICABLE,
				$optional
			);
			if ( $observation !== null ) {
				$this->latestObservation = $observation;
				( new ObservationStore() )->saveClientImport( $observation, Services::WpGeneral()->isCron() );
			}
		}
		catch ( \Throwable $e ) {
		}
	}

	private function normaliseRequestSafety( string $requestSafety ) :string {
		if ( \in_array(
			$requestSafety,
			[
				self::REQUEST_SAFETY_LEGACY_PRIVATE_ALLOWED,
				self::REQUEST_SAFETY_PUBLIC_ONLY,
				self::REQUEST_SAFETY_TRUSTED_SYNC,
			],
			true
		) ) {
			return $requestSafety;
		}

		throw new \InvalidArgumentException( 'Invalid import request safety mode.' );
	}
}
