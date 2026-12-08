<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\FirewallRules;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\{
	Labels,
	PageData
};
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\{
	BaseBuildSearchPanesData,
	BaseBuildTableData
};

/**
 * The Firewall Rules page's tables hold at most a few hundred rows, each built from the rule set and the site's options
 * rather than one table's records, so every row is built in memory, then filtered, searched and paged.
 *
 * Each record carries its filter values under `panes` and the text it's searched by under `search`.
 */
abstract class BaseFirewallRulesTableData extends BaseBuildTableData {

	private PageData $pageData;

	private ?array $records = null;

	public function __construct() {
		$this->pageData = new PageData();
	}

	/**
	 * @return array[] in the order the table shows them
	 */
	abstract protected function buildRecords() :array;

	/**
	 * @return array<string, array<string|int, string>> filter column => value => label
	 */
	abstract protected function paneOptions() :array;

	protected function pageData() :PageData {
		return $this->pageData;
	}

	public function loadForRecords() :array {
		$this->sanitizeTableSearchPanes();
		return $this->buildTableRowsFromRawRecords( \array_slice(
			$this->filteredRecords(),
			\max( 0, (int)( $this->table_data[ 'start' ] ?? 0 ) ),
			\max( 1, (int)( $this->table_data[ 'length' ] ?? 25 ) )
		) );
	}

	protected function countTotalRecords() :int {
		return \count( $this->records() );
	}

	protected function countTotalRecordsFiltered() :int {
		return \count( $this->filteredRecords() );
	}

	protected function getTotalCountCacheKey() :string {
		return '';
	}

	protected function hasActiveFiltersForFilteredCount() :bool {
		return !empty( $this->table_data[ 'searchPanes' ] ) || $this->searchText() !== '';
	}

	protected function getSearchPanesDataBuilder() :BaseBuildSearchPanesData {
		return new BaseBuildSearchPanesData();
	}

	protected function getSearchPanesData() :array {
		$options = [];
		foreach ( $this->paneOptions() as $column => $values ) {
			foreach ( $values as $value => $label ) {
				$options[ $column ][] = [ 'label' => $label, 'value' => (string)$value ];
			}
		}
		return empty( $options ) ? [] : [ 'options' => $options ];
	}

	/**
	 * Only the table's own filters, and only values they offer.
	 */
	protected function validateSearchPanes( array $searchPanes ) :array {
		$valid = [];
		foreach ( $this->paneOptions() as $column => $values ) {
			$selected = \array_values( \array_intersect(
				\array_map( 'strval', \array_filter( (array)( $searchPanes[ $column ] ?? [] ), 'is_scalar' ) ),
				\array_map( 'strval', \array_keys( $values ) )
			) );
			if ( !empty( $selected ) ) {
				$valid[ $column ] = $selected;
			}
		}
		return $valid;
	}

	private function records() :array {
		return $this->records ??= $this->buildRecords();
	}

	private function filteredRecords() :array {
		$panes = \is_array( $this->table_data[ 'searchPanes' ] ?? null ) ? $this->table_data[ 'searchPanes' ] : [];
		$search = $this->searchText();
		return \array_values( \array_filter( $this->records(), function ( array $record ) use ( $panes, $search ) {
			foreach ( $panes as $column => $selected ) {
				if ( empty( \array_intersect( (array)( $record[ 'panes' ][ $column ] ?? [] ), $selected ) ) ) {
					return false;
				}
			}
			return $search === '' || \stripos( $record[ 'search' ], $search ) !== false;
		} ) );
	}

	private function searchText() :string {
		return \trim( (string)( $this->table_data[ 'search' ][ 'value' ] ?? '' ) );
	}

	protected function getColumnContent_Date( int $ts, bool $includeTimestamp = true ) :string {
		return $ts > 0 ? parent::getColumnContent_Date( $ts, $includeTimestamp ) : '–';
	}

	/**
	 * @param string $name '' for a rule no longer in the rule set
	 * @param string $sub  what the line under the name says after the rule's ID
	 */
	protected function ruleCell( int $id, string $name, string $sub, string $extra = '' ) :string {
		return \sprintf( '<h6 class="mb-0"><a href="%s" data-fwr-rule="%d">%s</a>%s</h6><small>%s</small>',
			esc_url( self::con()->plugin_urls->firewallRules( [ 'fw_rule' => $id ] ) ),
			$id,
			esc_html( $name === '' ? __( 'No longer in the rule set', 'wp-simple-firewall' ) : $name ),
			$extra,
			Labels::ruleLine( $id, $sub )
		);
	}

	/**
	 * A place by its name, with what it is when it isn't a page, such as an AJAX action.
	 */
	protected function whereCell( string $path, string $sub ) :string {
		$place = Labels::place( $path );
		$kind = $place[ 'type' ] === 'page' ? '' : $place[ 'label' ];
		return \sprintf( '<code>%s</code><small>%s</small>',
			esc_html( $place[ 'name' ] ),
			esc_html( \implode( ' · ', \array_filter( [ $kind, $sub ] ) ) )
		);
	}
}
