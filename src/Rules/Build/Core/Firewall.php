<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rules\Build\Core;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Rules\{
	Conditions,
	Enum,
	Responses
};

class Firewall extends BuildRuleCoreShieldBase {

	use PluginControllerConsumer;

	public const SLUG = 'shield/firewall';

	protected function getName() :string {
		return __( 'Firewall', 'wp-simple-firewall' );
	}

	protected function getDescription() :string {
		return __( 'Check requests against the firewall rules.', 'wp-simple-firewall' );
	}

	protected function getConditions() :array {
		return [
			'logic'      => Enum\EnumLogic::LOGIC_AND,
			'conditions' => [
				[
					'conditions' => Conditions\RequestBypassesAllRestrictions::class,
					'logic'      => Enum\EnumLogic::LOGIC_INVERT
				],
				[
					'conditions' => Conditions\RequestTriggersFirewallRules::class,
				],
			]
		];
	}

	/**
	 * One response acts on the outcome: it fires the event for the strongest action and shows the block page only
	 * for Block.
	 */
	protected function getResponses() :array {
		return [
			[
				'response' => Responses\FirewallRulesResponse::class,
				'params'   => [],
			],
		];
	}

	public static function eventResponseDefinition( array $auditParamsMap, array $auditParams = [] ) :array {
		$response = [
			'response' => Responses\EventFire::class,
			'params'   => [
				'event'         => 'firewall_block',
				'offense_count' => 1,
				'block'         => false,
			],
		];
		if ( $auditParamsMap !== [] ) {
			$response[ 'params' ][ 'audit_params_map' ] = $auditParamsMap;
		}
		if ( $auditParams !== [] ) {
			$response[ 'params' ][ 'audit_params' ] = $auditParams;
		}
		return $response;
	}
}
