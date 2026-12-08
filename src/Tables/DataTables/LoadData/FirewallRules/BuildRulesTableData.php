<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\FirewallRules;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\{
	Labels,
	RuleRows
};

/**
 * The Rules tab: every detection rule, with its action select.
 */
class BuildRulesTableData extends BaseFirewallRulesTableData {

	protected function buildRecords() :array {
		return \array_map( fn( array $row ) => $row + [
				'panes'  => [
					'family'        => $row[ 'family' ],
					'action_filter' => $row[ 'action' ],
					'has_hits'      => $row[ 'hits' ] > 0 ? 'Y' : 'N',
				],
				'search' => \implode( ' ', [ $row[ 'id' ], $row[ 'name' ], Labels::family( $row[ 'family' ] ) ] ),
			], $this->pageData()->ruleRows() );
	}

	protected function paneOptions() :array {
		$families = [];
		foreach ( $this->pageData()->detectionRules() as $rule ) {
			$families[ $rule[ 'family' ] ] = Labels::family( (string)$rule[ 'family' ] );
		}
		\asort( $families );
		return [
			'family'        => $families,
			'action_filter' => Labels::actions(),
			'has_hits'      => [
				'Y' => __( 'Hits in the last 7 days', 'wp-simple-firewall' ),
				'N' => __( 'No hits in the last 7 days', 'wp-simple-firewall' ),
			],
		];
	}

	protected function buildTableRowsFromRawRecords( array $records ) :array {
		return \array_map( fn( array $row ) => [
			'rid'           => $row[ 'id' ],
			'rule'          => $this->ruleCell(
				$row[ 'id' ],
				$row[ 'name' ],
				Labels::family( $row[ 'family' ] ),
				$row[ 'pro_locked' ] ? $this->proOnly( $row[ 'name' ] ) : ''
			),
			'action'        => $this->actionCell( $row ),
			'hits'          => $this->hitsCell( $row ),
			'last_hit'      => $this->getColumnContent_Date( $row[ 'last_at' ] ),
			'family'        => $row[ 'family' ],
			'action_filter' => $row[ 'action' ],
			'has_hits'      => $row[ 'hits' ] > 0 ? 'Y' : 'N',
		], $records );
	}

	private function actionCell( array $row ) :string {
		$options = '';
		foreach ( Labels::actions() as $action => $label ) {
			$options .= \sprintf( '<option value="%s"%s>%s</option>',
				esc_attr( $action ), selected( $action, $row[ 'action' ], false ), esc_html( $label ) );
		}
		$html = \sprintf( '<select class="form-select form-select-sm" data-fwr-select="%d" aria-label="%s"%s>%s</select>',
			$row[ 'id' ],
			esc_attr( \sprintf( __( 'Response for firewall rule %d', 'wp-simple-firewall' ), $row[ 'id' ] ) ),
			$row[ 'pro_locked' ] ? ' disabled' : '',
			$options
		);

		if ( $row[ 'in_force' ] === RuleRows::IN_FORCE_PAUSED ) {
			$html .= \sprintf( '<small class="fwr-note">%s</small>', esc_html__( 'Log (paused)', 'wp-simple-firewall' ) );
		}
		elseif ( $row[ 'in_force' ] === RuleRows::IN_FORCE_DISABLED ) {
			$html .= \sprintf( '<small class="fwr-note">%s</small>', esc_html__( 'Firewall rules are off', 'wp-simple-firewall' ) );
		}
		if ( !$row[ 'pro_locked' ] && $row[ 'action' ] !== $row[ 'default' ] ) {
			$html .= \sprintf( '<small class="fwr-note">%s · <button type="button" class="shield-button-link text-decoration-underline" data-fwr-use-default="%d">%s</button></small>',
				esc_html( \sprintf( __( 'Our default: %s', 'wp-simple-firewall' ), Labels::action( $row[ 'default' ] ) ) ),
				$row[ 'id' ],
				esc_html__( 'Use default', 'wp-simple-firewall' )
			);
		}
		return $html;
	}

	private function hitsCell( array $row ) :string {
		if ( $row[ 'hits' ] < 1 ) {
			return \sprintf( '<span aria-label="%s">–</span>', esc_attr__( 'None', 'wp-simple-firewall' ) );
		}
		$split = [];
		foreach ( $row[ 'split' ] as $action => $hits ) {
			$split[] = \sprintf( '%s %d', Labels::action( (string)$action ), $hits );
		}
		return \sprintf( '<span data-bs-toggle="tooltip" data-bs-title="%1$s" title="%1$s">%2$d</span>',
			esc_attr( \implode( ', ', $split ) ), $row[ 'hits' ] );
	}

	private function proOnly( string $name ) :string {
		return \sprintf( '<button type="button" class="shield-pro-only-button" data-pro-upsell="1" aria-haspopup="dialog" aria-controls="ShieldModalContainer" aria-label="%s"><i class="bi bi-lock-fill" aria-hidden="true"></i>%s</button>',
			esc_attr( \sprintf( '%s: %s', __( 'Pro only', 'wp-simple-firewall' ), $name ) ),
			esc_html__( 'Pro only', 'wp-simple-firewall' )
		);
	}
}
