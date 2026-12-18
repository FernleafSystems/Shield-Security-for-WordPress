<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Reports\Contexts;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\ReportFrequency;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Controller\{
	Apc,
	Wpv
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\{
	Constants,
	ReportVO
};
use FernleafSystems\Wordpress\Services\Services;

class EmailReportInfo extends EmailReportBase {

	public const SLUG = 'email_report_info';
	public const TEMPLATE = '/email/reports/info_report.twig';

	public static function subject( ReportVO $report ) :string {
		return \sprintf(
			/* translators: %1$s: report frequency and type, %2$s: current status */
			__( '%1$s — %2$s', 'wp-simple-firewall' ),
			self::category( $report ),
			self::title( $report )
		);
	}

	private static function title( ReportVO $report ) :string {
		$summary = $report->info_headline[ 'summary' ];
		return $summary[ 'total_issues' ] > 0 ? $summary[ 'title' ] : __( 'No issues need your attention', 'wp-simple-firewall' );
	}

	private static function category( ReportVO $report ) :string {
		return $report->interval === ReportFrequency::DAILY
			? __( 'Daily security summary', 'wp-simple-firewall' )
			: __( 'Weekly security summary', 'wp-simple-firewall' );
	}

	/**
	 * @return array{
	 *   vars:array{
	 *     accent:string,ink:string,button_text:string,site:string,report_url:string,period:string,review_url:string,
	 *     priorities:list<array{label:string,detail:string}>,
	 *     metrics:list<array{label:string,current:int,previous:int,current_width:int,previous_width:int}>,
	 *     activity:list<string>
	 *   },
	 *   strings:array{category:string,title:string,timestamp:string,vs:string,review:string,full:string,activity:string,current:string,previous:string}
	 * }
	 */
	protected function getBodyData() :array {
		$report = $this->report();
		$headline = $report->info_headline;
		$scan = \array_column( $headline[ 'cards' ], null, 'key' )[ 'scans' ];
		$daily = $report->interval === ReportFrequency::DAILY;
		$data = $report->areas_data;
		$stats = $data[ Constants::REPORT_AREA_STATS ];
		$scans = $data[ Constants::REPORT_AREA_SCANS ];
		$WP = Services::WpGeneral();
		$period = $WP->getTimeStringForDisplay( $report->start_at, false );
		if ( !$daily ) {
			$period .= ' – '.$WP->getTimeStringForDisplay( $report->end_at, false );
		}

		$accent = '#116341';
		return [
			'vars'    => [
				'accent'      => $accent,
				'ink'         => $accent,
				'button_text' => '#fff',
				'site'        => $this->siteName(),
				'report_url'  => self::con()->comps->reports->getReportURL( $report->record->unique_id ),
				'period'      => $period,
				'review_url'  => $headline[ 'summary' ][ 'total_issues' ] > 0 ? self::con()->plugin_urls->actionsQueueScans( '' ) : '',
				'priorities'  => $this->priorities( $headline[ 'priorities' ], $scans[ 'scan_results' ] ),
				'metrics'     => $this->metrics( $stats ),
				'activity'    => $this->activity( $stats, $scans[ 'scan_repairs' ] ),
			],
			'strings' => [
				'category'  => self::category( $report ),
				'title'     => self::title( $report ),
				'timestamp' => $scan[ 'state' ] === 'completed'
					? \sprintf(
						/* translators: %s: date and time of the most recently completed scan. */
						__( 'Latest scan completed %s', 'wp-simple-firewall' ),
						$WP->getTimeStringForDisplay( $scan[ 'latest_completed_at' ] )
					)
					: $scan[ 'value' ],
				'vs'        => __( 'vs', 'wp-simple-firewall' ),
				'review'    => __( 'Review issues', 'wp-simple-firewall' ),
				'full'      => __( 'View full report', 'wp-simple-firewall' ),
				'activity'   => __( 'Security activity', 'wp-simple-firewall' ),
				'current'   => $daily ? __( 'Report day', 'wp-simple-firewall' ) : __( 'Report week', 'wp-simple-firewall' ),
				'previous'  => $daily ? __( 'Previous day', 'wp-simple-firewall' ) : __( 'Previous week', 'wp-simple-firewall' ),
			],
		];
	}

	/**
	 * @return list<array{label:string,detail:string}>
	 */
	private function priorities( array $items, array $results ) :array {
		$scans = \array_column( $results, null, 'slug' );
		$lines = [];
		foreach ( $items as $item ) {
			$label = $item[ 'label' ];
			$detail = (string)$item[ 'count' ];
			$vulnerable = $item[ 'key' ] === 'vulnerable_assets';
			if ( $vulnerable || $item[ 'key' ] === 'abandoned' ) {
				$row = $scans[ $vulnerable ? Wpv::SCAN_SLUG : Apc::SCAN_SLUG ] ?? null;
				if ( $item[ 'count' ] === 1 && $row !== null && $row[ 'count' ] === 1 && $row[ 'items' ] !== [] ) {
					$label = $row[ 'items' ][ 0 ][ 'label' ];
					$detail = $vulnerable
						? __( 'Known vulnerability. Check for an update.', 'wp-simple-firewall' )
						: __( 'Possibly abandoned. Check whether you still need it.', 'wp-simple-firewall' );
				}
			}
			$lines[] = [ 'label' => $label, 'detail' => $detail ];
		}
		return $lines;
	}

	/**
	 * @return list<array{label:string,current:int,previous:int,current_width:int,previous_width:int}>
	 */
	private function metrics( array $stats ) :array {
		$rows = [];
		foreach ( [
			[ 'security', 'firewall_block', __( 'Firewall blocks', 'wp-simple-firewall' ) ],
			[ 'security', 'ip_blocked', __( 'IP blocks', 'wp-simple-firewall' ) ],
			[ 'user_access', '2fa_verify_success', __( 'Successful 2FA checks', 'wp-simple-firewall' ) ],
		] as [ $group, $event, $label ] ) {
			$counts = $stats[ $group ][ 'stats' ][ $event ] ?? null;
			if ( $counts === null ) {
				continue;
			}
			$current = (int)$counts[ 'count_current_period' ];
			$previous = (int)$counts[ 'count_previous_period' ];
			$max = \max( $current, $previous );
			if ( $max === 0 ) {
				continue;
			}
			$rows[] = [
				'label'          => $label,
				'current'        => $current,
				'previous'       => $previous,
				'current_width'  => (int)\round( 100 * $current / $max ),
				'previous_width' => (int)\round( 100 * $previous / $max ),
			];
		}
		return $rows;
	}

	/** @return list<string> */
	private function activity( array $stats, array $repairs ) :array {
		$lines = [];
		$repaired = (int)( $repairs[ 'scan_item_repair_success' ][ 'count' ] ?? 0 );
		$deleted = (int)( $repairs[ 'scan_item_delete_success' ][ 'count' ] ?? 0 );
		if ( $repaired > 0 ) {
			/* translators: %s: number of successful repairs */
			$lines[] = \sprintf( _n( '%s file repair', '%s file repairs', $repaired, 'wp-simple-firewall' ), $repaired );
		}
		if ( $deleted > 0 ) {
			/* translators: %s: number of successful deletions */
			$lines[] = \sprintf( _n( '%s file deletion', '%s file deletions', $deleted, 'wp-simple-firewall' ), $deleted );
		}
		$updates = (int)( $stats[ 'wordpress' ][ 'stats' ][ 'plugin_upgraded' ][ 'count_current_period' ] ?? 0 );
		$passwords = (int)( $stats[ 'user_accounts' ][ 'stats' ][ 'user_password_updated' ][ 'count_current_period' ] ?? 0 );
		if ( $updates > 0 ) {
			/* translators: %s: number of plugin updates */
			$lines[] = \sprintf( _n( '%s plugin update', '%s plugin updates', $updates, 'wp-simple-firewall' ), $updates );
		}
		if ( $passwords > 0 ) {
			/* translators: %s: number of password changes */
			$lines[] = \sprintf( _n( '%s password change', '%s password changes', $passwords, 'wp-simple-firewall' ), $passwords );
		}
		return $lines;
	}
}
