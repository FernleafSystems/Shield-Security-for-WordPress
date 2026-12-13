<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ScanResultsDisplayOptions;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Controller\Afs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\MalwareFinding;

class LatestScanResultWheresBuilder {

	use PluginControllerConsumer;

	private bool $malwareOnly;

	public function __construct( bool $malwareOnly = false ) {
		$this->malwareOnly = $malwareOnly;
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
		if ( $scanSlug === Afs::SCAN_SLUG && !$includePredictedClean ) {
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
		$wheres = \array_merge( $this->buildBase( $scanSlug ), [
			"`ri`.`auto_filtered_at`=0",
			"`ri`.`resolution_reason`!='clean_rescan'",
			"`ri`.`resolution_reason`!='asset_replaced'",
		] );

		if ( $scanSlug === Afs::SCAN_SLUG && !( $this->malwareOnly && !empty( $options[ 'include_predicted_clean' ] ) ) && !$options[ 'ignored_only' ] ) {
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
	 */
	private function excludePredictedClean() :string {
		$db = self::con()->db_con;
		$meta = $db->scan_result_item_meta->getTable();
		$otherFinding = $this->malwareOnly ? '' : " AND NOT EXISTS (
			SELECT 1 FROM `$meta` AS other_finding
			WHERE other_finding.ri_ref=mal_ref.ri_ref
				AND other_finding.meta_key IN ('".\implode( "','", MalwareFinding::NON_MALWARE_FINDINGS )."')
				AND other_finding.meta_value='1'
		)";
		return \sprintf(
			"NOT EXISTS (
				SELECT 1 FROM `%s` AS mal_ref
				INNER JOIN `%s` AS assessment ON assessment.id=mal_ref.meta_value
				WHERE mal_ref.ri_ref=ri.id AND mal_ref.meta_key='malware_record_id'
					AND assessment.malai_status IN ('%s')%s
			)",
			$meta,
			$db->malware->getTable(),
			\implode( "','", MalwareFinding::PREDICTED_CLEAN_STATUSES ),
			$otherFinding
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
