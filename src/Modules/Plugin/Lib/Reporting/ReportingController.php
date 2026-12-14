<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\AlertPreferences;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\ScansController;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Processing\MalaiEarlyRecheck;
use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\{
	ActionData,
	Actions
};
use FernleafSystems\Wordpress\Plugin\Shield\Crons\PluginCronsConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\{
	ActivityLogs\Ops as AuditDB,
	Reports\Ops\Record
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Tool\ConvertHtmlToPDF;
use FernleafSystems\Wordpress\Services\Services;

class ReportingController {

	use ExecOnce;
	use PluginControllerConsumer;
	use PluginCronsConsumer;

	protected function canRun() :bool {
		return $this->getReportFrequencyInfo() !== 'disabled' || !empty( AlertPreferences::enabledScans( self::con()->opts ) );
	}

	protected function run() {
		$this->setupCronHooks();
		// Run after reconciliation and repairs. Hourly cron catches results deferred by the hold or MALai.
		$coordinator = new AutoReportCoordinator();
		// The old coordinator may already be loaded during a WordPress plugin update.
		if ( \is_callable( [ $coordinator, 'afterScan' ] ) ) {
			foreach ( [
				self::con()->prefix( ScansController::HOOK_POST_SCAN ),
				self::con()->prefix( ScansController::HOOK_POST_SCAN_MALAI ),
				( new MalaiEarlyRecheck() )->hook(),
				ScansController::HOOK_SCAN_RESULT_NOTIFICATION_READINESS_OPENED,
			] as $hook ) {
				add_action( $hook, [ $coordinator, 'afterScan' ], 20, 0 );
			}
		}
	}

	/** @deprecated Kept for older report builders loaded during an in-place update. */
	public function getReportFrequencyAlert() :string {
		return $this->getFrequency( 'alert' );
	}

	public function getReportFrequencyInfo() :string {
		return $this->getFrequency( 'info' );
	}

	private function getFrequency( string $type ) :string {
		$opts = self::con()->opts;
		$key = 'frequency_'.$type;
		$default = $opts->optDefault( $key );
		return ( self::con()->isPremiumActive() || \in_array( $opts->optGet( $key ), [ 'disabled', $default ] ) )
			? $opts->optGet( $key ) : $default;
	}

	/**
	 * @throws \Exception
	 */
	public function convertToPdf( int $reportID ) :string {
		/** @var ?Record $report */
		$report = self::con()->db_con->reports->getQuerySelector()->byId( $reportID );
		if ( empty( $report ) ) {
			throw new \Exception( 'Invalid report' );
		}
		return ( new ConvertHtmlToPDF() )->run( \gzinflate( $report->content ) );
	}

	public function getReportURL( string $uniqueReportID ) :string {
		return self::con()->plugin_urls->reportView( $uniqueReportID );
	}

	public function getReportTypeName( string $type ) :string {
		return [
				   Constants::REPORT_TYPE_ALERT  => __( 'Alert', 'wp-simple-firewall' ),
				   Constants::REPORT_TYPE_INFO   => __( 'Info', 'wp-simple-firewall' ),
				   Constants::REPORT_TYPE_CUSTOM => __( 'Custom', 'wp-simple-firewall' ),
			   ][ $type ] ?? 'invalid report type';
	}

	public function getReportAreas( bool $slugsOnly = false ) :array {
		$areas = [
			Constants::REPORT_AREA_CHANGES => \array_filter( \array_map(
				function ( $auditor ) {
					try {
						return $auditor->getReporter()->getZoneName();
					}
					catch ( \Exception $e ) {
						return null;
					}
				},
				self::con()->comps->activity_log->getAuditors()
			) ),
			Constants::REPORT_AREA_STATS   => [
				'security'      => __( 'Security', 'wp-simple-firewall' ),
				'wordpress'     => __( 'WordPress', 'wp-simple-firewall' ),
				'user_accounts' => __( 'User Accounts', 'wp-simple-firewall' ),
				'user_access'   => __( 'User Access', 'wp-simple-firewall' ),
			],
			Constants::REPORT_AREA_SCANS   => [
				'scan_results' => __( 'Latest Scan Results', 'wp-simple-firewall' ),
				'scan_repairs' => __( 'Scan File Repairs', 'wp-simple-firewall' ),
			],
		];

		return $slugsOnly ?
			\array_map( function ( array $area ) {
				return \array_keys( $area );
			}, $areas )
			: $areas;
	}

	public function getCreateReportFormVars() :array {
		$req = Services::Request();

		$dbh = self::con()->db_con->activity_logs;
		/** @var ?AuditDB\Record $firstAudit */
		$firstAudit = $dbh->getQuerySelector()
						  ->setOrderBy( 'created_at', 'ASC', true )
						  ->first();
		/** @var ?AuditDB\Record $lastAudit */
		$lastAudit = $dbh->getQuerySelector()
						 ->setOrderBy( 'created_at', 'DESC', true )
						 ->first();

		return [
			'ajax'    => [
				'create_report'    => ActionData::Build( Actions\ReportCreateCustom::class ),
				'render_offcanvas' => ActionData::BuildAjaxRender( Actions\Render\Components\OffCanvas\FormReportCreate::class ),
			],
			'flags'   => [
				'can_run_report' => !empty( $lastAudit ) && $lastAudit->id !== $firstAudit->id,
			],
			'strings' => [
				/* translators: %s: comma-separated list of missing required field labels */
				'required_fields' => __( 'Please complete required fields: %s', 'wp-simple-firewall' ),
				'start_date'      => __( 'Start Date', 'wp-simple-firewall' ),
				'end_date'        => __( 'End Date', 'wp-simple-firewall' ),
				'title'           => __( 'Report Title', 'wp-simple-firewall' ),
			],
			'vars'    => [
				'earliest_date' => empty( $firstAudit ) ? $req->ts() :
					$req->carbon( true )->setTimestamp( $firstAudit->created_at )->toIso8601String(),
				'latest_date'   => empty( $lastAudit ) ? $req->ts() :
					$req->carbon( true )->setTimestamp( $lastAudit->created_at )->toIso8601String()
			],
		];
	}

	public function runHourlyCron() {
		( new ReportGenerator() )->auto();
	}
}
