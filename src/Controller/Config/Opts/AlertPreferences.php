<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\OptsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Controller\{
	Afs,
	Apc,
	Wpv
};

class AlertPreferences {

	public const SCANS = [
		Afs::SCAN_SLUG.'_malware' => 'scan_alert_malware',
		Wpv::SCAN_SLUG            => 'scan_alert_vulnerabilities',
		Afs::SCAN_SLUG.'_wp'      => 'scan_alert_core',
		Afs::SCAN_SLUG.'_plugin'  => 'scan_alert_plugins',
		Afs::SCAN_SLUG.'_theme'   => 'scan_alert_themes',
		Apc::SCAN_SLUG            => 'scan_alert_abandoned',
	];

	// Each preset adds to the preceding one. Firewall emails always need an explicit choice.
	public const GROUPS = [
		'essential'     => [ 'scan_alert_malware', 'scan_alert_vulnerabilities', 'instant_alert_filelocker' ],
		'recommended'   => [
			'instant_alert_hidden_plugins',
			'instant_alert_shield_deactivated',
			'instant_alert_admins',
			'scan_alert_core',
			'scan_alert_plugins',
			'scan_alert_themes',
		],
		'comprehensive' => [ 'scan_alert_abandoned', 'instant_alert_admin_login' ],
	];

	/** @return array<string,string> Scan slug to enabled alert option. */
	public static function enabledScans( OptsHandler $opts ) :array {
		return \array_filter( self::SCANS, static fn( string $key ) => $opts->optIs( $key, 'email' ) );
	}

	/** @return list<string> */
	public static function keys() :array {
		return \array_merge( ...\array_values( self::GROUPS + [ 'custom' => [ 'instant_alert_firewall_block' ] ] ) );
	}

	/**
	 * Translate only supplied legacy options. A partial import must leave unrelated settings alone.
	 * Explicit new choices win, including when reading a previously upgraded site.
	 */
	public static function migrate( array $options ) :array {
		$frequency = $options[ 'frequency_alert' ] ?? null;
		$instant = $options[ 'instant_alert_vulnerabilities' ] ?? null;
		if ( \in_array( $frequency, [ 'daily', 'weekly', 'hourly', 'disabled' ], true ) ) {
			foreach ( self::SCANS as $key ) {
				$enabled = $frequency !== 'disabled' && $key !== 'scan_alert_abandoned';
				$options[ $key ] ??= $enabled || ( $key === 'scan_alert_vulnerabilities' && $instant === 'email' )
					? 'email' : 'disabled';
			}
		}
		elseif ( $instant === 'email' ) {
			$options[ 'scan_alert_vulnerabilities' ] ??= 'email';
		}
		return $options;
	}

	public static function migrateExclusions( array $excluded ) :array {
		$keys = [];
		foreach ( $excluded as $key ) {
			if ( $key === 'frequency_alert' ) {
				$keys = \array_merge( $keys, \array_values( self::SCANS ) );
			}
			else {
				$keys[] = $key === 'instant_alert_vulnerabilities' ? 'scan_alert_vulnerabilities' : $key;
			}
		}
		return \array_values( \array_unique( $keys ) );
	}
}
