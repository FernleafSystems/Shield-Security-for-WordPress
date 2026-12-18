<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Scans;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\ResultItems\Ops\Handler as ResultItemsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Queue\QueueItemVO;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\{
	RetrieveCount,
	RetrieveItems
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Store;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class ScanResultStoreLegacyReuseIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->requireDb( 'scans' );
		$this->requireDb( 'scan_results' );
		$this->requireDb( 'scan_result_items' );
		$this->requireDb( 'scan_result_item_meta' );
	}

	public function test_wp_content_review_dismissal_does_not_hide_a_later_malware_finding() :void {
		$path = 'wp-content/generated.php';
		$flags = [ 'is_in_core' => 1, 'is_in_wpcontent' => 1, 'is_unidentified' => 1 ];
		$tracked = TestDataFactory::insertAfsFileScanResultTracked( TestDataFactory::insertCompletedScan( 'afs' ), $path, $flags );
		$id = $tracked[ 'result_item_id' ];
		$items = self::con()->db_con->scan_result_items;
		$store = new Store();
		foreach ( [ false, true, true ] as $index => $hasMalware ) {
			$items->getQueryUpdater()->updateById( $id, [ 'ignored_at' => 123, 'notified_at' => 456 ] );
			$store->store( $this->newFullQueueItem( TestDataFactory::insertCompletedScan( 'afs' ) ), [
				$flags + [ 'path_fragment' => $path, 'is_mal' => (int)$hasMalware ],
			] );
			$item = $items->getQuerySelector()->byId( $id );
			$this->assertSame( $index === 1 ? 0 : 123, (int)$item->ignored_at );
			$this->assertSame( $index === 1 ? 0 : 456, (int)$item->notified_at );
		}
	}

	public function testStoreReusesUnresolvedBlankLegacyResultItemInRealSchema() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$pathFragment = 'wp-admin/admin.php';
		$pathFull = \wp_normalize_path( ABSPATH.$pathFragment );
		$notifiedAt = 1700000123;
		$legacyResultItemID = $this->insertLegacyBlankResultItem( $pathFragment, $notifiedAt );

		( new Store() )->store( $this->newQueueItem( $scanID ), [
			[
				'path_full'       => $pathFull,
				'path_fragment'   => $pathFull,
				'file_path'       => $pathFull,
				'is_in_core'      => 1,
				'is_checksumfail' => 1,
			],
		] );

		$resultItem = self::con()->db_con->scan_result_items->getQuerySelector()->byId( $legacyResultItemID );
		$this->assertNotEmpty( $resultItem );
		$this->assertSame( 'afs', (string)$resultItem->scan );
		$this->assertSame( 'core', (string)$resultItem->asset_type );
		$this->assertSame( 'core', (string)$resultItem->asset_key );
		$this->assertSame( $notifiedAt, (int)$resultItem->notified_at );
		$this->assertSame( 0, (int)$resultItem->resolved_at );

		$this->assertSame( 1, $this->countResultItemsForPath( $pathFull ) );
		$this->assertSame( 1, $this->countScanResultLinks( $scanID, $legacyResultItemID ) );
		$this->assertSame( 0, $this->countResultItemMetaForKey( $legacyResultItemID, 'path_full' ) );
		$this->assertSame( 0, $this->countResultItemMetaForKey( $legacyResultItemID, 'path_fragment' ) );
		$this->assertSame( 0, $this->countResultItemMetaForKey( $legacyResultItemID, 'file_path' ) );
		$this->assertSame(
			1,
			( new RetrieveCount() )
				->setScanController( $this->newAfsScanController() )
				->count( RetrieveCount::CONTEXT_RESULTS_DISPLAY )
		);

		$items = ( new RetrieveItems() )
			->setScanController( self::con()->comps->scans->AFS() )
			->retrieveForResultsTables()
			->getAllItems();
		$this->assertCount( 1, $items );
		$this->assertSame( $pathFragment, $items[ 0 ]->path_fragment );
		$this->assertSame( $pathFull, $items[ 0 ]->path_full );
	}

	public function testStoreLegacyReuseReplacesComparisonBasisMetadataInRealSchema() :void {
		$scanID = TestDataFactory::insertCompletedScan( 'afs' );
		$pathFragment = 'wp-content/plugins/legacy/legacy.php';
		$pathFull = \wp_normalize_path( ABSPATH.$pathFragment );
		$legacyResultItemID = $this->insertLegacyBlankResultItem( $pathFragment, 1700000123 );
		$this->insertResultItemMeta( $legacyResultItemID, 'comparison_basis', 'local_baseline' );

		( new Store() )->store( $this->newQueueItem( $scanID ), [
			[
				'path_full'       => $pathFull,
				'path_fragment'   => $pathFull,
				'file_path'       => $pathFull,
				'is_in_plugin'    => 1,
				'ptg_slug'        => 'legacy/legacy.php',
				'is_checksumfail' => 1,
				'comparison_basis' => 'published_reference',
			],
		] );

		$this->assertSame( 1, $this->countResultItemsForPath( $pathFull ) );
		$this->assertSame( [ 'published_reference' ], $this->resultItemMetaValues( $legacyResultItemID, 'comparison_basis' ) );
	}

	public function testIneligibleFullAfsMalwareRetryPreservesExistingFileChangeFacet() :void {
		$initialScanID = TestDataFactory::insertCompletedScan( 'afs' );
		$pathFull = \wp_normalize_path( WP_PLUGIN_DIR.'/protected/protected.php' );
		$tracked = TestDataFactory::insertAfsFileScanResultTracked( $initialScanID, $pathFull, [
			'is_in_plugin'     => 1,
			'is_checksumfail'  => 1,
			'ptg_slug'         => 'protected/protected.php',
			'asset_version'    => '1.0',
			'comparison_basis' => 'published_reference',
		] );
		$resultItemID = (int)$tracked[ 'result_item_id' ];
		$queueScanID = TestDataFactory::insertCompletedScan( 'afs' );
		$result = [
			'path_full'         => $pathFull,
			'path_fragment'     => $pathFull,
			'file_path'         => $pathFull,
			'is_in_plugin'      => 1,
			'ptg_slug'          => 'protected/protected.php',
			'asset_version'     => '1.0',
			'is_mal'            => 1,
			'malware_record_id' => 314,
		];

		global $wpdb;
		$scanResultsTable = self::con()->db_con->scan_results->getTable();
		$failedTable = $scanResultsTable.'_forced_failure';
		$queryFilter = static function ( string $query ) use ( $scanResultsTable, $failedTable ) :string {
			return \stripos( $query, 'insert' ) !== false
				   && \strpos( $query, "`{$scanResultsTable}`" ) !== false
				? \str_replace( "`{$scanResultsTable}`", "`{$failedTable}`", $query )
				: $query;
		};
		$previousSuppressErrors = $wpdb->suppress_errors( true );
		\add_filter( 'query', $queryFilter );
		try {
			( new Store() )->store( $this->newFullQueueItem( $queueScanID ), [ $result ] );
			$this->fail( 'Expected the forced observation insert failure.' );
		}
		catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'observation insert', $e->getMessage() );
		}
		finally {
			\remove_filter( 'query', $queryFilter );
			$wpdb->suppress_errors( $previousSuppressErrors );
		}

		$this->assertSame( 1, $this->countResultItemsForPath( $pathFull ) );
		$this->assertSame( [ '1' ], $this->resultItemMetaValues( $resultItemID, 'is_checksumfail' ) );
		$this->assertSame( [ '1.0' ], $this->resultItemMetaValues( $resultItemID, 'asset_version' ) );
		$this->assertSame(
			[ 'published_reference' ],
			$this->resultItemMetaValues( $resultItemID, 'comparison_basis' )
		);
		$this->assertSame( 0, $this->countScanResultLinks( $queueScanID, $resultItemID ) );

		( new Store() )->store( $this->newFullQueueItem( $queueScanID ), [ $result ] );

		$this->assertSame( [ '1' ], $this->resultItemMetaValues( $resultItemID, 'is_checksumfail' ) );
		$this->assertSame( [ '1.0' ], $this->resultItemMetaValues( $resultItemID, 'asset_version' ) );
		$this->assertSame(
			[ 'published_reference' ],
			$this->resultItemMetaValues( $resultItemID, 'comparison_basis' )
		);
		$this->assertSame( [ '1' ], $this->resultItemMetaValues( $resultItemID, 'is_mal' ) );
		$this->assertSame( [ '314' ], $this->resultItemMetaValues( $resultItemID, 'malware_record_id' ) );
		$this->assertSame( 1, $this->countScanResultLinks( $queueScanID, $resultItemID ) );
	}

	private function insertLegacyBlankResultItem( string $pathFragment, int $notifiedAt ) :int {
		$dbh = self::con()->db_con->scan_result_items;
		$record = $dbh->getRecord();
		$record->scan = '';
		$record->item_type = ResultItemsHandler::ITEM_TYPE_FILE;
		$record->item_id = $pathFragment;
		$record->asset_type = '';
		$record->asset_key = '';
		$record->ignored_at = 0;
		$record->notified_at = $notifiedAt;
		$record->auto_filtered_at = 0;
		$record->attempt_repair_at = 0;
		$record->last_seen_at = $notifiedAt - 60;
		$record->resolved_at = 0;
		$record->resolution_reason = '';
		$record->item_repaired_at = 0;
		$record->item_deleted_at = 0;

		$this->assertTrue( $dbh->getQueryInserter()->insert( $record ) );
		return (int)$GLOBALS[ 'wpdb' ]->insert_id;
	}

	private function newQueueItem( int $scanID ) :QueueItemVO {
		$queueItem = new QueueItemVO();
		$queueItem->scan_id = $scanID;
		$queueItem->qitem_id = 0;
		$queueItem->scan = 'afs';
		return $queueItem;
	}

	private function newFullQueueItem( int $scanID ) :QueueItemVO {
		$queueItem = $this->newQueueItem( $scanID );
		$queueItem->scope_type = 'full';
		$queueItem->scope_key = '';
		$queueItem->meta = [
			'asset_snapshot_eligibility' => [
				'plugin' => [
					'protected/protected.php' => [
						'version'             => '1.0',
						'comparison_eligible' => false,
					],
				],
				'theme'  => [],
			],
		];
		return $queueItem;
	}

	private function newAfsScanController() :object {
		return new class {
			public function getSlug() :string {
				return 'afs';
			}
		};
	}

	private function countResultItemsForPath( string $path ) :int {
		return self::con()->db_con->scan_result_items->getQuerySelector()
			->filterByTypeFile()
			->filterByItemID( TestDataFactory::afsFileItemIdFromPath( $path ) )
			->count();
	}

	private function countScanResultLinks( int $scanID, int $resultItemID ) :int {
		global $wpdb;
		return (int)$wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*)
				FROM `".self::con()->db_con->scan_results->getTable()."`
				WHERE `scan_ref`=%d
				  AND `resultitem_ref`=%d",
			$scanID,
			$resultItemID
		) );
	}

	private function countResultItemMetaForKey( int $resultItemID, string $metaKey ) :int {
		global $wpdb;
		return (int)$wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*)
				FROM `".self::con()->db_con->scan_result_item_meta->getTable()."`
				WHERE `ri_ref`=%d
				  AND `meta_key`=%s",
			$resultItemID,
			$metaKey
		) );
	}

	private function insertResultItemMeta( int $resultItemID, string $metaKey, string $metaValue ) :void {
		global $wpdb;
		$this->assertSame( 1, $wpdb->insert(
			self::con()->db_con->scan_result_item_meta->getTable(),
			[
				'ri_ref'     => $resultItemID,
				'meta_key'   => $metaKey,
				'meta_value' => $metaValue,
			]
		) );
	}

	private function resultItemMetaValues( int $resultItemID, string $metaKey ) :array {
		global $wpdb;
		return \array_map( 'strval', $wpdb->get_col( $wpdb->prepare(
			"SELECT `meta_value`
				FROM `".self::con()->db_con->scan_result_item_meta->getTable()."`
				WHERE `ri_ref`=%d
				  AND `meta_key`=%s
				ORDER BY `id` ASC",
			$resultItemID,
			$metaKey
		) ) );
	}
}
