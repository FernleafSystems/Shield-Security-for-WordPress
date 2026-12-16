<?php

namespace FernleafSystems\Wordpress\Plugin\Shield\Crons;

use FernleafSystems\Wordpress\Plugin\Shield;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

class HourlyCron extends BaseCron {

	/**
	 * @return string
	 */
	protected function getCronFrequency() {
		return 'hourly';
	}

	protected function getCronName() :string {
		return self::con()->prefix( 'hourly' );
	}

	public function getFirstRunTimestamp() :int {
		return Timestamp::StartOf( 'hour', Services::Request()->ts() + \HOUR_IN_SECONDS ) + wp_rand( 1, 59 )*\MINUTE_IN_SECONDS;
	}

	public function runCron() {
		do_action( self::con()->prefix( 'hourly_cron' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Prefixed at runtime: Controller::prefix() gives icwp-wpsf-<name>.
	}
}