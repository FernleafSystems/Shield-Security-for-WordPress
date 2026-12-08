<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	RuleChange,
	Schema
};

/**
 * A site admin's change to the firewall rules, from the Firewall Rules page or a blocked request's fix drawer:
 * - `set_action`: `rule_id` and `rule_action` ('default' for the rule set's own action);
 * - `remove_allow`: `allow`, what identifies the allow (RuleChange::allowKey());
 * - `fix`: `log_id`, `fix` (one of RuleChange::FIXES) and `false_positive` ('Y' or 'N').
 */
class FirewallRuleChange extends BaseAction {

	public const SLUG = 'firewall_rule_change';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$fields = $this->fields();
		$type = $fields->oneOf( 'change', [ 'set_action', 'remove_allow', 'fix' ] );
		$change = new RuleChange();
		$message = __( 'Rule updated', 'wp-simple-firewall' );
		try {
			if ( $type === 'set_action' ) {
				$action = $fields->oneOf( 'rule_action', \array_merge( Schema::ACTIONS, [ 'default' ] ) );
				$change->setAction( $fields->positiveInt( 'rule_id' ), $action === 'default' ? '' : $action );
			}
			elseif ( $type === 'remove_allow' ) {
				$change->removeAllow( $fields->array( 'allow' ) );
			}
			else {
				$fix = $fields->oneOf( 'fix', RuleChange::FIXES );
				$change->fixFromLog( $fields->positiveInt( 'log_id' ), $fix, $fields->flag( 'false_positive', 'Y', 'N' ) );
				if ( $fix === 'none' ) {
					$message = __( 'Reported to the Shield team', 'wp-simple-firewall' );
				}
			}
			$success = true;
		}
		catch ( \InvalidArgumentException $e ) {
			$success = false;
			$message = $e->getMessage();
		}
		catch ( \RuntimeException $e ) {
			$success = false;
			$message = __( 'The firewall rule could not be changed. Please try again.', 'wp-simple-firewall' );
		}
		$this->response()->setPayload( [
			'page_reload' => false,
			'message'     => $message,
		] )->setPayloadSuccess( $success );
	}

	protected function getRequiredDataKeys() :array {
		return [ 'change' ];
	}
}
