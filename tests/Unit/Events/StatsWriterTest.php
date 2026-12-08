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
		$controller = $this->installController( $events );
		$writer = new StatsWriterTestWriter();
		$writer->capture( 'some_event' );
		$controller->is_my_upgrade = false;

		$this->assertTrue( $writer->isCommit() );

		$events->asked = false;
		$controller->plugin_deleting = true;
		$this->assertFalse( $writer->isCommit() );
		$this->assertFalse( $events->asked );
	}

	/**
	 * Counts added from outside the events, such as the firewall rules' per-rule counters, are written with the
	 * request's stat events, in the one commit.
	 */
	public function test_added_counts_are_written_with_the_stat_events() :void {
		$events = new StatsWriterTestEvents();
		$controller = $this->installController( $events );
		$controller->is_my_upgrade = false;
		$writer = new StatsWriterTestWriter();

		$writer->capture( 'firewall_block' );
		$writer->addCounts( [ 'fwr:942100:block:anon', 'fwr:941100:log:anon', 'fwr:942100:block:anon', '', 7 ] );
		$writer->shutdown();

		$this->assertSame( [
			'firewall_block'        => 1,
			'fwr:942100:block:anon' => 2,
			'fwr:941100:log:anon'   => 1,
		], $events->committed );
	}

	private function installController( StatsWriterTestEvents $events ) :object {
		return UnitTestControllerFactory::install( null, null, (object)[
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
	}
}

class StatsWriterTestWriter extends StatsWriter {

	public function capture( string $event ) :void {
		$this->captureEvent( $event, [], [ 'stat' => true ] );
	}

	public function shutdown() :void {
		$this->onShutdown();
	}
}

class StatsWriterTestEvents {

	public bool $asked = false;

	public array $committed = [];

	public function isReady() :bool {
		$this->asked = true;
		return true;
	}

	public function commitEvents( array $events ) :bool {
		$this->committed = $events;
		return true;
	}
}
