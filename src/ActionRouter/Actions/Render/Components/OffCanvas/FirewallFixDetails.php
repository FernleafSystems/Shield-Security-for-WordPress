<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\SecurityAdminNotRequired;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\{
	Labels,
	PageData,
	PlaceState
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\LogRows;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

/**
 * Fixing one blocked request, built from its activity log row. The browser sends back only the row's ID and the choice,
 * so what's saved always matches what was logged.
 *
 * It opens for anyone who can see the activity log; applying a fix needs the security admin, so it says so when this
 * request doesn't have it.
 */
class FirewallFixDetails extends OffCanvasBase {

	use SecurityAdminNotRequired;

	public const SLUG = 'offcanvas_firewall_fix';

	protected function buildCanvasTitle() :string {
		return __( 'Fix a Firewall Block', 'wp-simple-firewall' );
	}

	protected function buildCanvasBody() :string {
		$logId = $this->fields()->positiveInt( 'log_id' );
		$row = ( new LogRows() )->one( $logId, LogRows::BLOCKS );
		$data = new PageData();
		$ruleId = (string)( $row[ 'rule_id' ] ?? '' );
		$rule = \ctype_digit( $ruleId ) ? $data->rule( (int)$ruleId ) : null;

		return self::con()
				   ->comps
				   ->render
				   ->setTemplate( '/wpadmin/components/firewall_rules/fix_drawer.twig' )
				   ->setData( [
					   'strings' => [
						   'gone'         => __( 'This activity log entry is not a block by a rule in the current rule set.', 'wp-simple-firewall' ),
						   'happened'     => __( 'What happened', 'wp-simple-firewall' ),
						   'sent_to'      => __( 'Sent to', 'wp-simple-firewall' ),
						   'parameter'    => __( 'Parameter', 'wp-simple-firewall' ),
						   'where'        => __( 'Where', 'wp-simple-firewall' ),
						   'matched'      => __( 'Matched text', 'wp-simple-firewall' ),
						   'matched_in'   => _x( 'in', 'matched text was found in a value', 'wp-simple-firewall' ),
						   'visitor'      => __( 'Visitor', 'wp-simple-firewall' ),
						   'when'         => __( 'When', 'wp-simple-firewall' ),
						   'what_to_do'   => __( 'What to do', 'wp-simple-firewall' ),
						   'recommended'  => __( 'Recommended', 'wp-simple-firewall' ),
						   'report'       => __( 'Tell the Shield team this was a false positive', 'wp-simple-firewall' ),
						   'report_help'  => __( 'Sends the rule, the page and parameter names, what you changed, and the counts above. Never the matched text or anything about the visitor.', 'wp-simple-firewall' ),
						   'needs_pin'    => __( 'Applying a change needs the security admin PIN.', 'wp-simple-firewall' ),
						   'apply'        => __( 'Apply', 'wp-simple-firewall' ),
						   'undo'         => __( 'Undo', 'wp-simple-firewall' ),
					   ],
					   'vars'    => $rule === null ? [ 'fix' => null ] : $this->fixVars( $logId, $row, $rule, $data ),
					   'flags'   => [
						   'needs_pin' => !self::con()->this_req->is_security_admin,
					   ],
				   ] )
				   ->render();
	}

	private function fixVars( int $logId, array $row, array $rule, PageData $data ) :array {
		$ruleId = (int)$rule[ 'id' ];
		$path = (string)( $row[ 'path' ] ?? '' );
		$arg = (string)( $row[ 'arg' ] ?? '' );
		$param = (string)( $row[ 'param' ] ?? '' );
		$isOffense = ( $row[ 'event' ] ?? '' ) === 'firewall_offense';
		$ago = Timestamp::Relative( (int)$row[ 'created_at' ] );

		$visitor = \ucfirst( Labels::level( (string)( $row[ 'visitor' ] ?? 'anon' ) ) );
		if ( ( $row[ 'captcha' ] ?? '' ) === 'passed' ) {
			$visitor = \sprintf( __( '%s, passed silentCAPTCHA', 'wp-simple-firewall' ), $visitor );
		}

		return [
			'fix'     => [
				'log_id'  => $logId,
				'title'   => $rule[ 'name' ],
				'desc'    => Labels::ruleLine( $ruleId, $isOffense
					? \sprintf( __( 'Gave this request an offense %s', 'wp-simple-firewall' ), $ago )
					: \sprintf( __( 'Blocked this request %s', 'wp-simple-firewall' ), $ago ) ),
				'place'   => Labels::place( $path ),
				'arg'     => $arg,
				'param'   => $param,
				'term'    => (string)( $row[ 'term' ] ?? '' ),
				'value'   => (string)( $row[ 'value' ] ?? '' ),
				'visitor' => $visitor,
				'when'    => Services::WpGeneral()->getTimeStringForDisplay( (int)$row[ 'created_at' ] ),
				'count'   => $this->howOften( $data, $ruleId, $path, $arg ),
				'others'  => $this->others( (string)( $row[ 'others' ] ?? '' ) ),
				'done'    => $this->alreadyDone( $data, $ruleId, $path, $arg ),
				'choices' => $this->choices( $path, $arg, $param ),
			],
		];
	}

	/**
	 * The place's blocks and offenses together, as the Blocked requests tab groups them.
	 */
	private function howOften( PageData $data, int $ruleId, string $path, string $arg ) :string {
		foreach ( $data->blockedGroups() as $group ) {
			if ( $group[ 'rule' ] === $ruleId && $group[ 'path' ] === $path && $group[ 'arg' ] === $arg ) {
				$count = $group[ 'count' ];
				$levels = Labels::levels( $group[ 'levels' ] );
				return $arg === ''
					? \sprintf( _n( 'In the last 30 days, this rule matched %1$d request sent to the same place: %2$s.', 'In the last 30 days, this rule matched %1$d requests sent to the same place: %2$s.', $count, 'wp-simple-firewall' ), $count, $levels )
					: \sprintf( _n( 'In the last 30 days, this rule matched the same parameter, sent to the same place, in %1$d request: %2$s.', 'In the last 30 days, this rule matched the same parameter, sent to the same place, in %1$d requests: %2$s.', $count, 'wp-simple-firewall' ), $count, $levels );
			}
		}
		return '';
	}

	/**
	 * HTML, escaped here around the rule IDs.
	 */
	private function others( string $others ) :string {
		$ids = \array_map(
			fn( string $id ) => Labels::ruleCode( (int)$id ),
			\array_values( \array_filter( \explode( ',', $others ), 'ctype_digit' ) )
		);
		if ( empty( $ids ) ) {
			return '';
		}
		return \count( $ids ) === 1
			? \sprintf( esc_html__( 'Rule %s also matched this request. If it’s blocked again after this fix, that block will have its own Fix button.', 'wp-simple-firewall' ), $ids[ 0 ] )
			: \sprintf( esc_html__( 'Rules %s also matched this request. If it’s blocked again after this fix, that block will have its own Fix button.', 'wp-simple-firewall' ), wp_sprintf_l( '%l', $ids ) );
	}

	/**
	 * What the site already did about this place, and how to undo it, or null when nothing has been done.
	 */
	private function alreadyDone( PageData $data, int $ruleId, string $path, string $arg ) :?array {
		$place = $data->placeState( $ruleId, $path, $arg );
		if ( $place[ 'state' ] === PlaceState::ALLOWED ) {
			$allow = $place[ 'allow' ];
			$at = $allow[ 'at' ];
			$placed = Labels::place( $path );
			$where = $placed[ 'kind' ].' '.$placed[ 'name' ];
			$what = !$allow[ 'page' ]
				? \sprintf( __( 'Parameter %1$s is already whitelisted on %2$s, for this rule.', 'wp-simple-firewall' ), $arg, $where )
				: \sprintf( __( 'Every parameter is already whitelisted on %s, for this rule.', 'wp-simple-firewall' ), $where );
			if ( $at > 0 ) {
				$when = Services::WpGeneral()->getTimeStringForDisplay( $at, false );
				$what .= ' '.( $allow[ 'by' ] === ''
						? \sprintf( __( 'Whitelisted on %s.', 'wp-simple-firewall' ), $when )
						: \sprintf( __( 'Whitelisted on %1$s by %2$s.', 'wp-simple-firewall' ), $when, $allow[ 'by' ] ) );
			}
			return [
				'text' => $what,
				'undo' => [ 'change' => 'remove_allow', 'allow' => $allow[ 'key' ] ],
			];
		}
		if ( $place[ 'state' ] !== '' ) {
			return [
				'text' => \sprintf( __( 'This rule is already set to %s.', 'wp-simple-firewall' ), Labels::action( $place[ 'state' ] ) ),
				// Back to the rule set's action, for this rule, as "Use default" does.
				'undo' => [ 'change' => 'set_action', 'rule_id' => $ruleId, 'rule_action' => 'default' ],
			];
		}
		return null;
	}

	/**
	 * Narrowest first, each saying where it applies. Allowing the parameter needs the match to have been in one.
	 * Labels and help are HTML, escaped here around the code they show.
	 */
	private function choices( string $path, string $arg, string $param ) :array {
		$place = Labels::placeHtml( $path );
		$choices = [];
		if ( $arg !== '' ) {
			$help = [ esc_html__( 'For this rule only. It still checks every other parameter there.', 'wp-simple-firewall' ) ];
			if ( $param !== '' && $param !== $arg ) {
				$help[] = \sprintf( esc_html__( 'Covers %1$s and everything in it, such as %2$s.', 'wp-simple-firewall' ),
					'<code>'.esc_html( $arg ).'</code>', '<code>'.esc_html( $param ).'</code>' );
			}
			$choices[] = [
				'value'       => 'allow_param',
				'label'       => \sprintf( esc_html__( 'Whitelist parameter %1$s on %2$s', 'wp-simple-firewall' ), '<code>'.esc_html( $arg ).'</code>', $place ),
				'recommended' => true,
				'help'        => \implode( ' ', $help ),
			];
		}
		$choices[] = [
			'value'       => 'allow_page',
			'label'       => \sprintf( esc_html__( 'Whitelist every parameter on %s', 'wp-simple-firewall' ), $place ),
			'recommended' => false,
			'help'        => esc_html__( 'For this rule only, and for everything sent there, headers included. Other rules still check it.', 'wp-simple-firewall' ),
		];
		foreach ( [
			'log'  => [ __( 'Log only, everywhere', 'wp-simple-firewall' ), __( 'This rule stops blocking, and only records what it finds.', 'wp-simple-firewall' ) ],
			'off'  => [ __( 'Turn this rule off, everywhere', 'wp-simple-firewall' ), '' ],
			'none' => [ __( 'Leave the rule as it is', 'wp-simple-firewall' ), '' ],
		] as $value => [ $label, $help ] ) {
			$choices[] = [
				'value'       => $value,
				'label'       => esc_html( $label ),
				'recommended' => false,
				'help'        => esc_html( $help ),
			];
		}
		return $choices;
	}
}
