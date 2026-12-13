<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\HackGuard\Scan\Results\Retrieve;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\LatestScanResultWheresBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	McpTestControllerFactory,
	PluginControllerInstaller
};

class LatestScanResultWheresBuilderTest extends BaseUnitTest {

	protected function setUp() :void {
		parent::setUp();
		McpTestControllerFactory::install( [], true );
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	public function test_rechecks_keep_predicted_results_available() :void {
		$builder = new LatestScanResultWheresBuilder();

		$this->assertSame( [
			"`ri`.`scan`='afs'",
			"`ri`.`auto_filtered_at`=0",
			"`ri`.`ignored_at`=0",
			"`ri`.`resolved_at`=0",
		], $builder->forActiveProblems( 'afs', true ) );

		$this->assertSame( [
			"`ri`.`scan`='afs'",
			"`ri`.`resolved_at`=0",
		], $builder->forLatestResults( 'afs' ) );
	}

	public function test_show_predictions_and_ignored_only_each_bypass_the_default_prediction_filter() :void {
		$builder = new LatestScanResultWheresBuilder( true );

		$this->assertSame( [
			"`ri`.`scan`='afs'",
			"`ri`.`auto_filtered_at`=0",
			"`ri`.`resolution_reason`!='clean_rescan'",
			"`ri`.`resolution_reason`!='asset_replaced'",
			"`ri`.`ignored_at`=0",
			"(`ri`.`resolved_at`=0 OR `ri`.`resolution_reason`!='repaired')",
			"(`ri`.`resolved_at`=0 OR `ri`.`resolution_reason`!='deleted')",
		], $builder->forResultsDisplayWithOptions( 'afs', [ 'include_predicted_clean' => true ] ) );

		$this->assertSame( [
			"`ri`.`scan`='afs'",
			"`ri`.`auto_filtered_at`=0",
			"`ri`.`resolution_reason`!='clean_rescan'",
			"`ri`.`resolution_reason`!='asset_replaced'",
			"`ri`.`ignored_at`>0",
			"(`ri`.`resolved_at`=0 OR `ri`.`resolution_reason`!='repaired')",
			"(`ri`.`resolved_at`=0 OR `ri`.`resolution_reason`!='deleted')",
		], $builder->forResultsDisplayWithOptions( 'afs', [
			'include_ignored' => true,
			'ignored_only'    => true,
		] ) );
	}
}
