<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\{
	ExternalEntryGuard,
	RequestFields
};

class LicenseScheduleCheck extends LicenseBase {

	use Traits\AuthNotRequired;

	public const SLUG = 'license_schedule_check';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_ORDINARY => ExternalEntryGuard::PROOF_NONE,
		];
	}

	protected function exec() {

		// An optional hint from the licence server: anything but a positive whole number means "no preference".
		$delay = RequestFields::PositiveIntFrom( $this->action_data[ 'delay' ] ?? null );
		if ( self::con()->this_req->isFromShieldService() ) {
			$delay = 60;
		}

		self::con()->comps->license->scheduleAdHocCheck( $delay );

		$this->response()->setPayload( [
			'message' => __( 'License Check Scheduled', 'wp-simple-firewall' ),
		] )->setPayloadSuccess( true );
	}
}
