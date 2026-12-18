<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Reports\Contexts;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\AlertStyle;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\AlertPreferences;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Controller\Afs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\{
	BuildAlertDigestContract,
	ReportVO
};

/**
 * @phpstan-import-type AlertDigestRow from BuildAlertDigestContract
 */
class EmailReportAlert extends EmailReportBase {

	public const SLUG = 'email_report_alert';
	public const TEMPLATE = '/email/reports/alert_report.twig';

	private const EXAMPLE_LIMIT = 3;

	public static function subject( ReportVO $report ) :string {
		$rows = self::newFindings( $report );
		return self::headline( $rows[ 0 ] );
	}

	/**
	 * The saved digest orders by total count, including old findings. Use scan priority for new findings only.
	 * @return list<AlertDigestRow>
	 */
	private static function newFindings( ReportVO $report ) :array {
		$rows = \array_fill_keys( \array_keys( AlertPreferences::SCANS ), null );
		foreach ( $report->alert_digest[ 'rows' ] as $row ) {
			if ( $row[ 'has_new' ] ) {
				$rows[ $row[ 'slug' ] ] = $row;
			}
		}
		return \array_values( \array_filter( $rows ) );
	}

	/** @param AlertDigestRow $row */
	private static function headline( array $row ) :string {
		$count = $row[ 'new_count' ];
		if ( $row[ 'slug' ] === Afs::SCAN_SLUG.'_malware' ) {
			/* translators: %s: number of files flagged by the malware scan */
			return \sprintf( _n( '%s file may contain malware', '%s files may contain malware', $count, 'wp-simple-firewall' ), $count );
		}

		/* translators: %1$s: scan category, %2$s: number of new findings */
		return \sprintf( __( '%1$s — %2$s new', 'wp-simple-firewall' ), $row[ 'title' ], $count );
	}

	/**
	 * @return array{
	 *   vars:array{site:string,groups:list<array{heading:string,examples:list<string>}>,review_url:string,accent:string,ink:string,background:string,button:string,button_text:string},
	 *   strings:array{category:string,title:string,intro:string,review:string,outstanding:string}
	 * }
	 */
	protected function getBodyData() :array {
		$report = $this->report();
		$summary = $report->alert_digest[ 'summary' ];
		$rows = self::newFindings( $report );
		$groups = [];
		$remaining = self::EXAMPLE_LIMIT;
		foreach ( $rows as $index => $row ) {
			$examples = \array_slice( \array_column( $row[ 'new_items' ], 'label' ), 0, $remaining );
			$remaining -= \count( $examples );
			$groups[] = [
				'heading'  => $index === 0 ? '' : self::headline( $row ),
				'examples' => $examples,
			];
		}

		$outstanding = $summary[ 'outstanding_total' ];
		return [
			'vars'    => [
				'site'       => $this->siteName(),
				'groups'     => $groups,
				'review_url' => $summary[ 'actions_queue_href' ],
			] + AlertStyle::forOption( AlertPreferences::SCANS[ $rows[ 0 ][ 'slug' ] ] ),
			'strings' => [
				'category'    => __( 'Scan alert', 'wp-simple-firewall' ),
				'title'       => self::headline( $rows[ 0 ] ),
				'intro'       => $rows[ 0 ][ 'slug' ] === Afs::SCAN_SLUG.'_malware'
					? __( 'Review the flagged files before deciding whether to remove them.', 'wp-simple-firewall' )
					: __( 'Review the new findings in your Actions Queue.', 'wp-simple-firewall' ),
				'review'      => __( 'Review scan results', 'wp-simple-firewall' ),
				'outstanding' => $outstanding > 0 ? \sprintf(
					/* translators: %s: number of earlier unresolved findings */
					_n( '%s earlier finding remains open.', '%s earlier findings remain open.', $outstanding, 'wp-simple-firewall' ),
					$outstanding
				) : '',
			],
		];
	}
}
