<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support;

class UnitTestZonesComponent {

	private array $zoneComponents;

	public function __construct(
		array $zoneComponents = [
			'secadmin' => true,
		]
	) {
		$this->zoneComponents = $zoneComponents;
	}

	public function enumZoneComponents() :array {
		return $this->zoneComponents;
	}
}
