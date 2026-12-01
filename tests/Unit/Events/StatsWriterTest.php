<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Events;

use FernleafSystems\Wordpress\Plugin\Shield\Events\StatsWriter;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\{
	PluginControllerInstaller,
	UnitTestControllerFactory
};

class StatsWriterTest extends BaseUnitTest {

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	/**
	 * The events table is dropped when the plugin is deleted, and asking whether it's ready would create it again.
	 */
	public function test_nothing_is_written_and_the_table_is_left_alone_while_the_plugin_is_deleted() :void {
		$events = new StatsWriterTestEvents();
		$controller = UnitTestControllerFactory::install( null, null, (object)[
			'cfg'    => (object)[
				'properties' => [
					'slug_parent' => 'icwp',
					'slug_plugin' => 'wpsf',
				],
			],
			'db_con' => (object)[
				'events' => $events,
			],
		] );
		$writer = new StatsWriterTestWriter();
		$writer->capture( 'some_event' );
		$controller->is_my_upgrade = false;

		$this->assertTrue( $writer->isCommit() );

		$events->asked = false;
		$controller->plugin_deleting = true;
		$this->assertFalse( $writer->isCommit() );
		$this->assertFalse( $events->asked );
	}
}

class StatsWriterTestWriter extends StatsWriter {

	public function capture( string $event ) :void {
		$this->captureEvent( $event, [], [ 'stat' => true ] );
	}
}

class StatsWriterTestEvents {

	public bool $asked = false;

	public function isReady() :bool {
		$this->asked = true;
		return true;
	}
}
