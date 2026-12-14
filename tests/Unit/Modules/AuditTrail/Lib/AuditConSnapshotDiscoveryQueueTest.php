<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\AuditTrail\Lib;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Snapshots\Ops\Record;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Auditors;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\AuditCon;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\Snapshots\Queues\SnapshotDiscovery;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class AuditConSnapshotDiscoveryQueueTest extends BaseUnitTest {

	public function testDailyCronOnlyQueuesMissingSupportedSnapshots() :void {
		$subject = new TestAuditCon( [
			new Auditors\Pages(),
			new Auditors\Comments(),
			new Auditors\Posts(),
			new Auditors\Emails(),
		], [ 'pages' ] );
		$queue = $this->runDailyCron( $subject );

		$this->assertSame( [ 'pages', 'posts' ], $subject->snapshotLookups );
		$this->assertSame( [ 'posts' ], $queue->queued );
		$this->assertSame( 1, $queue->saveCount );
		$this->assertSame( 1, $queue->dispatchCount );
	}

	public function testCompleteSnapshotsDoNotDispatchAnEmptyQueue() :void {
		$subject = new TestAuditCon( [
			new Auditors\Pages(),
			new Auditors\Comments(),
			new Auditors\Emails(),
		], [ 'pages' ] );
		$queue = $this->runDailyCron( $subject );

		$this->assertSame( [ 'pages' ], $subject->snapshotLookups );
		$this->assertSame( [], $queue->queued );
		$this->assertSame( 0, $queue->saveCount );
		$this->assertSame( 0, $queue->dispatchCount );
	}

	public function testPreviouslySavedBatchCanResumeWithoutNewItems() :void {
		$queue = $this->runDailyCron( new TestAuditCon( [ new Auditors\Pages() ], [ 'pages' ] ), true );

		$this->assertSame( 0, $queue->saveCount );
		$this->assertSame( 1, $queue->dispatchCount );
	}

	private function runDailyCron( TestAuditCon $subject, bool $savedBatch = false ) :RecordingSnapshotDiscovery {
		Functions\when( '__' )->returnArg();
		$queue = ( new \ReflectionClass( RecordingSnapshotDiscovery::class ) )
			->newInstanceWithoutConstructor();
		$queue->savedBatch = $savedBatch;

		$queueProperty = new \ReflectionProperty( AuditCon::class, 'snapshotDiscoveryQueue' );
		$queueProperty->setAccessible( true );
		$queueProperty->setValue( $subject, $queue );

		$subject->runDailyCron();

		return $queue;
	}
}

class TestAuditCon extends AuditCon {

	/**
	 * @var list<Auditors\Base>
	 */
	private array $testAuditors;

	/**
	 * @var list<string>
	 */
	private array $existingSnapshotSlugs;

	/**
	 * @var list<string>
	 */
	public array $snapshotLookups = [];

	/**
	 * @param list<Auditors\Base> $auditors
	 * @param list<string>        $existingSnapshotSlugs
	 */
	public function __construct( array $auditors, array $existingSnapshotSlugs ) {
		$this->testAuditors = $auditors;
		$this->existingSnapshotSlugs = $existingSnapshotSlugs;
	}

	public function getAuditors() :array {
		return $this->testAuditors;
	}

	public function getSnapshot( string $slug ) :Record {
		$this->snapshotLookups[] = $slug;
		if ( !\in_array( $slug, $this->existingSnapshotSlugs, true ) ) {
			throw new \Exception();
		}
		return new Record();
	}
}

class RecordingSnapshotDiscovery extends SnapshotDiscovery {

	/**
	 * @var list<string>
	 */
	public array $queued = [];
	public int $saveCount = 0;
	public int $dispatchCount = 0;
	public bool $savedBatch = false;

	public function is_queued() {
		return $this->savedBatch;
	}

	public function push_to_queue( $data ) :self {
		$this->queued[] = $data;
		return $this;
	}

	public function save() :self {
		$this->saveCount++;
		return $this;
	}

	public function dispatch() {
		$this->dispatchCount++;
		return $this;
	}
}
