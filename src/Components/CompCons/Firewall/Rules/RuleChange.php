<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Reports\{
	DayReport,
	Reduce,
	Sender
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\InstallationID;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Every change a site admin makes to the firewall rules: a rule's action, from the Firewall Rules page, or a fix for a
 * blocked request, from its activity-log row. Each is saved in one option store, which recompiles the set, and written
 * to the activity log as `firewall_rule_changed`. Everything a change needs is worked out before any option is set, so
 * a change that fails sets nothing.
 */
class RuleChange {

	use PluginControllerConsumer;

	/**
	 * What can be done about a blocked request: allow its parameter, or the rule on that page; set the rule to Log or
	 * Off everywhere; or leave the rule as it is, only reporting it.
	 */
	public const FIXES = [ 'allow_param', 'allow_page', 'log', 'off', 'none' ];

	/**
	 * @param string $action one of Schema::ACTIONS, or '' for the rule set's own action
	 * @throws \InvalidArgumentException
	 */
	public function setAction( int $rule, string $action ) :void {
		$this->requireRule( $rule );
		if ( $action !== '' && !\in_array( $action, Schema::ACTIONS, true ) ) {
			throw new \InvalidArgumentException( __( 'Unknown action.', 'wp-simple-firewall' ) );
		}
		$overrides = self::con()->opts->optGet( 'fw_rule_overrides' );
		if ( $action === '' ) {
			unset( $overrides[ (string)$rule ] );
		}
		else {
			$overrides[ (string)$rule ] = $action;
		}
		self::con()->opts->optSet( 'fw_rule_overrides', $overrides )->store();
		$this->record( (string)$rule, $action === '' ? 'action_reset' : 'action', '', '', $action, false );
	}

	/**
	 * @throws \InvalidArgumentException when the site has no such allow
	 */
	public function removeAllow( array $allow ) :void {
		$allows = \array_filter( self::con()->opts->optGet( 'fw_rule_allows' ), [ Compiler::class, 'isAllow' ] );
		$kept = \array_values( \array_filter( $allows, fn( array $a ) => !self::sameAllow( $a, $allow ) ) );
		if ( \count( $kept ) === \count( $allows ) ) {
			throw new \InvalidArgumentException( __( 'That is not on the whitelist.', 'wp-simple-firewall' ) );
		}
		self::con()->opts->optSet( 'fw_rule_allows', $kept )->store();
		$this->record( (string)(int)$allow[ 'rule' ], 'allow_removed', (string)( $allow[ 'path' ] ?? '' ), (string)( $allow[ 'param' ] ?? '' ), '', false );
	}

	/**
	 * Fixes the rule that blocked, or gave an offense to, the request on this activity-log row.
	 *
	 * @param string $fix one of FIXES
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException when the false-positive report can't be read; nothing is changed
	 */
	public function fixFromLog( int $logId, string $fix, bool $falsePositive ) :void {
		$row = ( new LogRows() )->one( $logId, LogRows::BLOCKS );
		if ( $row === null || !\ctype_digit( (string)( $row[ 'rule_id' ] ?? '' ) ) ) {
			throw new \InvalidArgumentException( __( 'This activity log entry is not a firewall rule block.', 'wp-simple-firewall' ) );
		}
		$rule = (int)$row[ 'rule_id' ];
		$this->requireRule( $rule );
		$path = (string)( $row[ 'path' ] ?? '' );
		$arg = (string)( $row[ 'arg' ] ?? '' );
		if ( !\in_array( $fix, self::FIXES, true ) ) {
			throw new \InvalidArgumentException( __( 'Unknown fix.', 'wp-simple-firewall' ) );
		}
		if ( $fix === 'none' && !$falsePositive ) {
			throw new \InvalidArgumentException( __( 'Nothing to change.', 'wp-simple-firewall' ) );
		}
		if ( ( $fix === 'allow_param' && ( $path === '' || $arg === '' ) ) || ( $fix === 'allow_page' && $path === '' ) ) {
			throw new \InvalidArgumentException( __( 'This block has no parameter to whitelist.', 'wp-simple-firewall' ) );
		}

		$change = \in_array( $fix, [ 'log', 'off' ], true ) ? 'action' : $fix;
		$action = $change === 'action' ? $fix : '';
		$report = $falsePositive ? $this->falsePositive( $rule, $change, $action, $path, $arg ) : null;

		$opts = self::con()->opts;
		if ( $fix === 'allow_param' || $fix === 'allow_page' ) {
			$allow = [ 'rule' => $rule, 'path' => $path ] + ( $fix === 'allow_param' ? [ 'param' => $arg ] : [ 'page' => true ] );
			$allows = \array_values( \array_filter( $opts->optGet( 'fw_rule_allows' ), [ Compiler::class, 'isAllow' ] ) );
			if ( empty( \array_filter( $allows, fn( array $a ) => self::sameAllow( $a, $allow ) ) ) ) {
				$allows[] = $allow + [
					'at' => Services::Request()->ts(),
					'by' => (string)Services::WpUsers()->getCurrentWpUsername(),
				];
			}
			$opts->optSet( 'fw_rule_allows', $allows );
		}
		elseif ( $change === 'action' ) {
			$overrides = $opts->optGet( 'fw_rule_overrides' );
			$overrides[ (string)$rule ] = $action;
			$opts->optSet( 'fw_rule_overrides', $overrides );
		}
		if ( $report !== null ) {
			$state = $opts->optGet( 'fw_rules_state' );
			$state[ 'fp_pending' ] = Sender::queued( $state[ 'fp_pending' ] ?? [], $report );
			$opts->optSet( 'fw_rules_state', $state );
		}
		$opts->store();
		$this->record( (string)$rule, $change, $path, $arg, $action, $falsePositive );
	}

	/**
	 * Whether two allows are the same allow. When and by whom it was made don't count.
	 */
	public static function sameAllow( array $a, array $b ) :bool {
		return (int)( $a[ 'rule' ] ?? -1 ) === (int)( $b[ 'rule' ] ?? -2 )
			   && ( $a[ 'path' ] ?? null ) === ( $b[ 'path' ] ?? null )
			   && ( $a[ 'param' ] ?? null ) === ( $b[ 'param' ] ?? null )
			   && !empty( $a[ 'page' ] ) === !empty( $b[ 'page' ] )
			   && !empty( $a[ 'legacy' ] ) === !empty( $b[ 'legacy' ] );
	}

	/**
	 * What identifies an allow, as sameAllow() compares them: its fields as stored, without when and by whom.
	 */
	public static function allowKey( array $allow ) :array {
		return \array_intersect_key( $allow, \array_flip( [ 'rule', 'path', 'param', 'page', 'legacy' ] ) );
	}

	/**
	 * The report as the API is sent it, whenever that is: made under this plugin and rule set, reduced as day reports
	 * are, with this place's last 30 days, so it stands on its own.
	 */
	private function falsePositive( int $rule, string $change, string $action, string $path, string $arg ) :array {
		$now = Services::Request()->ts();
		$rows = ( new LogRows() )->read(
			LogRows::BLOCKS,
			[ 'visitor', 'captcha', 'standing' ],
			$now - 30*\DAY_IN_SECONDS,
			$now + 1,
			DayReport::MAX_BLOCK_ROWS,
			[ 'rule_id' => (string)$rule, 'path' => $path, 'arg' => $arg ]
		);
		$set = ( new RuleSetStore() )->current();
		return [
			'format'   => 1,
			'install'  => ( new InstallationID() )->id(),
			'plugin'   => self::con()->cfg->version(),
			'sequence' => $set === null ? 0 : $set->sequence,
			'report'   => [
				'id'          => \bin2hex( \random_bytes( 8 ) ),
				'at'          => \gmdate( 'Y-m-d\TH:i:s\Z', $now ),
				'rule'        => $rule,
				'change'      => $change,
				'action'      => $change === 'action' ? $action : null,
				'path'        => Reduce::path( $path ),
				'param'       => $arg === '' ? '' : Reduce::name( $arg ),
				'requests30d' => \count( $rows ),
				'trusted30d'  => \count( \array_filter( $rows, [ DayReport::class, 'isTrusted' ] ) ),
			],
		];
	}

	private function record( string $ruleId, string $change, string $path, string $param, string $action, bool $falsePositive ) :void {
		self::con()->comps->events->fireEvent( 'firewall_rule_changed', [
			'audit_params' => [
				'rule_id'        => $ruleId,
				'change'         => $change,
				'path'           => $path,
				'param'          => $param,
				'action'         => $action,
				'false_positive' => $falsePositive ? 'Y' : 'N',
			],
		] );
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	private function requireRule( int $rule ) :void {
		$set = ( new RuleSetStore() )->current();
		if ( $set === null || !isset( $set->detectionRules()[ $rule ] ) ) {
			throw new \InvalidArgumentException( __( 'This rule is not in the current rule set.', 'wp-simple-firewall' ) );
		}
	}
}
