<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ScanResultsDisplayOptions;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Store;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\{
	RetrieveItems,
	ScanResultsQueryBuilder,
	ScanResultsScopeResolver,
	WpContentFindings,
	WpContentFolders
};
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\Scans\BuildScanTableData;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Processing\RetrieveMalwareMalaiStatus;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;

class ScanResultsTableAction extends BaseAction {

	public const SLUG = 'scanresults_action';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		try {
			$subAction = $this->fields()->string( 'sub_action', '' );
			switch ( $subAction ) {
				case 'refresh_malware_assessments':
					$response = $this->refreshMalwareAssessments();
					break;
				case 'retrieve_table_data':
					$response = $this->retrieveTableData();
					break;
				case 'delete':
				case 'ignore':
				case 'unignore':
				case 'repair':
				case 'repair-delete':
					$response = $this->doAction( $subAction, $this->getItemIDs() );
					break;
				case 'ignore_all':
					$response = $this->ignoreAll();
					break;
				case 'preview_folder':
				case 'ignore_folder':
					$response = $this->folderAction( $subAction );
					break;
				default:
					throw new \Exception( 'Not a supported scan tables sub_action: '.$subAction );
			}
		}
		catch ( \Exception $e ) {
			$response = [
				'success'     => false,
				'page_reload' => true,
				'message'     => $e->getMessage(),
			];
		}

		$payloadSuccess = (bool)( $response[ 'success' ] ?? false );
		unset( $response[ 'success' ] );

