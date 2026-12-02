<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Zones\Common;

use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class EnumEnabledStatusTest extends BaseUnitTest {

	public function test_to_severity_maps_known_statuses() :void {
		$this->assertSame( 'critical', EnumEnabledStatus::toSeverity( EnumEnabledStatus::BAD ) );
		$this->assertSame( 'warning', EnumEnabledStatus::toSeverity( EnumEnabledStatus::OKAY ) );
		// Only Critical and Important are called out: a protection that's off, or a topic with nothing to rate, isn't.
		$this->assertSame( 'good', EnumEnabledStatus::toSeverity( EnumEnabledStatus::OFF ) );
		$this->assertSame( 'good', EnumEnabledStatus::toSeverity( EnumEnabledStatus::NEUTRAL ) );
		$this->assertSame( 'good', EnumEnabledStatus::toSeverity( EnumEnabledStatus::GOOD ) );
	}

	public function test_to_severity_treats_unknown_statuses_as_good() :void {
		$this->assertSame( 'good', EnumEnabledStatus::toSeverity( 'unknown' ) );
	}
}
