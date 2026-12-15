<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\ImportExportSites;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\ImportExportSites\Ops\{
	Handler as SitesDB,
	Record
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Profiles\ProfileRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;

class BuildImportExportSitesTableData extends \FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\BaseBuildTableData {

	private ?SiteSyncStatusBuilder $statusBuilder = null;

	protected function getSearchPanesDataBuilder() :BuildSearchPanesData {
		return new BuildSearchPanesData();
	}

	public function loadForRecords() :array {
		return $this->loadRecordsWithDirectQuery();
	}

	/**
	 * The filters drawn above the table. This table draws its own, and sends what's selected in the field the
	 * standard filter panes use.
	 * @see BuildSearchPanesData::build()
	 */
	protected function getSearchPanesData() :array {
		return $this->getSearchPanesDataBuilder()->build( $this->selectedFilters() );
	}

	protected function countTotalRecords() :int {
		return $this->repository()->countAllRows();
	}

	protected function countTotalRecordsFiltered() :int {
		return $this->repository()->countFilteredRows( $this->searchText(), $this->buildWheresFromSearchParams() );
	}

	protected function hasActiveFiltersForFilteredCount() :bool {
		return $this->searchText() !== '' || !empty( $this->buildWheresFromSearchParams() );
	}

	/**
	 * @param Record[] $records
	 * @return list<array{
	 *   rid:int,
	 *   url:string,
	 *   profile:string,
	 *   sync_status:string,
	 *   actions:string,
	 *   updated_at:int
	 * }>
	 */
	protected function buildTableRowsFromRawRecords( array $records ) :array {
		$statusBuilder = $this->statusBuilder();
		$profileLabels = $this->profileLabelsForRecords( $records );

		return \array_values( \array_map( function ( Record $record ) use ( $statusBuilder, $profileLabels ) :array {
			$syncStatus = $statusBuilder->build( $record );

			return [
				'rid'          => $record->id,
				'url'          => esc_html( $record->url ),
				'profile'      => $this->profileLabelForRecord( $record, $profileLabels ),
				'sync_status'  => $syncStatus[ 'summary_html' ],
				'actions'      => $this->actionsHtml( $record, $syncStatus[ 'state_key' ], $syncStatus[ 'show_repair' ] ),
				'updated_at'   => $record->updated_at,
			];
		}, $records ) );
	}

	/**
	 * @param Record[] $records
	 * @return array<int,string>
	 */
	private function profileLabelsForRecords( array $records ) :array {
		return ( new ProfileRepository() )->profileLabelsForSites( $records );
	}

	/**
	 * @param array<int,string> $profileLabels
	 */
	private function profileLabelForRecord( Record $record, array $profileLabels ) :string {
		return esc_html( $profileLabels[ $record->profile_ref ] );
	}

	protected function getRecords( array $wheres = [], int $offset = 0, int $limit = 0 ) :array {
		return $this->repository()->selectFilteredRows(
			$this->searchText(),
			$offset,
			empty( $limit ) ? 25 : $limit,
			$this->getOrderBy(),
			$this->getOrderDirection(),
			$wheres
		);
	}

	/**
	 * @return array{sync_state?:list<string>,queue_status_key?:list<string>}
	 */
	protected function validateSearchPanes( array $searchPanes ) :array {
		$validated = [];
		foreach ( $searchPanes as $filter => $values ) {
			$validated[ $filter ] = $this->statusBuilder()->validFilterValues( (string)$filter, \is_array( $values ) ? $values : [] );
		}
		return \array_filter( $validated );
	}

	/**
	 * @return list<string>
	 */
	protected function buildWheresFromSearchParams() :array {
		$wheres = [];
		foreach ( $this->selectedFilters() as $filter => $values ) {
			$wheres[] = $this->statusBuilder()->sqlWhereForFilter( (string)$filter, $values );
		}
		return \array_values( \array_filter( $wheres ) );
	}

	/**
	 * What the request has selected in each filter. By the time anything reads this, the base class has kept only
	 * the values each filter accepts.
	 * @return array<string,list<string>>
	 */
	private function selectedFilters() :array {
		$selected = $this->table_data[ 'searchPanes' ] ?? [];
		return \is_array( $selected ) ? $selected : [];
	}

	private function searchText() :string {
		return \trim( (string)( $this->table_data[ 'search' ][ 'value' ] ?? '' ) );
	}

	private function statusBuilder() :SiteSyncStatusBuilder {
		return $this->statusBuilder ??= new SiteSyncStatusBuilder();
	}

	private function actionsHtml( Record $record, string $syncState, bool $showRepair ) :string {
		$id = $record->id;
		$actions = [];
		if ( $record->status === SitesDB::STATUS_ACTIVE ) {
			if ( $record->queue_status === SitesDB::QUEUE_PENDING_CONNECTION ) {
				$actions[] = $this->actionButton( $id, 'retry_invitation', __( 'Send invitation', 'wp-simple-firewall' ) );
			}
			elseif ( $record->queue_status === SitesDB::QUEUE_IDLE
					 || ( $record->queue_status === SitesDB::QUEUE_QUEUED && $syncState === SiteSyncStatusBuilder::STATE_PROBLEM ) ) {
				$actions[] = $this->actionButton( $id, 'queue_sync', __( 'Request sync', 'wp-simple-firewall' ) );
			}
		}
		if ( $showRepair ) {
			$label = esc_attr( __( 'Repair connection', 'wp-simple-firewall' ) );
			$actions[] = sprintf(
				'<button type="button" class="btn btn-link p-0 import-export-site-repair" title="%1$s" aria-label="%1$s" data-rid="%2$d" data-import-export-site-repair="1"><i class="bi bi-wrench" aria-hidden="true"></i></button>',
				$label,
				$id
			);
		}

		$label = esc_attr( __( 'Remove site', 'wp-simple-firewall' ) );
		$actions[] = sprintf(
			'<button type="button" class="btn btn-link text-danger p-0 import-export-site-delete" title="%1$s" aria-label="%1$s" data-rid="%2$d" data-import-export-site-delete="1"><i class="bi bi-trash3" aria-hidden="true"></i></button>',
			$label,
			$id
		);

		return sprintf(
			'<div class="d-inline-flex align-items-center gap-2">%s</div>',
			\implode( '', $actions )
		);
	}

	private function actionButton( int $id, string $action, string $label ) :string {
		return sprintf(
			'<button type="button" class="btn btn-outline-primary btn-sm" data-rid="%d" data-import-export-site-action="%s">%s</button>',
			$id,
			esc_attr( $action ),
			esc_html( $label )
		);
	}

	private function repository() :SiteRepository {
		return new SiteRepository();
	}
}
