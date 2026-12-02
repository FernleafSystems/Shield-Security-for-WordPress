<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\IpRuleRecord;

/**
 * What unblocking an address asks before it goes ahead. Unblocking (DeleteRule::unblock()) removes every rule that
 * blocks the address, so for an address blocked by a range it unblocks the whole range: that's said plainly, naming
 * the range.
 */
class UnblockConfirmation {

	/**
	 * @return string the question to ask when it unblocks more than the address; empty for an address blocked only
	 *                by rules of its own, which asks the usual question
	 */
	public function forStatus( IpRuleStatus $status ) :string {
		$ranges = \array_map(
			static fn( IpRuleRecord $rule ) :string => $rule->ipAsSubnetRange(),
			\array_values( \array_filter( $status->getRulesForBlock(), static fn( IpRuleRecord $rule ) :bool => (bool)$rule->is_range ) )
		);
		return empty( $ranges ) ? '' : sprintf(
			/* translators: %s: one or more ranges of IP addresses, such as 203.0.113.0/24 */
			_n(
				'Unblocking this IP address unblocks the whole range %s. Unblock the range?',
				'Unblocking this IP address unblocks the whole ranges %s. Unblock the ranges?',
				\count( $ranges ),
				'wp-simple-firewall'
			),
			\implode( ', ', $ranges )
		);
	}
}
