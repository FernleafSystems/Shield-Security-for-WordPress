<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\{
	Malware\Ops\StorageFailure,
	ResultItemMeta\Ops as ResultItemMetaDB,
	ResultItems\Ops as ResultItemsDB
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Controller\Afs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Queue\QueueItemVO;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Queue\RunState;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\LatestScanResultWheresBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\WpContentFindings;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\MalwareFinding;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\ScanActionVO;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Text\SafeDisplayText;
use FernleafSystems\Wordpress\Services\Services;

class Store {

	use PluginControllerConsumer;

	/**
	 * Match at update time so a newly detected integrity or malware finding cannot be ignored
	 * using an earlier list of discovery IDs. The review filter already excludes all malware.
	 * @param list<int>|null $itemIDs Null selects every active discovery.
	 */
	public function ignoreWpContentDiscoveries( ?array $itemIDs = null ) :int {
		if ( $itemIDs === [] ) {
			return 0;
		}
		$wheres = ( new LatestScanResultWheresBuilder() )->forActiveProblems( Afs::SCAN_SLUG, true );
		$ts = Services::Request()->ts();
		$updated = Services::WpDb()->doSql( \sprintf(
			'UPDATE `%s` AS ri INNER JOIN (%s) AS discoveries ON discoveries.ri_ref=ri.id
			 SET ri.ignored_at=%d, ri.updated_at=%d WHERE %s',
			self::con()->db_con->scan_result_items->getTable(),
			WpContentFindings::reviewFileIds( $itemIDs ), $ts, $ts, \implode( ' AND ', $wheres )
		) );
		if ( $updated === false ) {
			throw new \RuntimeException( __( 'The files could not be ignored.', 'wp-simple-firewall' ) );
		}
		if ( $updated > 0 ) {
			self::con()->comps->scans->resetScanResultsCountMemoization();
		}
		return (int)$updated;
	}

	/**
	 * Results count towards the site's status as soon as they're stored, while the rest of the scan runs.
	 */
	public function store( QueueItemVO $queueItem, array $results ) {
		try {
			$this->storeResults( $queueItem, $results );
		}
		finally {
			if ( !empty( $results ) ) {
				self::con()->comps->site_query->statusChanged();
			}
		}
	}

	private function storeResults( QueueItemVO $queueItem, array $results ) :void {
		// Store warnings with the run. Findings can outlive it.
		if ( $queueItem->scan === 'afs' ) {
			$warnings = [];
			foreach ( $results as $key => $result ) {
				if ( empty( $result[ 'malware_storage_error' ] ) ) {
					continue;
				}
				$path = SafeDisplayText::inline( $result[ 'path_fragment' ] );
				$warnings[ $path ] = $result[ 'malware_storage_error' ];
				unset( $results[ $key ][ 'malware_storage_error' ] );
				// A truncated result ID could point a repair or delete at another file.
				if ( $result[ 'malware_storage_error' ] === StorageFailure::PATH_TOO_LONG ) {
					unset( $results[ $key ] );
				}
			}
			if ( !empty( $warnings ) ) {
				( new RunState() )->recordWarnings( $queueItem->scan_id, $warnings );
			}
		}
		if ( empty( $results ) ) {
			return;
		}
		$fullAfsAction = $this->buildFullAfsAction( $queueItem );
		if ( $fullAfsAction instanceof ScanActionVO ) {
			$results = $this->filterIncompleteAssetResults( $results, $fullAfsAction );
			if ( empty( $results ) ) {
				return;
			}
		}

		$dbCon = self::con()->db_con;

		$dbhResItemMetas = $dbCon->scan_result_item_meta;

		$scanCon = self::con()->comps->scans->getScanCon( $queueItem->scan );
		$scanResults = [];
		foreach ( $results as $result ) {
			$scanResult = $scanCon->buildScanResult( $result );
			$scanResults[ $this->resultKey( $scanResult ) ] = $scanResult;
		}

		$existingResultRecords = $this->loadExistingResultItems( $queueItem->scan, $scanResults );
		$metaCandidateIDs = [];
		if ( $queueItem->scan === 'afs' ) {
			foreach ( $scanResults as $key => $scanResult ) {
				$resultRecord = $existingResultRecords[ $key ] ?? null;
				if ( !$resultRecord instanceof ResultItemsDB\Record ) {
					continue;
				}
				$mayHaveReviewDismissal = $resultRecord->asset_type === 'core'
					&& ( $resultRecord->ignored_at > 0 || $resultRecord->notified_at > 0 )
					&& !WpContentFindings::isReviewOnly( $scanResult->meta );
				// Malware can persist after the original scan area is switched off and the asset type changes.
				if ( $mayHaveReviewDismissal || !empty( $scanResult->meta[ 'is_mal' ] ) ) {
					$metaCandidateIDs[] = (int)$resultRecord->id;
				}
			}
		}
		$existingMetas = $this->loadResultItemMetas( $metaCandidateIDs );
		$updatedResultIDs = [];
		$resultItemIDs = [];
		$metaRows = [];

		foreach ( $scanResults as $key => $scanResult ) {
			$preserveExistingFacet = false;
			$meta = $scanResult->meta;
			/** @var ?ResultItemsDB\Record $resultRecord */
			$resultRecord = $existingResultRecords[ $key ] ?? null;
			if ( $resultRecord === null ) {
				if ( !$dbCon->scan_result_items->getQueryInserter()->insert( $scanResult ) ) {
					throw new \RuntimeException( 'Scan result item insert failed.' );
				}
				$scanResult->id = $this->lastInsertID();
				if ( $scanResult->id < 1 ) {
					throw new \RuntimeException( 'Scan result item insert ID was invalid.' );
				}
				$resultRecord = $scanResult;
			}
			else {
				$existingMeta = $existingMetas[ (int)$resultRecord->id ] ?? [];
				$preserveExistingFacet = !empty( $existingMeta ) && $fullAfsAction instanceof ScanActionVO
					&& $this->isIneligibleMalwareOnlyResult( $scanResult, $fullAfsAction )
					&& $this->hasNonMalwareFinding( $existingMeta );
				// A dismissal or old core alert for a discovery must not silence a new finding at the same path.
				$resetReview = WpContentFindings::isReviewOnly( $existingMeta ) && !WpContentFindings::isReviewOnly( $meta );
				// Only the first malware match on an older discovery starts the assessment window.
				$detectedAt = $resetReview ? $scanResult->last_seen_at : (int)( $existingMeta[ 'malware_detected_at' ] ?? 0 );
				if ( !empty( $meta[ 'is_mal' ] ) && $detectedAt > 0 ) {
					$meta[ 'malware_detected_at' ] = $detectedAt;
				}
				$current = $preserveExistingFacet ? $resultRecord : $scanResult;
				if ( !$dbCon->scan_result_items->getQueryUpdater()->updateRecord( $resultRecord, [
					'scan'              => $scanResult->scan,
					'asset_type'        => $current->asset_type,
					'asset_key'         => $current->asset_key,
					'auto_filtered_at'  => $current->auto_filtered_at,
					'last_seen_at'      => $scanResult->last_seen_at,
					'resolved_at'       => $current->resolved_at,
					'resolution_reason' => $current->resolution_reason,
				] + ( $resetReview ? [ 'ignored_at' => 0, 'notified_at' => 0 ] : [] ) ) ) {
					throw new \RuntimeException( 'Scan result item update failed.' );
				}
				if ( !$preserveExistingFacet ) {
					$updatedResultIDs[] = (int)$resultRecord->id;
				}
			}

			$resultItemIDs[] = (int)$resultRecord->id;
			if ( $preserveExistingFacet ) {
				$this->replaceMalwareFacetMeta( (int)$resultRecord->id, $meta );
			}
			else {
				$this->appendMetaRows( $metaRows, (int)$resultRecord->id, $meta );
			}
		}

		$updatedResultIDs = \array_values( \array_unique( \array_filter( \array_map( '\intval', $updatedResultIDs ) ) ) );
		if ( !empty( $updatedResultIDs ) ) {
			/** @var ResultItemMetaDB\Delete $metaDeleter */
			$metaDeleter = $dbhResItemMetas->getQueryDeleter();
			$metaDeleter->filterByResultItems( $updatedResultIDs )->query();
			if ( $metaDeleter->getLastQueryResult() === false ) {
				throw new \RuntimeException( 'Scan result metadata delete failed.' );
			}
		}

		if ( !$this->bulkInsertRows( $dbhResItemMetas->getTable(), [ 'ri_ref', 'meta_key', 'meta_value' ], $metaRows ) ) {
			throw new \RuntimeException( 'Scan result metadata insert failed.' );
		}

		$resultItemIDs = \array_values( \array_unique( \array_filter( \array_map( '\intval', $resultItemIDs ) ) ) );
		$observedResultItemIDs = $this->loadObservedResultItemIDs( $queueItem->scan_id, $resultItemIDs );
		$observationRows = [];
		$createdAt = Services::Request()->ts();
		foreach ( \array_diff( $resultItemIDs, $observedResultItemIDs ) as $resultItemID ) {
			$observationRows[] = [
				'scan_ref'       => $queueItem->scan_id,
				'resultitem_ref' => $resultItemID,
				'created_at'     => $createdAt,
			];
		}
		if ( !$this->bulkInsertRows( $dbCon->scan_results->getTable(), [ 'scan_ref', 'resultitem_ref', 'created_at' ], $observationRows ) ) {
			throw new \RuntimeException( 'Scan result observation insert failed.' );
		}
	}

	/**
	 * @param ResultItemsDB\Record[] $scanResults
	 * @return array<string,ResultItemsDB\Record>
	 */
	private function loadExistingResultItems( string $scanSlug, array $scanResults ) :array {
		$pairWheres = \array_values( \array_unique( \array_map(
			fn( ResultItemsDB\Record $scanResult ) :string => sprintf(
				"(`item_type`='%s' AND `item_id`='%s')",
				esc_sql( (string)$scanResult->item_type ),
				esc_sql( (string)$scanResult->item_id )
			),
			$scanResults
		) ) );
		if ( empty( $pairWheres ) ) {
			return [];
		}

		$rows = Services::WpDb()->selectCustom(
			sprintf( "SELECT *
						FROM `%s`
						WHERE `resolved_at`=0
						  AND (%s)
						  AND (
							`scan`='%s'
							OR (
								`scan`=''
								AND `asset_type`=''
								AND `asset_key`=''
								AND `item_repaired_at`=0
								AND `item_deleted_at`=0
							)
						  );",
				self::con()->db_con->scan_result_items->getTable(),
				\implode( ' OR ', $pairWheres ),
				esc_sql( $scanSlug )
			)
		) ?: [];

		$records = [];
		foreach ( $rows as $row ) {
			$record = new ResultItemsDB\Record( $row );
			$key = $this->resultKey( $record );
			if ( (string)$record->scan === $scanSlug || !isset( $records[ $key ] ) ) {
				$records[ $key ] = $record;
			}
		}
		return $records;
	}

	/**
	 * @param list<int> $resultItemIDs
	 * @return array<int,array<string,mixed>>
	 */
	private function loadResultItemMetas( array $resultItemIDs ) :array {
		$resultItemIDs = \array_values( \array_unique( \array_filter( \array_map( '\intval', $resultItemIDs ) ) ) );
		if ( empty( $resultItemIDs ) ) {
			return [];
		}

		global $wpdb;
		$rows = Services::WpDb()->selectCustom( \sprintf(
			"SELECT `ri_ref`, `meta_key`, `meta_value`
				FROM `%s`
				WHERE `ri_ref` IN (%s);",
			self::con()->db_con->scan_result_item_meta->getTable(),
			\implode( ',', $resultItemIDs )
		) );
		if ( !\is_array( $rows )
			 || ( \is_object( $wpdb ) && (string)( $wpdb->last_error ?? '' ) !== '' ) ) {
			throw new \RuntimeException( 'Scan result metadata read failed.' );
		}

		$metas = [];
		foreach ( $rows as $row ) {
			$resultItemID = (int)( $row[ 'ri_ref' ] ?? 0 );
			$metaKey = (string)( $row[ 'meta_key' ] ?? '' );
			if ( $resultItemID > 0 && $metaKey !== '' ) {
				$metas[ $resultItemID ][ $metaKey ] = $row[ 'meta_value' ] ?? '';
			}
		}
		return $metas;
	}

	private function buildFullAfsAction( QueueItemVO $queueItem ) :?ScanActionVO {
		if ( $queueItem->scan !== 'afs' || $queueItem->scope_type !== 'full' ) {
			return null;
		}

		return ( new ScanActionVO() )->applyFromArray( \array_merge(
			$queueItem->meta,
			[
				'scan'       => $queueItem->scan,
				'scope_type' => $queueItem->scope_type,
				'scope_key'  => $queueItem->scope_key,
			]
		) );
	}

	private function filterIncompleteAssetResults( array $results, ScanActionVO $action ) :array {
		$filterAll = !$action->hasValidAssetComparisonIncomplete();
		$filtered = [];
		foreach ( $results as $result ) {
			$assetType = !empty( $result[ 'is_in_plugin' ] ) ? 'plugin'
				: ( !empty( $result[ 'is_in_theme' ] ) ? 'theme' : '' );
			$assetKey = (string)( $result[ 'ptg_slug' ] ?? '' );
			if ( $assetType !== ''
				 && ( $filterAll || $action->isAssetComparisonIncomplete( $assetType, $assetKey ) ) ) {
				foreach ( MalwareFinding::NON_MALWARE_FINDINGS as $metaKey ) {
					unset( $result[ $metaKey ] );
				}
				unset( $result[ 'comparison_basis' ] );
				if ( !$this->isTruthy( $result[ 'is_mal' ] ?? null ) ) {
					continue;
				}
			}
			$filtered[] = $result;
		}
		return $filtered;
	}

	private function isIneligibleMalwareOnlyResult( ResultItemsDB\Record $result, ScanActionVO $action ) :bool {
		$meta = \is_array( $result->meta ) ? $result->meta : [];
		$assetType = (string)$result->asset_type;
		$assetKey = (string)$result->asset_key;
		$assetVersion = (string)( $meta[ 'asset_version' ] ?? '' );
		return $this->isTruthy( $meta[ 'is_mal' ] ?? null )
			   && !$this->hasNonMalwareFinding( $meta )
			   && \in_array( $assetType, [ 'plugin', 'theme' ], true )
			   && $this->isValidExactString( $assetKey )
			   && $this->isValidExactString( $assetVersion )
			   && !$action->isAssetSnapshotComparisonEligible( $assetType, $assetKey, $assetVersion );
	}

	private function hasNonMalwareFinding( array $meta ) :bool {
		foreach ( MalwareFinding::NON_MALWARE_FINDINGS as $metaKey ) {
			if ( $this->isTruthy( $meta[ $metaKey ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	private function appendMetaRows( array &$rows, int $resultItemID, array $meta ) :void {
		foreach ( $meta as $key => $value ) {
			$rows[] = [
				'ri_ref'     => $resultItemID,
				'meta_key'   => $key,
				'meta_value' => \is_scalar( $value ) ? $value : \wp_json_encode( $value ),
			];
		}
	}

	private function replaceMalwareFacetMeta( int $resultItemID, array $meta ) :void {
		$table = self::con()->db_con->scan_result_item_meta->getTable();
		$keys = [ 'is_mal', 'malware_record_id', 'malware_detected_at' ];
		if ( Services::WpDb()->doSql( \sprintf(
			"DELETE FROM `%s` WHERE `ri_ref`=%d AND `meta_key` IN ('%s')",
			$table, $resultItemID, \implode( "','", $keys )
		) ) === false ) {
			throw new \RuntimeException( 'Scan result malware metadata delete failed.' );
		}

		$rows = [];
		$this->appendMetaRows( $rows, $resultItemID, \array_intersect_key( $meta, \array_flip( $keys ) ) );
		if ( !$this->bulkInsertRows( $table, [ 'ri_ref', 'meta_key', 'meta_value' ], $rows ) ) {
			throw new \RuntimeException( 'Scan result malware metadata insert failed.' );
		}
	}

	private function isValidExactString( string $value ) :bool {
		return \trim( $value ) !== '' && \strpos( $value, "\0" ) === false;
	}

	private function isTruthy( $value ) :bool {
		return $value !== '' && $value !== '0' && $value !== 0 && $value !== false && $value !== null;
	}

	private function loadObservedResultItemIDs( int $scanID, array $resultItemIDs ) :array {
		if ( empty( $resultItemIDs ) ) {
			return [];
		}

		return \array_values( \array_unique( \array_filter( \array_map(
			static fn( array $record ) :int => (int)$record[ 'resultitem_ref' ],
			Services::WpDb()->selectCustom(
				sprintf( "SELECT `resultitem_ref`
							FROM `%s`
							WHERE `scan_ref`=%d
							  AND `resultitem_ref` IN (%s);",
					self::con()->db_con->scan_results->getTable(),
					$scanID,
					\implode( ',', \array_map( '\intval', $resultItemIDs ) )
				)
			) ?: []
		) ) ) );
	}

	private function resultKey( ResultItemsDB\Record $scanResult ) :string {
		return (string)$scanResult->item_type."\n".(string)$scanResult->item_id;
	}

	private function bulkInsertRows( string $table, array $columns, array $rows ) :bool {
		if ( empty( $rows ) ) {
			return true;
		}

		$values = [];
		foreach ( $rows as $row ) {
			$values[] = "('".\implode( "','", \array_map(
				static fn( string $column ) :string => esc_sql( (string)$row[ $column ] ),
				$columns
			) )."')";
		}

		return Services::WpDb()->doSql(
			sprintf( "INSERT INTO `%s` (`%s`) VALUES %s;",
				$table,
				\implode( '`,`', $columns ),
				\implode( ',', $values )
			)
		) !== false;
	}

	private function lastInsertID() :int {
		global $wpdb;
		return (int)( \is_object( $wpdb ) && isset( $wpdb->insert_id ) ?
			$wpdb->insert_id
			: Services::WpDb()->getVar( 'SELECT LAST_INSERT_ID()' ) );
	}
}
