<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rules\Responses;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\Ops\Update;
use FernleafSystems\Wordpress\Services\Services;

class UpdateIpRuleLastAccessAt extends Base {

	public const SLUG = 'update_ip_rule_last_access_at';

	/**
	 * Readers of last_access_at work in hours and days, so a rule seen within this window isn't written again.
	 */
	private const MIN_INTERVAL = 60;

	public function execResponse() :void {
		$now = Services::Request()->ts();
		foreach ( $this->req->getIpStatus()->getRules() as $rule ) {
			if ( $now - $rule->last_access_at >= self::MIN_INTERVAL ) {
				/** @var Update $updater */
				$updater = self::con()->db_con->ip_rules->getQueryUpdater();
				$updater->updateLastAccessAt( $rule );
			}
		}
	}
}
