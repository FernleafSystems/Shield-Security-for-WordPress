<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

/**
 * What the firewall rules decided for one request.
 */
final class Outcome {

	/**
	 * @param string $action the strongest action across the hits: log, offense or block; '' when nothing matched
	 * @param list<array{id:int, name:string, family:string, action:string, var:string, param:string, value:string,
	 *     excerpt:string}> $hits strongest first
	 * @param string $level the visitor's level; '' when nothing matched
	 */
	public function __construct(
		public readonly string $action,
		public readonly array $hits,
		public readonly string $level
	) {
	}
}
