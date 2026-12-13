<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Reporting;

use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\PluginPathsTrait;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class TwigReportChangeRawPolicyTest extends BaseUnitTest {

	use PluginPathsTrait;

	public function test_report_change_templates_do_not_use_raw_filters() :void {
		$content = \file_get_contents( $this->getPluginFilePath( 'templates/twig/reports/areas/changes/zone_diff.twig' ) );
		$this->assertIsString( $content );
		$this->assertStringNotContainsString( '|raw', $content );
	}
}
