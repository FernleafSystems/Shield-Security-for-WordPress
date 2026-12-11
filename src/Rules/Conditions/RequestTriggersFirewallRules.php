<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rules\Conditions;

use FernleafSystems\Wordpress\Plugin\Shield\Rules\WPHooksOrder;

/**
 * Does the request trigger a firewall rule? Only requests with something to inspect are checked. REST requests are
 * handed on to be checked once WordPress has authenticated them, so this returns false for them here.
 */
class RequestTriggersFirewallRules extends Base {

	use Traits\TypeRequest;

	public const SLUG = 'request_triggers_firewall_rules';

	public static function MinimumHook() :int {
		return WPHooksOrder::INIT;
	}

	public function getDescription() :string {
		return __( 'Does the request trigger any of the firewall rules.', 'wp-simple-firewall' );
	}

	protected function execConditionCheck() :bool {
		$fw = self::con()->comps->firewall_rules;
		if ( !$fw->isEnabled() || !$fw->requestHasSomethingToInspect() ) {
			return false;
		}
		if ( $fw->isRestRequest() ) {
			$fw->inspectRestOnceAuthenticated();
			return false;
		}
		return $fw->inspectAndRecord();
	}
}
