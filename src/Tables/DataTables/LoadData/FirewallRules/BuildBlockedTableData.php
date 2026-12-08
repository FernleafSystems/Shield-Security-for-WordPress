<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\FirewallRules;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\{
	FixButton,
	Labels
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Schema;
use FernleafSystems\Wordpress\Services\Services;

/**
 * The Blocked requests tab: the last 30 days of Block and Offense rows, one line per rule, page and parameter.
 */
class BuildBlockedTableData extends BaseFirewallRulesTableData {

	/**
	 * Places already fixed (allowed, or the rule set to Log or Off) go after the ones still blocking, each part keeping
	 * the grouping's order.
	 */
	protected function buildRecords() :array {
		$data = $this->pageData();
		$records = \array_map( function ( array $group ) use ( $data ) {
			$name = (string)( $data->rule( $group[ 'rule' ] )[ 'name' ] ?? '' );
			return $group + [
					'name'   => $name,
					'state'  => $data->placeState( $group[ 'rule' ], $group[ 'path' ], $group[ 'arg' ] )[ 'state' ],
					'panes'  => [
						'rule'          => (string)$group[ 'rule' ],
						'action_filter' => $group[ 'action' ],
						'level'         => \array_keys( $group[ 'levels' ] ),
					],
					'search' => \implode( ' ', [ $group[ 'rule' ], $name, $group[ 'path' ], $group[ 'arg' ] ] ),
				];
		}, $data->blockedGroups() );
		\usort( $records, fn( array $a, array $b ) => ( $a[ 'state' ] !== '' ) <=> ( $b[ 'state' ] !== '' ) );
		return $records;
	}

	protected function paneOptions() :array {
		$rules = [];
		foreach ( $this->pageData()->blockedGroups() as $group ) {
			$name = (string)( $this->pageData()->rule( $group[ 'rule' ] )[ 'name' ] ?? '' );
			$rules[ $group[ 'rule' ] ] = \implode( ' · ', \array_filter( [
				\sprintf( __( 'Rule ID %d', 'wp-simple-firewall' ), $group[ 'rule' ] ),
				$name,
			] ) );
		}
		\ksort( $rules );
		return [
			'rule'          => $rules,
			'action_filter' => \array_intersect_key( Labels::actions(), \array_flip( [ 'block', 'offense' ] ) ),
			'level'         => \array_combine( Schema::LEVELS, \array_map( [ Labels::class, 'level' ], Schema::LEVELS ) ),
		];
	}

	protected function buildTableRowsFromRawRecords( array $records ) :array {
		return \array_map( fn( array $group ) => [
			'rid'           => $group[ 'newest_id' ],
			'what'          => $this->ruleCell(
				$group[ 'rule' ],
				$group[ 'name' ],
				Labels::action( $group[ 'action' ] )
			),
			'where'         => $this->whereCell( $group[ 'path' ], $group[ 'arg' ] ),
			'who'           => esc_html( Labels::levels( $group[ 'levels' ] ) ).( $group[ 'captcha' ] > 0
					? \sprintf( '<small>%s</small>', esc_html( \sprintf(
						_n( '%d passed silentCAPTCHA', '%d passed silentCAPTCHA', $group[ 'captcha' ], 'wp-simple-firewall' ),
						$group[ 'captcha' ]
					) ) )
					: '' ),
			'requests'      => \sprintf( '%d<br><small>%s</small>',
				$group[ 'count' ],
				esc_html( \sprintf( __( 'Last %s', 'wp-simple-firewall' ),
					Services::Request()->carbon( true )->setTimestamp( $group[ 'last_at' ] )->diffForHumans() ) )
			),
			'fix'           => $group[ 'name' ] === '' ? '' : FixButton::forPlace( $group[ 'state' ], $group[ 'newest_id' ] ),
			'rule'          => (string)$group[ 'rule' ],
			'action_filter' => $group[ 'action' ],
			'level'         => \implode( ',', \array_keys( $group[ 'levels' ] ) ),
		], $records );
	}
}
