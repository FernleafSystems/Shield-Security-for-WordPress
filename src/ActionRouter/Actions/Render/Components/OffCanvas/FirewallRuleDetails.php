<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\{
	FixButton,
	HitCounts,
	Labels,
	PageData,
	PlaceState,
	RuleRows
};
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

/**
 * One firewall rule: its action, its hits over 30 days, the places it blocked that aren't allowed yet, and its allows.
 */
class FirewallRuleDetails extends OffCanvasBase {

	public const SLUG = 'offcanvas_firewall_rule';

	/**
	 * The chart's colour for each action, as the plugin colours danger, warning and primary.
	 */
	private const COLOURS = [
		'block'   => '#dc3545',
		'offense' => '#fd7e14',
		'log'     => '#0d6efd',
	];

	protected function buildCanvasTitle() :string {
		return __( 'Firewall Rule', 'wp-simple-firewall' );
	}

	protected function buildCanvasBody() :string {
		$data = new PageData();
		$id = $this->fields()->positiveInt( 'rule_id' );
		$rule = $data->rule( $id );

		$vars = [ 'rule' => null ];
		if ( $rule !== null ) {
			$row = RuleRows::build(
				[ $id => $rule ], $data->overrides(), $data->hasPro(), $data->isEnabled(), $data->killSwitch(), []
			)[ 0 ];
			$vars = [
				'rule'   => [
					'name' => $rule[ 'name' ],
					'desc' => Labels::ruleLine( $id, Labels::family( (string)$rule[ 'family' ] ), Labels::action( $row[ 'action' ] ) ),
				],
				'chart'  => $this->chart( $id ),
				'places' => $this->places( $data, $id ),
				'allows' => $this->allows( $data, $id ),
			];
		}

		return self::con()
				   ->comps
				   ->render
				   ->setTemplate( '/wpadmin/components/firewall_rules/rule_drawer.twig' )
				   ->setData( [
					   'strings' => [
						   'gone'       => __( 'This rule is not in the current rule set.', 'wp-simple-firewall' ),
						   'hits'       => __( 'Hits in the last 30 days', 'wp-simple-firewall' ),
						   'no_hits'    => __( 'No hits in the last 30 days.', 'wp-simple-firewall' ),
						   'places'     => __( 'Blocked places', 'wp-simple-firewall' ),
						   'no_places'  => __( 'Nothing blocked by this rule in the last 30 days.', 'wp-simple-firewall' ),
						   'allows'     => __( 'Whitelist', 'wp-simple-firewall' ),
						   'no_allows'  => __( 'Nothing is whitelisted for this rule.', 'wp-simple-firewall' ),
						   'fix'        => __( 'Fix', 'wp-simple-firewall' ),
						   'remove'     => __( 'Remove', 'wp-simple-firewall' ),
					   ],
					   'vars'    => $vars,
				   ] )
				   ->render();
	}

	private function chart( int $id ) :array {
		$daily = ( new HitCounts() )->dailyForRule( $id, Services::Request()->ts() );
		$series = [];
		$total = 0;
		foreach ( $daily[ 'series' ] as $action => $hits ) {
			$sum = (int)\array_sum( $hits );
			if ( $sum > 0 ) {
				$total += $sum;
				$series[] = [
					'label' => Labels::action( $action ),
					'color' => self::COLOURS[ $action ],
					'data'  => $hits,
				];
			}
		}
		return [
			'total' => $total,
			'data'  => [
				'labels' => \array_map( fn( int $day ) => wp_date( 'j M', $day ), $daily[ 'days' ] ),
				'series' => $series,
			],
		];
	}

	private function places( PageData $data, int $id ) :array {
		$places = [];
		foreach ( $data->blockedGroups() as $group ) {
			if ( $group[ 'rule' ] !== $id ) {
				continue;
			}
			$state = $data->placeState( $id, $group[ 'path' ], $group[ 'arg' ] )[ 'state' ];
			if ( $state === PlaceState::ALLOWED ) {
				continue;
			}
			$desc = [];
			if ( $group[ 'arg' ] !== '' ) {
				$desc[] = \sprintf( __( 'Parameter %s.', 'wp-simple-firewall' ), $group[ 'arg' ] );
			}
			$desc[] = \sprintf(
				_n( '%1$d request: %2$s.', '%1$d requests: %2$s.', $group[ 'count' ], 'wp-simple-firewall' ),
				$group[ 'count' ], Labels::levels( $group[ 'levels' ] )
			);
			$desc[] = \sprintf( __( 'Last %s.', 'wp-simple-firewall' ),
				Timestamp::Relative( $group[ 'last_at' ] ) );
			$places[] = [
				'place'  => Labels::place( $group[ 'path' ] ),
				'desc'   => \implode( ' ', $desc ),
				'log_id' => $group[ 'newest_id' ],
				'badge'  => FixButton::badges()[ $state ] ?? '',
			];
		}
		return $places;
	}

	private function allows( PageData $data, int $id ) :array {
		$allows = [];
		foreach ( $data->allows() as $allow ) {
			if ( $allow[ 'rule' ] !== $id || $allow[ 'legacy' ] ) {
				continue;
			}
			$param = $allow[ 'param' ];
			$at = $allow[ 'at' ];
			$desc = [ $param === '' ? __( 'Every parameter.', 'wp-simple-firewall' ) : \sprintf( __( 'Parameter %s.', 'wp-simple-firewall' ), $param ) ];
			if ( $at > 0 ) {
				$desc[] = $allow[ 'by' ] === ''
					? \sprintf( __( 'Added %s.', 'wp-simple-firewall' ), Services::WpGeneral()->getTimeStringForDisplay( $at, false ) )
					: \sprintf( __( 'Added %1$s by %2$s.', 'wp-simple-firewall' ), Services::WpGeneral()->getTimeStringForDisplay( $at, false ), $allow[ 'by' ] );
			}
			$allows[] = [
				'place' => Labels::place( $allow[ 'path' ] ),
				'desc'  => \implode( ' ', $desc ),
				'key'   => $allow[ 'key' ],
			];
		}
		return $allows;
	}
}
