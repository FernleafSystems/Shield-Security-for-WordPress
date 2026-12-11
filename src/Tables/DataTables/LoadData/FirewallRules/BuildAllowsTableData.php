<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\FirewallRules;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\Labels;
use FernleafSystems\Wordpress\Services\Services;

/**
 * The Allows tab: every allow, newest first, then those carried over from the old firewall.
 */
class BuildAllowsTableData extends BaseFirewallRulesTableData {

	protected function buildRecords() :array {
		$data = $this->pageData();
		$allows = \array_map( function ( array $allow ) use ( $data ) {
			$def = $data->rule( $allow[ 'rule' ] );
			$name = (string)( $def[ 'name' ] ?? '' );
			return [
				'allow'  => $allow,
				'name'   => $name,
				'family' => (string)( $def[ 'family' ] ?? '' ),
				'search' => \implode( ' ', [ $allow[ 'rule' ], $name, $allow[ 'path' ], $allow[ 'param' ] ] ),
			];
		}, $data->allows() );
		\usort( $allows, fn( array $a, array $b ) => [ !$a[ 'allow' ][ 'legacy' ], $a[ 'allow' ][ 'at' ] ]
													 <=> [ !$b[ 'allow' ][ 'legacy' ], $b[ 'allow' ][ 'at' ] ] );
		return \array_reverse( $allows );
	}

	protected function paneOptions() :array {
		return [];
	}

	protected function buildTableRowsFromRawRecords( array $records ) :array {
		return \array_map( function ( array $record ) {
			$allow = $record[ 'allow' ];
			$param = $allow[ 'param' ];
			if ( $allow[ 'legacy' ] ) {
				$rule = \sprintf( '<h6 class="mb-0">%s</h6><small>%s</small>',
					esc_html__( 'Every rule', 'wp-simple-firewall' ),
					esc_html__( "From your old firewall's whitelisted parameters", 'wp-simple-firewall' )
				);
			}
			else {
				$rule = $this->ruleCell(
					$allow[ 'rule' ],
					$record[ 'name' ],
					Labels::family( $record[ 'family' ] )
				);
			}
			$at = $allow[ 'at' ];
			$by = $allow[ 'by' ];
			$path = $allow[ 'path' ];
			return [
				'rid'    => 0,
				'rule'   => $rule,
				'where'  => $allow[ 'legacy' ] ? $this->legacyWhereCell( $path, $param ) : $this->whereCell(
					$path,
					$param === '' ? __( 'Every parameter', 'wp-simple-firewall' ) : $param
				),
				'added'  => $at > 0
					? \sprintf( '%s%s',
						esc_html( Services::WpGeneral()->getTimeStringForDisplay( $at, false ) ),
						$by === '' ? '' : \sprintf( '<br><small>%s</small>', esc_html( \sprintf( __( 'by %s', 'wp-simple-firewall' ), $by ) ) )
					)
					: '–',
				'remove' => \sprintf( '<button type="button" class="btn btn-sm btn-light action scan-results-row-action scan-results-row-action--delete" data-fwr-remove="%s"><i class="bi bi-trash3" aria-hidden="true"></i> %s</button>',
					esc_attr( (string)wp_json_encode( $allow[ 'key' ] ) ),
					esc_html__( 'Remove', 'wp-simple-firewall' )
				),
			];
		}, $records );
	}

	/**
	 * The old firewall's whitelist matched any address containing its page, or every address for `*`.
	 */
	private function legacyWhereCell( string $path, string $param ) :string {
		return \sprintf( '%s<small>%s</small>',
			$path === '*'
				? esc_html__( 'Every page', 'wp-simple-firewall' )
				: \sprintf( esc_html__( 'Pages containing %s', 'wp-simple-firewall' ), '<code>'.esc_html( $path ).'</code>' ),
			esc_html( $param )
		);
	}
}
