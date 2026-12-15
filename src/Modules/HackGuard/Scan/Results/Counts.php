<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\ResultItems\Ops\Handler as ResultItemsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\RetrieveCount;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\LatestScanResultWheresBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\WpContentFindings;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

class Counts {

	use PluginControllerConsumer;

	private array $counts = [];

	private int $context;

	private ?LatestScanResultWheresBuilder $latestScanWheresBuilder = null;

	public function __construct( int $context = RetrieveCount::CONTEXT_ACTIVE_PROBLEMS ) {
		$this->context = $context;
	}

	/**
	 * @deprecated 22.5.0 Released versions of the iControlWP plugin call this to export Shield's scan result counts.
	 */
	public function all() :array {
		// Export only the legacy categories, regardless of which queue counts are already cached.
		return [
			'malware_files'     => $this->countMalware(),
			'abandoned'         => $this->countAbandoned(),
			'plugin_files'      => $this->countPluginFiles(),
			'theme_files'       => $this->countThemeFiles(),
			'assets_vulnerable' => $this->countVulnerableAssets(),
			'wp_files'          => $this->countWPFiles(),
		];
	}

	public function countMalware() :int {
		return $this->getCount( 'malware_files' );
	}

	/**
	 * @deprecated 22.5.0 For code from an earlier version still running during an in-place upgrade. Abandoned
	 * results are counted per asset, with countDistinctAbandonedAssets().
	 */
	public function countAbandoned() :int {
		return $this->getCount( 'abandoned' );
	}

	public function countPluginFiles() :int {
		return $this->getCount( 'plugin_files' );
	}

	public function countThemeFiles() :int {
		return $this->getCount( 'theme_files' );
	}

	public function countVulnerableAssets() :int {
		return $this->getCount( 'assets_vulnerable' );
	}

	public function countWpContentFiles() :int {
		return $this->getCount( 'wpcontent' );
	}

	public function countWPFiles() :int {
		return $this->getCount( 'wp_files' );
	}

	public function countDistinctVulnerableAssets() :int {
		return $this->countDistinctItemIdsForScanMeta(
			self::con()->comps->scans->WPV()->getSlug(),
			'is_vulnerable'
		);
	}

	public function countDistinctAbandonedAssets() :int {
		return $this->countDistinctItemIdsForScanMeta(
			self::con()->comps->scans->APC()->getSlug(),
			'is_abandoned'
		);
	}

	/**
	 * @deprecated 22.5.0 For code from an earlier version still running during an in-place upgrade. Its admin bar
	 * shows no scan count until the next page load, which uses the Actions Queue's scan findings.
	 * @return array{counts:array{},total:int,is_capped:bool}
	 */
	public function adminBarScanSummary( bool $forceExact = false ) :array {
		return [
			'counts'    => [],
			'total'     => 0,
			'is_capped' => false,
		];
	}

	/**
	 * @deprecated 22.5.0 For code from an earlier version still running during an in-place upgrade.
	 */
	public function countDistinctVulnerabilityReviewAssets() :int {
		$cacheKey = 'count_distinct_vulnerability_review_assets';
		if ( !isset( $this->counts[ $cacheKey ] ) ) {
			$this->counts[ $cacheKey ] = $this->countDistinctItemIdsAcrossScanMetaFilters( [
				[
					'scan_slug' => self::con()->comps->scans->WPV()->getSlug(),
					'meta_key'  => 'is_vulnerable', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A column of Shield's own scan result meta table, not a WordPress meta query.
				],
				[
					'scan_slug' => self::con()->comps->scans->APC()->getSlug(),
					'meta_key'  => 'is_abandoned', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A column of Shield's own scan result meta table, not a WordPress meta query.
				],
			] );
		}

		return (int)$this->counts[ $cacheKey ];
	}

	private function getCount( string $resultType ) :int {

		if ( !isset( $this->counts[ $resultType ] ) ) {
			$scansCon = self::con()->comps->scans;
			$resultsCount = new RetrieveCount();

			switch ( $resultType ) {

				case 'malware_files':
					$resultsCount->malwareOnly = true;
					$resultsCount->setScanController( $scansCon->AFS() )
								 ->addWheres( $this->resultMetaFlagWheres( 'is_mal' ) );
					break;
				case 'wpcontent':
					$resultsCount->wpContentOnly = true;
					$resultsCount->setScanController( $scansCon->AFS() )
								 ->addWheres( [ WpContentFindings::reviewOnly() ] );
					break;
				case 'wp_files':
					$resultsCount->setScanController( $scansCon->AFS() )
								 ->addWheres( $this->coreFileWheres() );
					break;
				case 'plugin_files':
					$resultsCount->setScanController( $scansCon->AFS() )
								 ->addWheres( $this->pluginFileWheres() );
					break;
				case 'theme_files':
					$resultsCount->setScanController( $scansCon->AFS() )
								 ->addWheres( $this->themeFileWheres() );
					break;
				case 'abandoned':
					$resultsCount->setScanController( $scansCon->APC() )
								 ->addWheres( $this->resultMetaFlagWheres( 'is_abandoned' ) );
					break;
				case 'assets_vulnerable':
					$resultsCount->setScanController( $scansCon->WPV() )
								 ->addWheres( $this->resultMetaFlagWheres( 'is_vulnerable' ) );
					break;

				default:
					die( esc_html__( 'Unsupported result type.', 'wp-simple-firewall' ) );
			}
			$this->counts[ $resultType ] = $resultsCount->count( $this->context );
		}

		return $this->counts[ $resultType ];
	}

