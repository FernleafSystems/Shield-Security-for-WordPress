<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Reporting;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\Reports\Ops\Record;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\{
	AutoReportCoordinator,
	Constants,
	ReportVO
};
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class AutoReportCoordinatorTest extends TestCase {

	#[\PHPUnit\Framework\Attributes\DataProvider( 'scanOutcomes' )]
	public function test_only_claimed_findings_send_and_the_summary_is_independent( bool $hasNew, bool $claim, array $expected ) :void {
		$coordinator = new class extends AutoReportCoordinator {
			public array $calls = [];
			public bool $hasNew;
			public bool $claim;

			protected function isReportEmailHoldActive() :bool {
				return false;
			}

			protected function isReadyForScanResultNotifications() :bool {
				return true;
			}

			protected function buildScanAlert() :?ReportVO {
				return $this->hasNew ? $this->createReport( Constants::REPORT_TYPE_ALERT ) : null;
			}

			protected function createReport( string $reportType ) :ReportVO {
				$report = new ReportVO();
				$report->type = $reportType;
				return $report;
			}

			protected function buildAndStoreReport( ReportVO $report ) :Record {
				$this->calls[] = 'store:'.$report->type;
				return new Record();
			}

			protected function persistAlertNotifications( ReportVO $report ) :bool {
				$this->calls[] = 'claim';
				return $this->claim;
			}

			protected function sendNotificationEmail( ReportVO $report ) :void {
				$this->calls[] = 'send:'.$report->type;
			}
		};
		$coordinator->hasNew = $hasNew;
		$coordinator->claim = $claim;
		$coordinator->afterScan();
		$this->assertSame( $expected, $coordinator->calls );
		$coordinator->calls = [];
		$coordinator->run();
		$this->assertSame( \array_merge( $expected, [
			'store:'.Constants::REPORT_TYPE_INFO,
			'send:'.Constants::REPORT_TYPE_INFO,
		] ), $coordinator->calls );
	}

	public static function scanOutcomes() :array {
		return [
			'new'     => [ true, true, [ 'claim', 'send:'.Constants::REPORT_TYPE_ALERT ] ],
			'claimed' => [ true, false, [ 'claim' ] ],
			'empty'   => [ false, false, [] ],
		];
	}

	public function test_run_checks_each_automatic_report_independently_before_construction() :void {
		$coordinator = new class extends AutoReportCoordinator {
			public array $calls = [];

			protected function isReportEmailHoldActive() :bool {
				return false;
			}
			private array $ready = [ false, false ];

			protected function isReadyForScanResultNotifications() :bool {
				$this->calls[] = 'ready';
				return \array_shift( $this->ready );
			}

			protected function createReport( string $reportType ) :ReportVO {
				$this->calls[] = 'create:'.$reportType;
				return new ReportVO();
			}
		};

		$coordinator->run();

		$this->assertSame( [ 'ready', 'ready' ], $coordinator->calls );
	}

	public function test_run_builds_no_reports_while_the_report_email_hold_is_active() :void {
		$coordinator = new class extends AutoReportCoordinator {
			public array $calls = [];

			protected function isReportEmailHoldActive() :bool {
				$this->calls[] = 'hold';
				return true;
			}

			protected function isReadyForScanResultNotifications() :bool {
				$this->calls[] = 'ready';
				return true;
			}

			protected function createReport( string $reportType ) :ReportVO {
				$this->calls[] = 'create:'.$reportType;
				return new ReportVO();
			}
		};

		$coordinator->run();

		$this->assertSame( [ 'hold' ], $coordinator->calls );
	}
}
