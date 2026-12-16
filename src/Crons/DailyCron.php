<?php

namespace FernleafSystems\Wordpress\Plugin\Shield\Crons;

use FernleafSystems\Wordpress\Services\Services;

class DailyCron extends BaseCron {

	/**
	 * @return string
	 */
	protected function getCronFrequency() {
		return 'daily';
	}

	protected function getCronName() :string {
		return self::con()->prefix( 'daily' );
	}

	public function getFirstRunTimestamp() :int {
		// 21:00 to 07:00. wp_rand() returns absolute values, so the range can't start below zero.
		$hour = wp_rand( 21, 31 )%24;
		if ( $hour === 0 ) {
			$hour += wp_rand( 1, 7 );
		}

		$chosenHour = (int)apply_filters( 'shield/daily_cron_hour', $hour );
		if ( $chosenHour < 0 || $chosenHour > 23 ) {
			$chosenHour = $hour;
		}

		$now = ( new \DateTimeImmutable( '@'.Services::Request()->ts() ) )->setTimezone( \wp_timezone() );
		// Pick the day before setting the time: on the day clocks go forward, that hour may not exist today.
		$day = (int)$now->format( 'G' ) >= $chosenHour ? $now->modify( '+1 day' ) : $now;
		return $day->setTime( $chosenHour, wp_rand( 1, 59 ), wp_rand( 1, 59 ) )->getTimestamp();
	}

	/**
	 * Use the included action to hook into the plugin's daily cron
	 */
	public function runCron() {
		do_action( self::con()->prefix( 'daily_cron' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Prefixed at runtime: Controller::prefix() gives icwp-wpsf-<name>.
	}
}