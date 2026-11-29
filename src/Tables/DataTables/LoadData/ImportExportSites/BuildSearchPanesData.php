<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\ImportExportSites;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\BaseBuildSearchPanesData;

class BuildSearchPanesData extends BaseBuildSearchPanesData {

	private const TOTAL = 'total';

	/**
	 * What the table's filters offer: for each filter, the statuses at least one site has and how many sites have
	 * each, and how many sites there are in all. A status that's currently selected stays listed after its last
	 * site leaves it, so the selection can still be seen and cleared.
	 *
	 * The sync states are drawn as tabs showing a bare number, so each also carries that number said in words for
	 * screen readers, as does the total.
	 *
	 * @param array<string,list<string>> $selected the request's selected values, by filter
	 * @return array{
	 *   options:array{
	 *     sync_state:list<array{label:string,value:string,count:int,count_label:string}>,
	 *     queue_status_key:list<array{label:string,value:string,count:int}>
	 *   },
	 *   total:int,
	 *   total_label:string
	 * }
	 */
	public function build( array $selected = [] ) :array {
		$statusBuilder = new SiteSyncStatusBuilder();
		$options = $statusBuilder->filterOptions();

		// Each option is counted with the condition its filter applies, so its count is what choosing it finds.
		$conditions = [ self::TOTAL => '1=1' ];
		foreach ( $options as $filter => $filterOptions ) {
			foreach ( $filterOptions as $option ) {
				$conditions[ $filter.':'.$option[ 'value' ] ] = $statusBuilder->sqlWhereForFilter( $filter, [ $option[ 'value' ] ] );
			}
		}
		$counts = ( new SiteRepository() )->countRowsByCondition( $conditions );

		foreach ( $options as $filter => $filterOptions ) {
			$offered = [];
			foreach ( $filterOptions as $option ) {
				$option[ 'count' ] = $counts[ $filter.':'.$option[ 'value' ] ];
				if ( $filter === SiteSyncStatusBuilder::FILTER_SYNC_STATE ) {
					$option[ 'count_label' ] = $this->sitesLabel( $option[ 'count' ] );
				}
				if ( $option[ 'count' ] > 0 || \in_array( $option[ 'value' ], $selected[ $filter ] ?? [], true ) ) {
					$offered[] = $option;
				}
			}
			$options[ $filter ] = $offered;
		}

		return [
			'options'     => $options,
			'total'       => $counts[ self::TOTAL ],
			'total_label' => $this->sitesLabel( $counts[ self::TOTAL ] ),
		];
	}

	private function sitesLabel( int $count ) :string {
		return \sprintf(
			/* translators: %s: number of sites */
			_n( '%s site', '%s sites', $count, 'wp-simple-firewall' ),
			$count
		);
	}
}
