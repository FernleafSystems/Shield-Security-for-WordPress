<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

use Kanopi\Crs\Transforms\TransformInterface;

/**
 * One of the engine's transforms (t:urlDecodeUni, t:htmlEntityDecode, ...), remembering its result for each value it
 * has seen in this request. Many rules run the same transforms over the same arguments, and every transform gives the
 * same result for the same value, so each is worked out once.
 */
final class RememberedTransform implements TransformInterface {

	private string $name;

	private TransformInterface $transform;

	/**
	 * @var array<string, string>
	 */
	private array $results = [];

	/**
	 * @param string $name the name rules use, which for an alias isn't the transform's own
	 */
	public function __construct( string $name, TransformInterface $transform ) {
		$this->name = $name;
		$this->transform = $transform;
	}

	public function name() :string {
		return $this->name;
	}

	public function apply( string $value ) :string {
		return $this->results[ $value ] ??= $this->transform->apply( $value );
	}
}
