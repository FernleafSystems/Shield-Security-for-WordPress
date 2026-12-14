<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Controller\Config\Opts;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\AlertPreferences;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class AlertPreferencesTest extends TestCase {

	#[\PHPUnit\Framework\Attributes\DataProvider( 'oldSettings' )]
	public function test_migration_preserves_event_choices_and_summary( string $frequency, string $instant ) :void {
		$old = [
			'frequency_info' => 'weekly',
			'frequency_alert' => $frequency,
			'instant_alert_vulnerabilities' => $instant,
			'instant_alert_admin_login' => 'email',
			'instant_alert_shield_deactivated' => 'disabled',
			'instant_alert_firewall_block' => 'email',
		];
		$new = AlertPreferences::migrate( $old );
		$this->assertSame( $old, \array_intersect_key( $new, $old ) );
		$this->assertSame( 'disabled', $new[ 'scan_alert_abandoned' ] );
		$this->assertSame( $frequency === 'disabled' ? $instant : 'email', $new[ 'scan_alert_vulnerabilities' ] );
		foreach ( [ 'malware', 'core', 'plugins', 'themes' ] as $category ) {
			$this->assertSame( $frequency === 'disabled' ? 'disabled' : 'email', $new[ 'scan_alert_'.$category ] );
		}
		$new[ 'scan_alert_malware' ] = 'disabled';
		$new[ 'scan_alert_abandoned' ] = 'email';
		$this->assertSame( $new, AlertPreferences::migrate( $new ) );
	}

	public static function oldSettings() :iterable {
		foreach ( [ 'disabled', 'daily', 'weekly', 'hourly' ] as $frequency ) {
			foreach ( [ 'disabled', 'email' ] as $instant ) {
				yield $frequency.'-'.$instant => [ $frequency, $instant ];
			}
		}
	}

	public function test_partial_imports_do_not_replace_unrelated_alerts() :void {
		$this->assertSame( [], AlertPreferences::migrate( [] ) );
		$partial = [ 'instant_alert_vulnerabilities' => 'email' ];
		$this->assertSame( $partial + [ 'scan_alert_vulnerabilities' => 'email' ], AlertPreferences::migrate( $partial ) );
		$partial = [ 'frequency_alert' => 'invalid' ];
		$this->assertSame( $partial, AlertPreferences::migrate( $partial ) );
	}

	public function test_default_selections_match_recommended_and_firewall_is_opt_in() :void {
		$spec = \json_decode( \file_get_contents( \dirname( __DIR__, 5 ).'/plugin-spec/34_options.json' ), true );
		$defaults = \array_column( $spec, 'default', 'key' );
		$expected = \array_merge( AlertPreferences::GROUPS[ 'essential' ], AlertPreferences::GROUPS[ 'recommended' ] );
		$this->assertCount( 12, \array_unique( AlertPreferences::keys() ) );
		foreach ( AlertPreferences::keys() as $key ) {
			$this->assertSame( \in_array( $key, $expected, true ) ? 'email' : 'disabled', $defaults[ $key ], $key );
		}
		$this->assertNotContains( 'instant_alert_firewall_block', \array_merge( ...\array_values( AlertPreferences::GROUPS ) ) );
	}

	public function test_legacy_exclusions_follow_the_migrated_settings() :void {
		$this->assertEqualsCanonicalizing(
			\array_merge( [ 'frequency_info' ], \array_values( AlertPreferences::SCANS ) ),
			AlertPreferences::migrateExclusions( [ 'frequency_alert', 'frequency_info', 'instant_alert_vulnerabilities' ] )
		);
	}
}
