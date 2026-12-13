<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\InstantAlerts\Handlers;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts\EmailInstantAlertVulnerabilities;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\AutoReportCoordinator;

/** @deprecated Only previously queued vulnerability messages use this handler. */
class AlertHandlerVulnerabilities extends AlertHandlerBase {

	public function alertAction() :string {
		return EmailInstantAlertVulnerabilities::class;
	}

	public function alertTitle() :string {
		return __( 'Vulnerabilities Detected', 'wp-simple-firewall' );
	}

	public function alertDataKeys() :array {
		return [
			'plugins',
			'themes',
		];
	}

	protected function run() {
		// New findings are handled by AutoReportCoordinator after scan processing.
	}

	public function isSendHeld() :bool {
		return !self::con()->comps->scans->isReadyForScanResultNotifications();
	}

	/** @deprecated Older requests can still have this callback registered during an upgrade. */
	public function collectScanResultAlerts() :void {
		$coordinator = new AutoReportCoordinator();
		if ( \is_callable( [ $coordinator, 'afterScan' ] ) ) {
			$coordinator->afterScan();
		}
	}
}
