<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldNetApi;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\Bots\ShieldNET\BuildCanonicalEvidence;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\Bots\ShieldNET\BuildLegacySignals;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\TestDataFactory;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

class IpTelemetryBuildersTest extends ShieldIntegrationTestCase {

	public function testOutgoingCronGetsNoPayloadAfterAnInPlaceUpgrade() :void {
		$this->requireDb( 'bot_signals' );
		$this->requireDb( 'ips' );
		TestDataFactory::insertBotSignal( '198.51.100.41', [ 'auth_at' => Services::Request()->ts() ] );

		// The outgoing controller checks for an empty batch before loading either sender.
		$this->assertSame( [], ( new BuildCanonicalEvidence() )->build() );
		$this->assertSame( [], ( new BuildLegacySignals() )->build() );
	}
}
