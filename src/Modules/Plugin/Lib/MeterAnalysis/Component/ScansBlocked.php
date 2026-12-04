<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\MeterAnalysis\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\ScansBlockedCheck;
use FernleafSystems\Wordpress\Services\Services;

/**
 * A to-do for when scans have stopped because the site can't connect to itself, which is otherwise noticed only on
 * the Run Scans page.
 */
class ScansBlocked extends Base {

	public const SLUG = 'scans_blocked';
	public const WEIGHT = 1;

	public function channel() :string {
		return self::CHANNEL_ACTION;
	}

	protected function isApplicable() :bool {
		foreach ( self::con()->comps->scans->getAllScanCons() as $scanCon ) {
			if ( $scanCon->isReady() ) {
				return true;
			}
		}
		return false;
	}

	protected function testIfProtected() :bool {
		return !( new ScansBlockedCheck() )->isBlocked();
	}

	protected function hrefFull() :string {
		return Services::WpGeneral()->getAdminUrl( 'site-health.php' );
	}

	protected function text() :array {
		return \array_merge(
			parent::text(),
			[
				'fix' => __( 'Open Site Health', 'wp-simple-firewall' ),
			]
		);
	}

	public function title() :string {
		return __( 'Scheduled Scans', 'wp-simple-firewall' );
	}

	public function descProtected() :string {
		// Nothing is tested until a scan is overdue, so this says only what's known.
		return __( 'No scan is overdue.', 'wp-simple-firewall' );
	}

	public function descUnprotected() :string {
		return __( "Scans can't run, because this site can't connect to itself.", 'wp-simple-firewall' );
	}

	public function guidance() :array {
		return [
			'checks'   => __( "Shield checks that a scan has finished on schedule. When one is overdue, it checks whether this site can connect to itself, which Shield needs to run scans.", 'wp-simple-firewall' ),
			'why'      => [
				__( "Until scans run, Shield can't check this site's files and plugins for problems.", 'wp-simple-firewall' ),
			],
			'steps'    => [
				__( "Open Site Health, under Tools in the WordPress menu, and look at its loopback request test. It shows the error. The cause is usually a firewall or security setting on the server that blocks the site's requests to itself.", 'wp-simple-firewall' ),
				__( 'Or run WordPress cron from WP-CLI on the server. Scans run that way without the site connecting to itself, and this item clears once a scan finishes.', 'wp-simple-firewall' ),
			],
			'who'      => __( 'Your host, or whoever manages your server.', 'wp-simple-firewall' ),
			'practice' => [],
		];
	}
}
