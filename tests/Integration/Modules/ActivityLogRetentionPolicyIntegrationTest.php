<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\ActivityLogRetentionPolicy;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class ActivityLogRetentionPolicyIntegrationTest extends ShieldIntegrationTestCase {

	public function test_only_selected_account_events_get_custom_retention() :void {
		$policy = new ActivityLogRetentionPolicy();
		$retention = $policy->retentionSecondsByEvent();
		$events = $this->requireController()->comps->events->getEvents();
		$daysByEvent = [
			'user_login'                    => 730,
			'2fa_verify_success'            => 730,
			'user_login_app'                => 14,
			'user_password_reset_requested' => 90,
			'user_registered'               => 1095,
			'user_password_reset'           => 1095,
			'user_password_updated'         => 1095,
			'user_email_updated'            => 1095,
			'user_promoted'                 => 1095,
			'user_demoted'                  => 1095,
			'app_pass_created'              => 1095,
		];

		foreach ( $daysByEvent as $event => $days ) {
			$this->assertArrayHasKey( $event, $events );
			$this->assertSame( $days*\DAY_IN_SECONDS, $retention[ $event ], $event );
		}
		foreach ( [ '2fa_success', 'login_success', 'loginpage_load' ] as $event ) {
			$this->assertSame( \DAY_IN_SECONDS, $retention[ $event ], $event );
		}
		foreach ( [ 'bottrack_loginfailed', 'app_incorrect_password', '2fa_verify_fail', 'user_password_reset_request_failed' ] as $event ) {
			$this->assertSame( 180*\DAY_IN_SECONDS, $retention[ $event ], $event );
		}
		$this->assertSame( 30*\DAY_IN_SECONDS, $policy->defaultRetentionSeconds() );
		$this->assertSame( 730*\DAY_IN_SECONDS, $retention[ 'plugin_activated' ] );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'accountPolicyOverrides' )]
	public function test_site_policy_takes_precedence_over_account_defaults(
		int $warningDays, bool $highValue, ?int $eventDays, int $appLoginDays, int $registrationDays
	) :void {
		$filter = static function ( array $policy ) use ( $warningDays, $highValue, $eventDays ) :array {
			$policy[ 'retention_seconds_by_level' ][ 'warning' ] = $warningDays*\DAY_IN_SECONDS;
			if ( $highValue ) {
				$policy[ 'high_value_events' ][] = 'user_login_app';
			}
			if ( $eventDays !== null ) {
				$policy[ 'retention_seconds_by_event' ][ 'user_login_app' ] = $eventDays*\DAY_IN_SECONDS;
			}
			return $policy;
		};
		add_filter( ActivityLogRetentionPolicy::FILTER_ACTIVITY_POLICY, $filter );
		try {
			$retention = ( new ActivityLogRetentionPolicy() )->retentionSecondsByEvent();
			$this->assertSame( $appLoginDays*\DAY_IN_SECONDS, $retention[ 'user_login_app' ] );
			$this->assertSame( $registrationDays*\DAY_IN_SECONDS, $retention[ 'user_registered' ] );
			$this->assertSame( 90*\DAY_IN_SECONDS, $retention[ 'user_password_reset_requested' ] );
		}
		finally {
			remove_filter( ActivityLogRetentionPolicy::FILTER_ACTIVITY_POLICY, $filter );
		}
	}

	public static function accountPolicyOverrides() :array {
		return [
			'longer warning window'                => [ 365, false, null, 365, 365 ],
			'shorter warning window'               => [ 30, false, null, 30, 30 ],
			'high value with stock warning window' => [ 180, true, null, 730, 1095 ],
			'high value precedes level'            => [ 365, true, null, 730, 365 ],
			'explicit 14 days precedes high value' => [ 365, true, 14, 14, 365 ],
		];
	}

	private function firstEventForLevel( string $level, array $exclude = [] ) :string {
		foreach ( $this->requireController()->comps->events->getEvents() as $event => $def ) {
			if ( ( $def[ 'level' ] ?? 'notice' ) === $level && !\in_array( $event, $exclude, true ) ) {
				return $event;
			}
		}
		$this->markTestSkipped( sprintf( "No event found for level '%s'.", $level ) );
		return '';
	}

	public function test_policy_normalises_malformed_payloads_to_safe_values() :void {
		$infoEvent = $this->firstEventForLevel( 'info' );
		$activityFilter = static function ( array $policy ) use ( $infoEvent ) :array {
			$policy[ 'retention_seconds_by_level' ] = [
				'info'    => 'invalid',
				'notice'  => -100,
				'warning' => 0,
				'custom'  => 999,
			];
			$policy[ 'high_value_events' ] = [
				123,
				'',
				[],
				'not_a_real_event',
				$infoEvent,
			];
			$policy[ 'high_value_retention_seconds' ] = -50;
			$policy[ 'retention_seconds_by_event' ] = [
				''           => 999,
				123          => 999,
				$infoEvent   => -20,
				'custom_evt' => 2*\HOUR_IN_SECONDS,
			];
			return $policy;
		};
		add_filter( ActivityLogRetentionPolicy::FILTER_ACTIVITY_POLICY, $activityFilter );

		try {
			$policy = new ActivityLogRetentionPolicy();
			$retentionByLevel = $policy->retentionSecondsByLevel();
			$retentionByEvent = $policy->retentionSecondsByEvent();

			$this->assertSame( \HOUR_IN_SECONDS, $retentionByLevel[ 'info' ] );
			$this->assertSame( \HOUR_IN_SECONDS, $retentionByLevel[ 'notice' ] );
			$this->assertSame( \HOUR_IN_SECONDS, $retentionByLevel[ 'warning' ] );
			$this->assertSame( \HOUR_IN_SECONDS, $retentionByLevel[ 'custom' ] );

			$this->assertSame( \DAY_IN_SECONDS, $policy->highValueRetentionSeconds() );
			$this->assertSame( [ $infoEvent ], $policy->highValueEventSlugs() );
			$this->assertSame( [ 'warning', 'notice', 'info' ], $policy->canonicalLevels() );

			$this->assertSame( \HOUR_IN_SECONDS, $retentionByEvent[ $infoEvent ] );
			$this->assertSame( 2*\HOUR_IN_SECONDS, $retentionByEvent[ 'custom_evt' ] );
		}
		finally {
			remove_filter( ActivityLogRetentionPolicy::FILTER_ACTIVITY_POLICY, $activityFilter );
		}
	}

	public function test_policy_precedence_event_override_then_high_value_then_level_default() :void {
		$defaultHighValueEvents = ( new ActivityLogRetentionPolicy() )->highValueEventSlugs();
		$highValueEvent = \current( $defaultHighValueEvents );
		if ( !\is_string( $highValueEvent ) || empty( $highValueEvent ) ) {
			$this->markTestSkipped( 'No high-value event slugs were available.' );
		}

		$warningEvent = $this->firstEventForLevel( 'warning', $defaultHighValueEvents );
		$infoEvent = $this->firstEventForLevel( 'info', $defaultHighValueEvents );

		$activityFilter = static function ( array $policy ) use ( $highValueEvent, $warningEvent ) :array {
			$policy[ 'retention_seconds_by_level' ] = [
				'info'    => 2*\HOUR_IN_SECONDS,
				'notice'  => 3*\HOUR_IN_SECONDS,
				'warning' => 4*\HOUR_IN_SECONDS,
			];
			$policy[ 'high_value_events' ] = [
				$highValueEvent,
			];
			$policy[ 'high_value_retention_seconds' ] = 5*\HOUR_IN_SECONDS;
			$policy[ 'retention_seconds_by_event' ] = [
				$highValueEvent => 6*\HOUR_IN_SECONDS,
				$warningEvent   => 7*\HOUR_IN_SECONDS,
			];
			return $policy;
		};
		add_filter( ActivityLogRetentionPolicy::FILTER_ACTIVITY_POLICY, $activityFilter );

		try {
			$retentionByEvent = ( new ActivityLogRetentionPolicy() )->retentionSecondsByEvent();
			$this->assertSame( 7*\HOUR_IN_SECONDS, $retentionByEvent[ $warningEvent ] );
			$this->assertSame( 6*\HOUR_IN_SECONDS, $retentionByEvent[ $highValueEvent ] );
			$this->assertSame( 2*\HOUR_IN_SECONDS, $retentionByEvent[ $infoEvent ] );
		}
		finally {
			remove_filter( ActivityLogRetentionPolicy::FILTER_ACTIVITY_POLICY, $activityFilter );
		}
	}
}
