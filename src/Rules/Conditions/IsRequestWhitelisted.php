<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rules\Conditions;

use FernleafSystems\Wordpress\Plugin\Shield\Rules\Enum\EnumLogic;

class IsRequestWhitelisted extends Base {

	use Traits\TypeShield;

	public const SLUG = 'is_request_whitelisted';

	public function getDescription() :string {
		return __( "Is the request whitelisted?", 'wp-simple-firewall' );
	}

	protected function execConditionCheck() :bool {
		// A forwarded address can identify a provider without proving the request came from it.
		$request = $this->req->request;
		$visitor = $request->getIpDetector()->getPublicRequestIPData();
		return $visitor[ 'source' ] === 'REMOTE_ADDR'
			   && $visitor[ 'ip' ] === $request->server( 'REMOTE_ADDR' )
			   && $visitor[ 'ip' ] === $this->req->ip
			   && $visitor[ 'ip_id' ] === $this->req->ip_id;
	}

	protected function getSubConditions() :array {
		return [
			'logic'      => EnumLogic::LOGIC_OR,
			'conditions' => [
				[
					'conditions' => ShieldRestrictionsEnabled::class,
					'logic'      => EnumLogic::LOGIC_INVERT,
				],
				[
					'logic'      => EnumLogic::LOGIC_AND,
					'conditions' => [
						[ 'conditions' => $this->getDefaultConditionCheckCallable() ],
						[ 'conditions' => IsTrustedBot::class ],
					],
				],
				[
					'conditions' => RequestIsPathWhitelisted::class,
				],
				[
					'conditions' => IsIpWhitelisted::class,
				],
			]
		];
	}
}
