<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Reports\Components;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\Constants;
use FernleafSystems\Wordpress\Services\Services;

class ReportAreaScansResults extends ReportAreaBase {

	public const SLUG = 'report_area_scans_results';
	public const TEMPLATE = '/reports/areas/scans_results.twig';

	protected function getRenderData() :array {

		$scanCounts = $this->report()->areas_data[ Constants::REPORT_AREA_SCANS ][ $this->action_data[ 'results_type' ] ];

		$totalResults = 0;
		foreach ( $scanCounts as $scanCount ) {
			$totalResults += $scanCount[ 'count' ];
		}

		return [
			'flags'   => [
				'has_results' => $totalResults > 0,
			],
			'hrefs'   => [
				'view_scan_results' => self::con()->plugin_urls->actionsQueueScans(),
			],
			'strings' => [
				'view_scan_results' => __( 'View Scan Results In-Full', 'wp-simple-firewall' ),
				'new_badge'         => __( 'NEW', 'wp-simple-firewall' ),
				/* translators: %s: number of additional items not shown in the list. */
				'and_x_more'        => __( '... and %s more', 'wp-simple-firewall' ),
			],
			'vars'    => [
				'scan_counts'     => $scanCounts,
				'generation_date' => Services::WpGeneral()->getTimeStringForDisplay(),
			],
		];
	}
}
