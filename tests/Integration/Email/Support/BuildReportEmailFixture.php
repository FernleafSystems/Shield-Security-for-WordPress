<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Email\Support;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\BuildAlertDigestContract;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\Constants;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\Data\BuildForScans;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\ReportVO;

/**
 * @phpstan-import-type ScanReportRow from BuildForScans
 */
trait BuildReportEmailFixture {

	protected function buildReportFixture( string $type = Constants::REPORT_TYPE_ALERT ) :ReportVO {
		$con = $this->requireController();

		$report = new ReportVO();
		$report->type = $type;
		$report->interval = 'daily';
		$report->start_at = 1710028800;
		$report->end_at = 1710115199;
		$report->previous_start_at = 1709942400;
		$report->previous_end_at = 1710028799;
		$report->title = $type === Constants::REPORT_TYPE_ALERT ? 'Alert :: Daily :: Auto-Generated' : 'Info :: Daily :: Auto-Generated';
		$report->areas = [
			Constants::REPORT_AREA_SCANS   => [ 'scan_results', 'scan_repairs' ],
			Constants::REPORT_AREA_STATS   => true,
			Constants::REPORT_AREA_CHANGES => true,
		];
		/** @var list<ScanReportRow> $scanResults */
		$scanResults = [
			[
				'slug'                    => 'afs_malware',
				'name'                    => 'Malware Scan',
				'count'                   => 3,
				'new_count'               => 2,
				'available'               => true,
				'colour'                  => 'warning',
				'has_count'               => true,
				'items_total'             => 3,
				'items'                   => [
					[ 'label' => '/wp-content/plugins/bad-plugin/malware.php', 'is_new' => true ],
					[ 'label' => '/wp-content/uploads/suspicious/payload.js', 'is_new' => true ],
					[ 'label' => '/wp-content/uploads/cache/legacy-shell.php', 'is_new' => false ],
				],
				'notification_target_ids' => [ 11, 12 ],
			],
			[
				'slug'                    => 'wpv',
				'name'                    => 'Vulnerability Scan',
				'count'                   => 1,
				'new_count'               => 1,
				'available'               => true,
				'colour'                  => 'warning',
				'has_count'               => true,
				'items_total'             => 1,
				'items'                   => [
					[ 'label' => 'Example Forms v2.4', 'is_new' => true ],
				],
				'notification_target_ids' => [ 23 ],
			],
			[
				'slug'                    => 'apc',
				'name'                    => 'Abandoned Plugins',
				'count'                   => 0,
				'new_count'               => 0,
				'available'               => true,
				'colour'                  => 'success',
				'has_count'               => false,
				'items_total'             => 0,
				'items'                   => [],
				'notification_target_ids' => [],
			],
		];
		$report->areas_data = [
			Constants::REPORT_AREA_SCANS => [
				'scan_results' => $type === Constants::REPORT_TYPE_ALERT ? $scanResults : [ $scanResults[ 1 ] ],
				'scan_repairs' => [
					'scan_item_repair_success' => [
						'name'    => 'Scan Item Repair Success',
						'count'   => 2,
						'repairs' => [
							'/wp-content/plugins/example-plugin/example.php',
							'/wp-content/themes/example-theme/functions.php',
						],
					],
				],
			],
			Constants::REPORT_AREA_STATS => [
				'security' => [
					'title'             => 'Security Stats',
					'has_non_zero_stat' => true,
					'stats'             => [
						'firewall_block' => [ 'count_current_period' => 14, 'count_previous_period' => 7 ],
						'ip_blocked'     => [ 'count_current_period' => 0, 'count_previous_period' => 3 ],
					],
				],
				'user_access' => [
					'stats' => [
						'2fa_verify_success' => [ 'count_current_period' => 0, 'count_previous_period' => 0 ],
					],
				],
			],
			Constants::REPORT_AREA_CHANGES => [],
		];

		$record = $con->db_con->reports->getRecord();
		$record->unique_id = \wp_generate_uuid4();
		$record->created_at = 1710201600;
		$report->record = $record;

		if ( $type === Constants::REPORT_TYPE_ALERT ) {
			$report->alert_digest = ( new BuildAlertDigestContract() )->build( $report );
		}
		else {
			$report->info_headline = [
				'priorities' => [
					[ 'key' => 'vulnerable_assets', 'label' => 'Vulnerabilities', 'count' => 1 ],
					[ 'key' => 'admin_two_factor', 'label' => 'Admin two-factor authentication', 'count' => 1 ],
				],
				'summary' => [
					'title'    => 'Fix now (1) · Review next (1)',
					'subtitle' => 'Current priorities in your Actions Queue.',
					'state'    => 'attention',
					'total_issues' => 2,
				],
				'cards'   => [
					[
						'key'    => 'attention',
						'label'  => 'Actions Queue',
						'value'  => '2 issues need attention',
						'meta'   => 'Includes both Fix now and Review next.',
						'state'  => 'attention',
						'severity' => 'critical',
						'total_issues' => 2,
					],
					[
						'key'    => 'coverage',
						'label'  => 'Configuration Coverage',
						'value'  => '82% configured',
						'meta'   => '1 critical zone, 2 zones need review, 3 zones ready',
						'severity' => 'warning',
						'percentage' => 82,
						'zones'  => [
							'total'    => 6,
							'good'     => 3,
							'warning'  => 2,
							'critical' => 1,
						],
					],
					[
						'key'    => 'scans',
						'label'  => 'Scan Status',
						'value'  => 'Last scan: 3 hours ago',
						'meta'   => 'No scans are currently running.',
						'state'  => 'completed',
						'enqueued_count' => 0,
						'latest_completed_at' => 1710104400,
					],
				],
			];
		}

		return $report;
	}
}