		$this->response()
			->setPayload( $response )
			->setPayloadSuccess( $payloadSuccess );
	}

	private function refreshMalwareAssessments() :array {
		$response = [
			'success' => false,
			'page_reload' => false,
			'table_reload' => false,
			'message' => __( 'Malware assessment refresh is not available.', 'wp-simple-firewall' ),
		];
		if ( ( $this->action_data[ 'type' ] ?? null ) !== ScanResultsScopeResolver::SCOPE_TYPE_MALWARE
			 || ( $this->action_data[ 'file' ] ?? null ) !== ScanResultsScopeResolver::SCOPE_TYPE_MALWARE
			 || !self::con()->caps->canScanMalwareMalai()
			 || self::con()->comps->scans->AFS()->isRestricted() ) {
			return $response;
		}

		$response[ 'message' ] = __( 'The refresh could not be completed. Please try again.', 'wp-simple-firewall' );
		try {
			$key = self::con()->prefix( 'malai_manual_refresh', '_' );
			$now = Services::Request()->ts();
			$remaining = (int)Transient::Get( $key, 0 ) - $now;
			if ( $remaining > 0 ) {
				$response[ 'message' ] = sprintf(
					/* translators: 1: minutes remaining, 2: seconds remaining */
					__( 'Malware assessments can be refreshed once every 5 minutes. Please wait %1$d min %2$d sec and try again.', 'wp-simple-firewall' ),
					\intdiv( $remaining, 60 ), $remaining % 60
				);
				return $response;
			}
			Transient::Set( $key, $now + 300, 300 );
			$response[ 'table_reload' ] = true;
			try {
				$result = ( new RetrieveMalwareMalaiStatus() )->reconcileActiveResults( RetrieveMalwareMalaiStatus::MODE_MANUAL );
			}
			finally {
				self::con()->comps->scans->resetScanResultsCountMemoization();
			}
			$response[ 'success' ] = !$result[ 'has_failures' ];
			if ( $result[ 'has_failures' ] ) {
				$response[ 'message' ] = __( 'Some malware assessments could not be refreshed. Updated results are shown in the table. Please try again.', 'wp-simple-firewall' );
			}
			else {
				$response[ 'message' ] = $result[ 'has_results' ]
					? __( 'Malware assessments refreshed.', 'wp-simple-firewall' )
					: __( 'There are no active malware findings to refresh.', 'wp-simple-firewall' );
			}
		}
		catch ( \Throwable $e ) {
			ErrorLog::write( 'Shield malware assessment refresh failed: '.$e->getMessage() );
		}
		return $response;
	}

	/**
	 * @throws \Exception
	 */
	private function doAction( string $action, array $items ) :array {
		if ( $action === 'ignore' && $this->fields()->string( 'type', '' ) === WpContentFindings::SCOPE_TYPE ) {
			return $this->ignoreWpContent( $items );
		}
		$itemCount = \count( $items );
		$successfulItemCount = 0;
		foreach ( $items as $itemID ) {
			$successfulItemCount += $this->executeActionForItemID( $itemID, $action ) ? 1 : 0;
		}

		if ( $successfulItemCount > 0 ) {
			self::con()->comps->scans->resetScanResultsCountMemoization();
		}

		return $this->buildActionResponse( $action, $itemCount, $successfulItemCount );
	}

	/**
	 * @throws \Exception
	 */
	private function ignoreAll() :array {
		$type = \trim( $this->fields()->string( 'type', '' ) );
		$file = \trim( $this->fields()->string( 'file', '' ) );
		if ( $type === '' || $file === '' ) {
			throw new \Exception( __( 'No scan results scope was provided.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: ScanResultsTableAction::exec() returns it as the AJAX JSON message.
		}

		$query = ScanResultsQueryBuilder::forActionScope( $type, $file );
		if ( $query[ 'scope' ][ 'type' ] === WpContentFindings::SCOPE_TYPE ) {
			return $this->ignoreWpContent();
		}

		$retriever = new RetrieveItems();
		$retriever->malwareOnly = $query[ 'malware_only' ];
		$results = $retriever->setScanController( self::con()->comps->scans->AFS() )
			->addWheres( $query[ 'wheres' ] )
			->retrieveForResultsTables( ( new ScanResultsDisplayOptions() )->activeOnly() );

		$itemIDs = \array_values( \array_unique( \array_map(
			static fn( $item ) :int => (int)$item->VO->resultitem_id,
			$results->getAllItems()
		) ) );
		return empty( $itemIDs ) ? $this->buildNoMatchingItemsResponse() : $this->doAction( 'ignore', $itemIDs );
	}

	private function folderAction( string $action ) :array {
		$fields = $this->fields();
		if ( $fields->string( 'type', '' ) !== WpContentFindings::SCOPE_TYPE
			 || $fields->string( 'file', '' ) !== WpContentFindings::SCOPE_TYPE ) {
			throw new \InvalidArgumentException( __( 'Open the active WP Content results to ignore a folder.', 'wp-simple-firewall' ) );
		}
		$folders = new WpContentFolders( $fields->string( 'folder', '' ), $fields->string( 'extension', '' ) );
		$selection = $folders->selection( ( new ScanResultsDisplayOptions() )->normalize( $fields->array( 'results_display_options', [] ) ) );
		if ( $action === 'preview_folder' ) {
			return [ 'success' => true, 'count' => \count( $selection[ 'ids' ] ), 'token' => $selection[ 'token' ] ];
		}
		if ( !\hash_equals( $selection[ 'token' ], $fields->string( 'token', '' ) ) ) {
			return [
				'success'      => false,
				'table_reload' => true,
				'message'      => __( 'The results changed. Review the refreshed list and try again.', 'wp-simple-firewall' ),
			];
		}
		return $this->ignoreWpContent( $selection[ 'ids' ] );
	}

	private function ignoreWpContent( ?array $itemIDs = null ) :array {
		$count = ( new Store() )->ignoreWpContentDiscoveries( $itemIDs );
		return $count === 0 ? $this->buildNoMatchingItemsResponse() : $this->buildActionResponse( 'ignore', $count, $count );
	}

	private function buildActionResponse( string $action, int $itemCount, int $successfulItemCount ) :array {
		if ( $successfulItemCount === $itemCount ) {
			$success = true;
			switch ( $action ) {
				case 'delete':
					$msg = __( 'Delete Success', 'wp-simple-firewall' );
					break;
				case 'ignore':
					$msg = __( 'Ignore Success', 'wp-simple-firewall' );
					break;
				case 'unignore':
					$msg = __( 'Restore Success', 'wp-simple-firewall' );
					break;
				case 'repair':
					$msg = __( 'Repair Success', 'wp-simple-firewall' );
					break;
				case 'repair-delete':
					$msg = __( 'Repair/Delete Success', 'wp-simple-firewall' );
					break;
				default:
					$msg = __( 'Success', 'wp-simple-firewall' );
					break;
			}
			$msg = sprintf( '%s: %s', $msg,
				/* translators: %s: number of items */
				sprintf( _n( '%s item processed', '%s items processed', $itemCount, 'wp-simple-firewall' ), $itemCount ) );
		}
		else {
			$success = false;
			$msg = __( 'An error occurred.', 'wp-simple-firewall' )
				   .' '.__( 'Some items may not have been processed.', 'wp-simple-firewall' );
		}

		return [
			'success'      => $success,
			'page_reload'  => false,
			'table_reload' => true,
			'message'      => $msg,
		];
	}

	private function buildNoMatchingItemsResponse() :array {
		return [
			'success'      => true,
			'page_reload'  => false,
			'table_reload' => true,
			'message'      => __( 'No matching items remain in this view.', 'wp-simple-firewall' ),
		];
	}

	private function executeActionForItemID( int $itemID, string $action ) :bool {
		try {
			$item = ( new RetrieveItems() )->byID( $itemID );
			return self::con()->comps->scans->getScanCon( $item->VO->scan )->executeItemAction( $item, $action );
		}
		catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * @throws \Exception
	 */
	private function getItemIDs() :array {
		$itemIDs = $this->fields()->positiveIntList( 'rids', [] );
		if ( empty( $itemIDs ) ) {
			throw new \Exception( __( 'No items selected.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: ScanResultsTableAction::exec() returns it as the AJAX JSON message.
		}
		return $itemIDs;
	}

	/**
	 * @throws \Exception
	 */
	private function retrieveTableData() :array {
		$builder = new BuildScanTableData();
		$fields = $this->fields();
		$builder->table_data = $fields->array( 'table_data', [] );
		$builder->type = $fields->string( 'type', '' );
		$builder->file = $fields->string( 'file', '' );
		$builder->scan_results_notice_context = $fields->string( 'scan_results_notice_context', '' );
		$builder->results_display_options = $this->action_data[ 'results_display_options' ] ?? null;
		return [
			'success'        => true,
			'datatable_data' => $builder->build(),
		];
	}
}
