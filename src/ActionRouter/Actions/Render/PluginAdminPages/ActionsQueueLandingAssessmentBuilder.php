<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\{
	ActionsQueueScanStateBuilder,
	MaintenanceIssueStateProvider
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\ActionsQueueItemIcons;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * A row's `is_ignored` marks a to-do that has stopped needing attention only because it's ignored: nothing about it
 * passes. A scan row's `is_waiting` marks File Locker passing while its first locks are still being made.
 *
 * @phpstan-import-type ActionsQueueScanState from ActionsQueueScanStateBuilder
 * @phpstan-import-type MaintenanceIssueState from MaintenanceIssueStateProvider
 * @phpstan-type AssessmentRow array{
 *   key:string,
 *   label:string,
 *   description:string,
 *   drill_bucket:'critical'|'review',
 *   item_icon_class:string,
 *   status:string,
 *   status_label:string,
 *   status_icon_class:string,
 *   is_ignored:bool,
 *   is_waiting:bool
 * }
 * @phpstan-type AssessmentRowsByZone array{
 *   scans:list<AssessmentRow>,
 *   maintenance:list<AssessmentRow>
 * }
 */
class ActionsQueueLandingAssessmentBuilder {

	use PluginControllerConsumer;
	use StandardStatusMapping;

	private ?ActionsQueueItemIcons $itemIcons = null;

	/**
	 * @return AssessmentRowsByZone
	 */
	public function build() :array {
		return [
			'scans'       => $this->buildForZone( 'scans' ),
			'maintenance' => $this->buildForZone( 'maintenance' ),
		];
	}

	/**
	 * @return list<AssessmentRow>
	 */
	public function buildForZone( string $zone ) :array {
		if ( $zone === 'maintenance' ) {
			return $this->buildMaintenanceRows();
		}
		if ( $zone === 'scans' ) {
			return \array_merge( $this->buildScanRows(), $this->buildSecurityCheckRows() );
		}
		return [];
	}

	/**
	 * Each kind of scan, as the scan state has it. A kind passes when it's clean, or waiting for File Locker's first
	 * locks; one that needs attention keeps its severity, and is the attention list's item from the same state.
	 * @return list<AssessmentRow>
	 */
	private function buildScanRows() :array {
		$rows = [];
		foreach ( $this->buildScanState()[ 'rows' ] as $scanRow ) {
			$status = $scanRow[ 'state' ] === 'needs_attention' ? $scanRow[ 'severity' ] : 'good';
			$rows[] = [
				'key'               => $scanRow[ 'key' ],
				'label'             => $scanRow[ 'label' ],
				'description'       => $scanRow[ 'text' ],
				'drill_bucket'      => ActionsQueueGroupDefinitions::scanBucketForKey( $scanRow[ 'key' ] ),
				'item_icon_class'   => $this->itemIcons()->iconClassForKey( $scanRow[ 'key' ] ),
				'status'            => $status,
				'status_label'      => $this->standardStatusLabel( $status ),
				'status_icon_class' => $this->standardStatusIconClass( $status ),
				'is_ignored'        => false,
				'is_waiting'        => $scanRow[ 'state' ] === 'waiting',
			];
		}
		return $rows;
	}

	/**
	 * @return list<AssessmentRow>
	 */
	private function buildMaintenanceRows() :array {
		$rows = [];

		foreach ( $this->buildMaintenanceStates() as $state ) {
			$rows[] = [
				'key'               => $state[ 'key' ],
				'label'             => $state[ 'label' ],
				'description'       => $state[ 'description' ],
				'drill_bucket'      => $state[ 'drill_bucket' ],
				'item_icon_class'   => $this->itemIcons()->iconClassForKey( $state[ 'key' ] ),
				'status'            => $state[ 'severity' ],
				'status_label'      => $this->standardStatusLabel( $state[ 'severity' ] ),
				'status_icon_class' => $this->standardStatusIconClass( $state[ 'severity' ] ),
				'is_ignored'        => $state[ 'count' ] === 0 && $state[ 'ignored_count' ] > 0,
				'is_waiting'        => false,
			];
		}

		return $rows;
	}

	/**
	 * @return ActionsQueueScanState
	 */
	protected function buildScanState() :array {
		return self::con()->comps->site_query->scanState();
	}

	/**
	 * @return array<string,MaintenanceIssueState>
	 */
	protected function buildMaintenanceStates() :array {
		return self::con()->comps->site_query->maintenanceStates();
	}

	/**
	 * @return list<AssessmentRow>
	 */
	protected function buildSecurityCheckRows() :array {
		return ( new ActionsQueueSecurityCheckSource() )->assessmentRows();
	}

	private function itemIcons() :ActionsQueueItemIcons {
		if ( $this->itemIcons === null ) {
			$this->itemIcons = new ActionsQueueItemIcons();
		}

		return $this->itemIcons;
	}
}