	/**
	 * @return list<string>
	 */
	private function coreFileWheres() :array {
		return [
			"`ri`.`item_type`='".ResultItemsHandler::ITEM_TYPE_FILE."'",
			$this->resultMetaFlagExists( 'is_in_core' ),
			'NOT '.WpContentFindings::discovery(),
		];
	}

	/**
	 * @return list<string>
	 */
	private function pluginFileWheres() :array {
		return [
			"`ri`.`item_type`='".ResultItemsHandler::ITEM_TYPE_FILE."'",
			$this->resultMetaFlagExists( 'is_in_plugin' ),
		];
	}

	/**
	 * @return list<string>
	 */
	private function themeFileWheres() :array {
		return [
			"`ri`.`item_type`='".ResultItemsHandler::ITEM_TYPE_FILE."'",
			$this->resultMetaFlagExists( 'is_in_theme' ),
		];
	}

	private function resultMetaFlagExists( string $metaKey ) :string {
		return \sprintf(
			"EXISTS (
				SELECT 1
				FROM `%s` AS `rim_filter`
				WHERE `rim_filter`.`ri_ref`=`ri`.`id`
					AND `rim_filter`.`meta_key`='%s'
					AND `rim_filter`.`meta_value`=1
			)",
			self::con()->db_con->scan_result_item_meta->getTable(),
			$metaKey
		);
	}

	/**
	 * @return list<string>
	 */
	private function resultMetaFlagWheres( string $metaKey ) :array {
		return [
			"`rim`.`meta_key`='".$metaKey."'",
			"`rim`.`meta_value`=1",
		];
	}

	private function countDistinctItemIdsForScanMeta( string $scanSlug, string $metaKey ) :int {
		$cacheKey = 'count_distinct_item_id_'.$scanSlug.'_'.$metaKey;
		if ( !isset( $this->counts[ $cacheKey ] ) ) {
			$this->counts[ $cacheKey ] = $this->countDistinctColumnValues(
				$scanSlug,
				"`ri`.`item_id`",
				[
					[
						'alias' => 'rim',
						'on'    => \sprintf(
							"`rim`.`ri_ref`=`ri`.`id` AND `rim`.`meta_key`='%s' AND `rim`.`meta_value`=1",
							$metaKey
						),
					],
				]
			);
		}

		return (int)$this->counts[ $cacheKey ];
	}

	/**
	 * @param list<array{alias:string,on:string}> $joins
	 */
	private function countDistinctColumnValues( string $scanSlug, string $selectColumn, array $joins ) :int {
		$dbCon = self::con()->db_con;
		$joinSql = \implode( ' ', \array_map(
			static fn( array $join ) :string => \sprintf(
				"INNER JOIN `%s` AS `%s` ON %s",
				$dbCon->scan_result_item_meta->getTable(),
				$join[ 'alias' ],
				$join[ 'on' ]
			),
			$joins
		) );
		$query = \sprintf(
			"SELECT COUNT(DISTINCT %s)
			FROM `%s` AS `ri`
			%s
			WHERE %s",
			$selectColumn,
			$dbCon->scan_result_items->getTable(),
			$joinSql,
			\implode( ' AND ', $this->getLatestScanWheresBuilder()->forContext( $scanSlug, $this->context ) )
		);

		return (int)Services::WpDb()->getVar( $query );
	}

	/**
	 * @param list<array{scan_slug:string,meta_key:string}> $filters
	 */
	private function countDistinctItemIdsAcrossScanMetaFilters( array $filters ) :int {
		$queries = [];
		$dbCon = self::con()->db_con;

		foreach ( $filters as $filter ) {
			$queries[] = \sprintf(
				"SELECT DISTINCT `ri`.`item_id`
				FROM `%s` AS `ri`
				INNER JOIN `%s` AS `rim`
					ON `rim`.`ri_ref`=`ri`.`id`
				WHERE %s AND `rim`.`meta_key`='%s' AND `rim`.`meta_value`=1",
				$dbCon->scan_result_items->getTable(),
				$dbCon->scan_result_item_meta->getTable(),
				\implode( ' AND ', $this->getLatestScanWheresBuilder()->forContext( $filter[ 'scan_slug' ], $this->context ) ),
				$filter[ 'meta_key' ]
			);
		}

		if ( empty( $queries ) ) {
			return 0;
		}

		return (int)Services::WpDb()->getVar(
			\sprintf(
				'SELECT COUNT(*) FROM (%s) AS `combined_items`',
				\implode( ' UNION ', $queries )
			)
		);
	}

	private function getLatestScanWheresBuilder() :LatestScanResultWheresBuilder {
		return $this->latestScanWheresBuilder ??= new LatestScanResultWheresBuilder();
	}
}
