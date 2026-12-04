<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support;

class UnitTestOptionsComponent {

	/**
	 * The scan settings outside the free plan, as plugin-spec marks them.
	 */
	public const FREE_PLAN_EXCLUDES = [
		'enable_wpvuln_scan',
		'file_scan_areas:malware_php',
		'file_scan_areas:plugins',
		'file_scan_areas:themes',
		'file_scan_areas:wpcontent',
		'file_scan_areas:wproot',
	];

	private array $values;

	/**
	 * @var list<string>
	 */
	private array $outsidePlan;

	/**
	 * @param list<string> $outsidePlan options, or "option:choice", that the plan doesn't include
	 */
	public function __construct( array $values = [], array $outsidePlan = [] ) {
		$this->values = $values;
		$this->outsidePlan = $outsidePlan;
	}

	public function optGet( string $key ) :array {
		return $this->values[ $key ] ?? [];
	}

	/**
	 * @param mixed $value
	 */
	public function optIs( string $key, $value ) :bool {
		return ( $this->values[ $key ] ?? null ) == $value;
	}

	public function optHasAccess( string $key ) :bool {
		return !\in_array( $key, $this->outsidePlan, true );
	}

	public function optValueHasAccess( string $key, string $valueKey ) :bool {
		return $this->optHasAccess( $key ) && !\in_array( $key.':'.$valueKey, $this->outsidePlan, true );
	}
}
