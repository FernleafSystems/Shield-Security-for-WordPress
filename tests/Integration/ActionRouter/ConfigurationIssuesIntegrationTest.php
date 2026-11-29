<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas\{
	ConfigurationIssuesDetails,
	ConfigurationIssueTopic,
	MaintenanceItemDetails
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\MaintenanceIssueStateProvider;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ConfigureAttention,
	ConfigureZoneTilesBuilder
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildAttentionItems;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\OptionsCorrections;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\MeterAnalysis\Component\ConfigurationIssues;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\RuntimeTestState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * The Actions Queue has one to-do while Configure calls anything out: in Fix now while anything is Critical, and in
 * Review next while anything is Important. It reads Configure's own ratings, opens a drawer listing the topics, and each
 * topic offers only the settings that put it right. It's ignored as a whole, and can be left out of the queue.
 */
class ConfigurationIssuesIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionSnapshot = [];

	public function set_up() {
		parent::set_up();
		$this->loginAsSecurityAdmin();
		$this->optionSnapshot = $this->snapshotSelectedOptions( [
			'transgression_limit',
			'enable_password_policies',
			'admin_access_key',
			'enable_email_authentication',
			'enable_google_authenticator',
			'enable_yubikey',
			'enable_passkeys',
			MaintenanceIssueStateProvider::OPT_KEY,
			MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS,
		] );
		// Automatic IP blocking off is Critical, and password policies off is Important.
		RuntimeTestState::restoreOptions( [
			'transgression_limit'                                 => 0,
			'enable_password_policies'                            => 'N',
			MaintenanceIssueStateProvider::OPT_KEY                => [],
			MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS => MaintenanceIssueStateProvider::KINDS_THAT_CAN_BE_LEFT_OUT,
		], true );
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->optionSnapshot );
		parent::tear_down();
	}

	public function test_it_lists_exactly_the_topics_configure_calls_out_most_severe_first() :void {
		$calledOut = [];
		foreach ( ( new ConfigureZoneTilesBuilder() )->build() as $tile ) {
			foreach ( $tile[ 'panel' ][ 'rows' ] as $row ) {
				if ( \in_array( $row[ 'status' ], [ 'warning', 'critical' ], true ) ) {
					$calledOut[ $row[ 'config_action' ][ 'data' ][ 'configure_panel' ] ] = $row[ 'status' ];
				}
			}
		}

		$topics = ( new ConfigureAttention() )->topics();
		$listed = [];
		foreach ( $topics as $topic ) {
			$listed[ $topic[ 'goal' ].':'.$topic[ 'topic' ] ] = $topic[ 'status' ];
		}
		\ksort( $calledOut );
		$sorted = $listed;
		\ksort( $sorted );
		$this->assertSame( $calledOut, $sorted );
		$this->assertSame( 'critical', $listed[ 'attacks:ip_blocking' ] ?? '' );
		$this->assertSame( 'warning', $listed[ 'accounts:passwords' ] ?? '' );

		$statuses = \array_column( $topics, 'status' );
		$this->assertSame( $statuses, \array_merge(
			\array_values( \array_filter( $statuses, static fn( string $s ) :bool => $s === 'critical' ) ),
			\array_values( \array_filter( $statuses, static fn( string $s ) :bool => $s === 'warning' ) )
		) );
	}

	public function test_it_is_in_fix_now_while_anything_is_critical_and_review_next_otherwise() :void {
		// With a Security Admin PIN, automatic IP blocking off is the only Critical topic.
		RuntimeTestState::restoreOptions( [ 'admin_access_key' => \wp_hash_password( 'integration-pin-123' ) ], true );
		$this->assertSame( [ 'critical', 'critical', 1 ], $this->lane() );
		$this->assertContains( ConfigurationIssues::SLUG, $this->attentionKeys() );

		// Put right, what's left is Important, such as password policies off.
		RuntimeTestState::restoreOptions( [ 'transgression_limit' => 10 ], true );
		$this->assertSame( 'warning', ( new ConfigureAttention() )->level() );
		$this->assertSame( [ 'review', 'warning', 1 ], $this->lane() );
	}

	public function test_a_topic_offers_only_the_settings_that_put_it_right_with_those_they_sit_beneath_or_apply() :void {
		$attention = new ConfigureAttention();

		$ipBlocking = $attention->topic( 'attacks', 'ip_blocking' );
		$this->assertSame( [ 'transgression_limit' ], $ipBlocking[ 'option_keys' ] );
		$this->assertNotEmpty( $ipBlocking[ 'callouts' ] );
		$this->assertNotSame( '', $ipBlocking[ 'callouts' ][ 0 ][ 'action' ] );
		$this->assertNotSame( '', $ipBlocking[ 'callouts' ][ 0 ][ 'why' ] );

		// The policies switch brings the rules beneath it that the site's plan includes: what turning it on enforces.
		$opts = $this->requireController()->opts;
		$passwords = $attention->topic( 'accounts', 'passwords' );
		$this->assertSame( 'enable_password_policies', $passwords[ 'option_keys' ][ 0 ] );
		foreach ( \array_slice( $passwords[ 'option_keys' ], 1 ) as $key ) {
			$this->assertTrue( $opts->optHasAccess( $key ), $key );
		}
		$this->assertContains( 'pass_prevent_pwned', $passwords[ 'option_keys' ] );
	}

	public function test_its_drawer_lists_the_topics_and_a_topic_shows_only_its_settings() :void {
		$this->assertSame( ConfigurationIssuesDetails::class, MaintenanceItemDetails::drawerFor( ConfigurationIssues::SLUG ) );

		$router = $this->requireController()->action_router;
		$list = $router->render( ConfigurationIssuesDetails::class );
		$this->assertStringContainsString( ConfigurationIssueTopic::SLUG, \html_entity_decode( $list ) );

		$topic = $router->render( ConfigurationIssueTopic::class, [ 'goal' => 'attacks', 'topic' => 'ip_blocking' ] );
		\preg_match_all( '/data-option-key="([^"]+)"/', $topic, $keys );
		$this->assertSame( [ 'transgression_limit' ], \array_values( \array_unique( $keys[ 1 ] ) ) );
		$this->assertStringContainsString( 'row_key=ip_blocking', \html_entity_decode( $topic ) );

		// A topic put right since the list was drawn has no settings to offer, only the way into Configure.
		RuntimeTestState::restoreOptions( [ 'transgression_limit' => 10 ], true );
		$resolved = $router->render( ConfigurationIssueTopic::class, [ 'goal' => 'attacks', 'topic' => 'ip_blocking' ] );
		$this->assertStringNotContainsString( 'data-option-key=', $resolved );
		$this->assertStringContainsString( 'row_key=ip_blocking', \html_entity_decode( $resolved ) );
	}

	/**
	 * With no way to verify a login, two-factor offers email and authenticator apps, not Yubikey or passkeys.
	 */
	public function test_two_factor_offers_email_and_authenticator_apps() :void {
		RuntimeTestState::restoreOptions( [
			'enable_email_authentication' => 'N',
			'enable_google_authenticator' => 'N',
			'enable_yubikey'              => 'N',
			'enable_passkeys'             => 'N',
		], true );

		$topic = ( new ConfigureAttention() )->topic( 'accounts', 'two_factor' );
		$this->assertNotNull( $topic );
		$this->assertContains( 'enable_email_authentication', $topic[ 'option_keys' ] );
		$this->assertContains( 'enable_google_authenticator', $topic[ 'option_keys' ] );
		$this->assertNotContains( 'enable_yubikey', $topic[ 'option_keys' ] );
		$this->assertNotContains( 'enable_passkeys', $topic[ 'option_keys' ] );
	}

	public function test_it_is_ignored_as_a_whole() :void {
		$this->requireController()->opts->optSet( MaintenanceIssueStateProvider::OPT_KEY, [
			ConfigurationIssues::SLUG => [ MaintenanceIssueStateProvider::SINGLETON_TOKEN ],
		] )->store();

		$this->assertTrue( ( new MaintenanceIssueStateProvider() )->canBeIgnored( ConfigurationIssues::SLUG ) );
		$state = $this->state();
		$this->assertSame( [ 0, 1 ], [ $state[ 'count' ], $state[ 'ignored_count' ] ] );
		$this->assertNotContains( ConfigurationIssues::SLUG, $this->attentionKeys() );
	}

	/**
	 * Left out, it isn't assessed either: Configure's assessment isn't run for a to-do nobody will see.
	 */
	public function test_left_out_of_the_queue_it_is_not_reported_anywhere() :void {
		RuntimeTestState::restoreOptions( [
			MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS => \array_values( \array_diff(
				MaintenanceIssueStateProvider::KINDS_THAT_CAN_BE_LEFT_OUT,
				[ ConfigurationIssues::SLUG ]
			) ),
		], true );

		$provider = new class extends MaintenanceIssueStateProvider {

			public array $assessed = [];

			protected function buildContext( array $definition ) :?array {
				$this->assessed[] = $definition[ 'key' ];
				return parent::buildContext( $definition );
			}
		};
		$this->assertArrayNotHasKey( ConfigurationIssues::SLUG, $provider->buildStates() );
		$this->assertNotEmpty( $provider->assessed );
		$this->assertNotContains( ConfigurationIssues::SLUG, $provider->assessed );
		$this->assertNotContains( ConfigurationIssues::SLUG, $this->attentionKeys() );
	}

	/**
	 * A site that saved the queue's kinds before configuration joined them has it added once, on upgrade.
	 */
	public function test_upgrading_from_before_it_existed_adds_it_to_a_saved_choice_once() :void {
		$before = [ 'wp_plugins_updates', 'wp_themes_inactive' ];
		$opts = $this->requireController()->opts;

		RuntimeTestState::restoreOptions( [ MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS => $before ], true );
		( new OptionsCorrections() )->runUpgradeMigrations( '22.4.3' );
		$this->assertSame( \array_merge( [ ConfigurationIssues::SLUG ], $before ), $opts->optGet( MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS ) );

		// Left out afterwards, it stays out through later upgrades.
		RuntimeTestState::restoreOptions( [ MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS => $before ], true );
		( new OptionsCorrections() )->runUpgradeMigrations( '22.4.4' );
		$this->assertSame( $before, $opts->optGet( MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS ) );
	}

	/**
	 * @return array{string,string,int} the to-do's lane, its severity, and how many it counts
	 */
	private function lane() :array {
		$state = $this->state();
		return [ $state[ 'drill_bucket' ], $state[ 'severity' ], $state[ 'count' ] ];
	}

	private function state() :array {
		return ( new MaintenanceIssueStateProvider() )->buildStates()[ ConfigurationIssues::SLUG ];
	}

	/**
	 * @return list<string>
	 */
	private function attentionKeys() :array {
		return \array_column( ( new BuildAttentionItems() )->build()[ 'items' ], 'key' );
	}
}
