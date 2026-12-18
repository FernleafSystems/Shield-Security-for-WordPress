<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ScanResultsDisplayOptions;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Controller\Afs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\MalwareFinding;

class LatestScanResultWheresBuilder {

	use PluginControllerConsumer;

	private bool $malwareOnly;

	private bool $wpContentOnly;

	public function __construct( bool $malwareOnly = false, bool $wpContentOnly = false ) {
		$this->malwareOnly = $malwareOnly;
		$this->wpContentOnly = $wpContentOnly;
	}

	/**
	 * @return list<string>
	 */
	public function forActiveProblems( string $scanSlug, bool $includePredictedClean = false ) :array {
		$wheres = \array_merge( $this->buildBase( $scanSlug ), [
			"`ri`.`auto_filtered_at`=0",
			"`ri`.`ignored_at`=0",
			"`ri`.`resolved_at`=0",
		] );
		// The WP Content predicate already excludes all malware, regardless of assessment.
		if ( $scanSlug === Afs::SCAN_SLUG && !$this->wpContentOnly && !$includePredictedClean ) {
			$wheres[] = $this->excludePredictedClean();
		}
		return $wheres;
	}

	/**
	 * @return list<string>
	 */
	public function forContext( string $scanSlug, int $context ) :array {
		switch ( $context ) {
			case RetrieveCount::CONTEXT_NOT_YET_NOTIFIED:
				return $this->forNotYetNotified( $scanSlug );
			case RetrieveCount::CONTEXT_RESULTS_DISPLAY:
				return $this->forResultsDisplay( $scanSlug );
			case RetrieveCount::CONTEXT_ACTIVE_PROBLEMS:
			default:
				return $this->forActiveProblems( $scanSlug );
		}
	}

	/**
	 * @return list<string>
	 */
	public function forNotYetNotified( string $scanSlug ) :array {
		return \array_merge( $this->forActiveProblems( $scanSlug ), [
			"`ri`.`notified_at`=0",
		] );
	}

	/**
	 * @return list<string>
	 */
	public function forResultsDisplay( string $scanSlug ) :array {
		return $this->forResultsDisplayWithOptions( $scanSlug );
	}

	/**
	 * @param array<string,mixed> $options
	 * @return list<string>
	 */
	public function forResultsDisplayWithOptions( string $scanSlug, array $options = [] ) :array {
		$options = ( new ScanResultsDisplayOptions() )->normalize( $options );
		// The review table and its folder action must agree even for older resolved rows
		// without a resolution reason.
		if ( $this->wpContentOnly && !$options[ 'include_ignored' ] && !$options[ 'include_repaired' ] && !$options[ 'include_deleted' ] ) {
			return $this->forActiveProblems( $scanSlug );
		}
		$wheres = \array_merge( $this->buildBase( $scanSlug ), [
			"`ri`.`auto_filtered_at`=0",
			"`ri`.`resolution_reason`!='clean_rescan'",
			"`ri`.`resolution_reason`!='asset_replaced'",
		] );

		if ( $scanSlug === Afs::SCAN_SLUG && !$this->wpContentOnly && !$options[ 'ignored_only' ]
			 && !( $this->malwareOnly && !empty( $options[ 'include_predicted_clean' ] ) ) ) {
			$wheres[] = "(`ri`.`ignored_at`>0 OR `ri`.`resolved_at`>0 OR ".$this->excludePredictedClean().")";
		}
		if ( $options[ 'ignored_only' ] ) {
			$wheres[] = "`ri`.`ignored_at`>0";
		}
		elseif ( !$options[ 'include_ignored' ] ) {
			$wheres[] = "`ri`.`ignored_at`=0";
		}
		if ( !$options[ 'include_repaired' ] ) {
			$wheres[] = "(`ri`.`resolved_at`=0 OR `ri`.`resolution_reason`!='repaired')";
		}
		if ( !$options[ 'include_deleted' ] ) {
			$wheres[] = "(`ri`.`resolved_at`=0 OR `ri`.`resolution_reason`!='deleted')";
		}

		return $wheres;
	}

	/**
	 * Filter the current assessment before counting and paging. Outside the malware table a
	 * separate file integrity finding still needs attention, even on the same file.
	 * A WP Content discovery alone must not bring a hidden prediction back into active reports.
	 */
	private function excludePredictedClean() :string {
		$db = self::con()->db_con;
		$meta = $db->scan_result_item_meta->getTable();
		$otherFindingJoin = '';
		if ( !$this->malwareOnly ) {
			// Join the grouped IDs directly. A nested NOT IN can rebuild its lookup for every prediction.
			$otherFindingJoin = 'LEFT JOIN ('.WpContentFindings::independentFindingFileIds().')
				AS other_finding ON other_finding.ri_ref=mal_ref.ri_ref';
		}
		// DISTINCT keeps this derived table independent of each outer result. With stale statistics
		// MySQL can otherwise repeat a full scan of mal_ref for every file in an alert check.
		return \sprintf(
			"NOT EXISTS (
				SELECT 1 FROM (
					SELECT DISTINCT mal_ref.ri_ref FROM `%s` AS mal_ref
					INNER JOIN `%s` AS assessment ON assessment.id=mal_ref.meta_value
					%s
					WHERE mal_ref.meta_key='malware_record_id'
						AND assessment.malai_status IN ('%s')%s
				) AS predicted WHERE predicted.ri_ref=ri.id
			)",
			$meta,
			$db->malware->getTable(),
			$otherFindingJoin,
			\implode( "','", MalwareFinding::PREDICTED_CLEAN_STATUSES ),
			$this->malwareOnly ? '' : ' AND other_finding.ri_ref IS NULL'
		);
	}

	/**
	 * @return list<string>
	 */
	public function forLatestResults( string $scanSlug ) :array {
		return \array_merge( $this->buildBase( $scanSlug ), [
			"`ri`.`resolved_at`=0",
		] );
	}

	/**
	 * @return list<string>
	 */
	private function buildBase( string $scanSlug ) :array {
		$scanSlug = \preg_replace( '/[^a-z0-9_]/i', '', $scanSlug ) ?? '';
		return [
			\sprintf( "`ri`.`scan`='%s'", $scanSlug ),
		];
	}

}
