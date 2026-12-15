<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Options\{
	ConfigurePanelBuilder,
	OptionsFormFor
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ConfigureAttention;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ConfigureGoalPanels;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Component\BotActions;
use FernleafSystems\Wordpress\Services\Utilities\Net\DNS;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter\Support\PluginAdminRouteRenderAssertions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * A settings form is always a Configure panel, and it saves exactly the settings that panel shows.
 */
class OptionsFormForRenderIntegrationTest extends ShieldIntegrationTestCase {

	use PluginAdminRouteRenderAssertions;

	public function set_up() {
		parent::set_up();
		$this->loginAsSecurityAdmin();
		$this->requireController()->this_req->wp_is_ajax = false;
	}

	public function test_form_saves_exactly_the_settings_its_panel_shows() :void {
		$payload = $this->renderPanel( [ 'enable_core_file_integrity_scan', 'file_scan_areas' ], 'code:file_scanning' );
		$this->assertSame(
			[ 'enable_core_file_integrity_scan', 'file_scan_areas' ],
			$payload[ 'render_data' ][ 'vars' ][ 'all_opts_keys' ]
		);
		$this->assertStringContainsString( 'name="file_scan_areas[]"', (string)$payload[ 'render_output' ] );
	}

	public function test_a_setting_the_panel_cannot_show_is_neither_shown_nor_saved() :void {
		// File areas only appear beneath the file scanning switch, so on their own the panel has no place for them.
		$payload = $this->renderPanel( [ 'file_scan_areas' ], 'code:file_scanning' );
		$this->assertSame( [], $payload[ 'render_data' ][ 'vars' ][ 'all_opts_keys' ] );
		$this->assertStringNotContainsString( 'name="file_scan_areas[]"', (string)$payload[ 'render_output' ] );
	}

	public function test_settings_outside_the_named_topic_are_not_saved() :void {
		$topicKeys = ConfigureGoalPanels::topicOptionKeys( 'code', 'file_scanning' );
		$payload = $this->renderPanel( [ 'enable_core_file_integrity_scan', 'session_lock' ], 'code:file_scanning' );
		$saved = $payload[ 'render_data' ][ 'vars' ][ 'all_opts_keys' ];
		$this->assertContains( 'enable_core_file_integrity_scan', $saved );
		$this->assertNotContains( 'session_lock', $saved );
		$this->assertSame( [], \array_diff( $saved, $topicKeys ) );
	}

	public function test_a_setting_with_more_to_say_offers_its_description_closed() :void {
		$payload = $this->renderPanel( [ 'preferred_temp_dir' ], 'shield:advanced' );
		$output = (string)$payload[ 'render_output' ];

		$this->assertMatchesRegularExpression(
			'#<button[^>]+class="shield-panel-details-toggle"[^>]+aria-expanded="false"[^>]+aria-controls="Details-preferred_temp_dir"#s',
			$output
		);
		$this->assertMatchesRegularExpression( '#<div class="shield-panel-details" id="Details-preferred_temp_dir" hidden>\s*<p>#', $output );
	}

	/**
	 * Each reason carries its own level. The login form unprotected is Critical; login cooldown off, in the same
	 * panel and from the same component, is only said, and doesn't make its setting need attention.
	 */
	public function test_a_reason_only_said_stays_plain_beside_a_critical_one() :void {
		$snapshot = $this->snapshotSelectedOptions( [ 'bot_protection_locations', 'login_limit_interval' ] );
		try {
			$this->requireController()->opts
				->optSet( 'bot_protection_locations', [ 'register', 'password' ] )
				->optSet( 'login_limit_interval', 0 )
				->store();

			$payload = $this->renderPanel( [ 'bot_protection_locations', 'login_limit_interval' ], 'login:login_forms' );

			$issuesByOption = [];
			foreach ( $payload[ 'render_data' ][ 'vars' ][ 'panel' ][ 'blocks' ] as $block ) {
				foreach ( $block[ 'items' ] as $item ) {
					$issuesByOption[ $item[ 'key' ] ] = \array_column( $item[ 'issues' ], 'severity' );
				}
			}
			$this->assertSame( [ 'critical' ], $issuesByOption[ 'bot_protection_locations' ] );
			$this->assertSame( [ 'info' ], $issuesByOption[ 'login_limit_interval' ] );
			$this->assertSame(
				1,
				\preg_match_all( '#class="[^"]*\bhas-panel-issue\b#', (string)$payload[ 'render_output' ] )
			);
		}
		finally {
			$this->restoreSelectedOptions( $snapshot );
		}
	}

	/**
	 * A form showing part of a topic places each reason where the whole topic does. Having no two-factor method sits
	 * above the topic's settings, so it isn't moved onto the authenticator switch because the form leaves out Yubikey
	 * and passkeys, the other settings of the component that raises it.
	 */
	public function test_a_form_showing_part_of_a_topic_places_reasons_as_the_whole_topic_does() :void {
		$switches = [ 'enable_email_authentication', 'enable_google_authenticator', 'enable_yubikey', 'enable_passkeys' ];
		$snapshot = $this->snapshotSelectedOptions( $switches );
		try {
			$opts = $this->requireController()->opts;
			foreach ( $switches as $switch ) {
				$opts->optSet( $switch, 'N' );
			}
			$opts->store();

			$shown = [ 'enable_email_authentication', 'enable_google_authenticator' ];
			$payload = $this->renderPanel( $shown, 'accounts:two_factor' );

			$onSettings = [];
			foreach ( $payload[ 'render_data' ][ 'vars' ][ 'panel' ][ 'blocks' ] as $block ) {
				foreach ( $block[ 'items' ] as $item ) {
					$raised = \array_column( \array_filter( $item[ 'issues' ], static fn( array $issue ) :bool => $issue[ 'severity' ] !== 'info' ), 'text' );
					if ( !empty( $raised ) ) {
						$onSettings[ $item[ 'key' ] ] = \array_values( $raised );
					}
				}
			}
			$this->assertNotEmpty( $payload[ 'render_data' ][ 'vars' ][ 'panel' ][ 'notices' ] );
			$this->assertSame(
				\array_intersect_key( ( new ConfigurePanelBuilder() )->raisedReasonsByOption( 'accounts', 'two_factor' ), \array_flip( $shown ) ),
				$onSettings
			);
		}
		finally {
			$this->restoreSelectedOptions( $snapshot );
		}
	}

	public function test_crawler_dns_note_and_login_guidance_priority() :void {
		$primary = [ 'track_loginfailed', 'track_logininvalid', 'track_xmlrpc' ];
		$snapshot = $this->snapshotSelectedOptions( \array_merge( $primary, [ 'track_fakewebcrawler' ] ) );
		try {
			$opts = $this->requireController()->opts;
			$opts->optSet( 'track_loginfailed', 'block' );
			$missing = \array_merge( DNS::MissingVerificationFunctions( 4 ), DNS::MissingVerificationFunctions( 6 ) );
			foreach ( [ 'disabled', 'log' ] as $mode ) {
				$opts->optSet( 'track_fakewebcrawler', $mode );
				$panel = $this->renderPanel( [ 'track_fakewebcrawler' ], 'attacks:bot_signals' );
				$html = (string)$panel[ 'render_output' ];
				$slider = $panel[ 'render_data' ][ 'vars' ][ 'panel' ][ 'blocks' ][ 0 ][ 'items' ][ 0 ];
				$this->assertNull( ( new ConfigureAttention() )->topic( 'attacks', 'bot_signals' ) );
				if ( $mode === 'log' && !empty( $missing ) ) {
					$this->assertSame( 'info', $slider[ 'slider_note' ][ 'severity' ] );
					$this->assertStringContainsString( 'id="Note-track_fakewebcrawler"', $html );
					$this->assertStringContainsString( 'aria-describedby="Issues-track_fakewebcrawler Note-track_fakewebcrawler"', $html );
					foreach ( $missing as $function ) {
						$this->assertStringContainsString( $function, $html );
					}
				}
				else {
					$this->assertNull( $slider[ 'slider_note' ] );
					$this->assertStringNotContainsString( 'id="Note-track_fakewebcrawler"', $html );
				}
			}

			$opts->optSet( 'track_fakewebcrawler', 'block' );
			$topic = ( new ConfigureAttention() )->topic( 'attacks', 'bot_signals' );
			if ( empty( $missing ) ) {
				$this->assertNull( $topic );
			}
			else {
				$this->assertSame( 'warning', $topic[ 'status' ] );
				$dns = $topic[ 'callouts' ][ 0 ];
				$this->assertNotContains( $dns[ 'why' ], $dns[ 'reasons' ] );
				foreach ( $missing as $function ) {
					$this->assertStringContainsString( $function, $topic[ 'summary' ] );
				}
			}

			foreach ( $primary as $key ) {
				$opts->optSet( $key, 'disabled' );
			}
			$both = ( new ConfigureAttention() )->topic( 'attacks', 'bot_signals' );
			if ( !empty( $missing ) ) {
				$this->assertContains( $topic[ 'summary' ], $both[ 'callouts' ][ 0 ][ 'reasons' ] );
			}
			$opts->optSet( 'track_fakewebcrawler', 'disabled' );
			$this->assertSame( ( new BotActions() )->attentionGuidance()[ 'action' ], $both[ 'callouts' ][ 0 ][ 'action' ] );
		}
		finally {
			$this->restoreSelectedOptions( $snapshot );
		}
	}

	public function test_panel_form_posts_to_the_standard_save_action() :void {
		$payload = $this->renderPanel( [ 'enable_core_file_integrity_scan' ], 'code:file_scanning' );
		$this->assertStringContainsString( 'data-options-save-action="form_save"', (string)$payload[ 'render_output' ] );
	}

	private function renderPanel( array $options, string $panel ) :array {
		$payload = $this->processActionPayloadWithAdminBypass( OptionsFormFor::SLUG, [
			'options'         => $options,
			'configure_panel' => $panel,
			'form_context'    => 'offcanvas',
		] );
		$this->assertRouteRenderOutputHealthy( $payload, 'options form render' );
		return $payload;
	}
}
