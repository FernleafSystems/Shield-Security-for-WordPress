<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Email;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\BackupCodeUsed;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts\EmailInstantAlertAdminLogin;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts\EmailInstantAlertFirewallBlock;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Reports\Contexts\{
	EmailReportAlert,
	EmailReportInfo
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\Constants;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Email\Support\BuildReportEmailFixture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Email\Support\PlainTextEmailAssertions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Tool\ConvertHtmlToText;
use FernleafSystems\Wordpress\Services\Services;

class RenderedEmailPlainTextContractTest extends ShieldIntegrationTestCase {

	use BuildReportEmailFixture;
	use PlainTextEmailAssertions;

	public function test_admin_login_notification_render_converts_cleanly() :void {
		$html = $this->requireController()->action_router->render( EmailInstantAlertAdminLogin::class, [
			'alert_data' => [
				'admin_login' => [
					'role_name'   => 'Administrator+',
					'user_id'     => 42,
					'username'    => 'managedadmin',
					'user_email'  => 'managedadmin@example.com',
					'ip'          => '198.51.100.23',
					'ip_identity' => 'iControlWP',
				]
			],
		] );

		$text = ( new ConvertHtmlToText() )->run( $html );

		$this->assertPlainTextOutputHealthy( $text, 'Admin render conversion' );
		$this->assertNotSame( '', \trim( $text ) );
	}

	public function test_backup_code_used_render_converts_cleanly_with_user_footer() :void {
		$html = $this->requireController()->action_router->render( BackupCodeUsed::class, [
			'home_url' => 'https://example.com',
			'username' => 'mfauser',
			'ip'       => '203.0.113.87',
		] );

		$text = ( new ConvertHtmlToText() )->run( $html );

		$this->assertPlainTextOutputHealthy( $text, 'Backup code render conversion' );
		$this->assertNotSame( '', \trim( $text ) );
	}

	public function test_firewall_render_omits_sensitive_fields_from_an_older_payload() :void {
		$html = $this->requireController()->action_router->render( EmailInstantAlertFirewallBlock::class, [
			'alert_data' => [
				'firewall_block' => [
					'ip'                  => '203.0.113.10',
					'request_path'        => '/wp-login.php',
					'firewall_rule_name'  => 'SQL Injection',
					'match_pattern'       => 'select%20from',
					'match_request_param' => 'query',
					'match_request_value' => 'select from wp_users',
				],
			],
		] );

		$text = ( new ConvertHtmlToText() )->run( $html );

		$this->assertPlainTextOutputHealthy( $text, 'Firewall render conversion' );
		foreach ( [ $html, $text ] as $body ) {
			$this->assertStringContainsString( '/wp-login.php', $body );
			$this->assertStringNotContainsString( 'select%20from', $body );
			$this->assertStringNotContainsString( 'select from wp_users', $body );
		}
	}

	public function test_alert_report_render_converts_real_report_html_with_alert_only_contracts() :void {
		$payload = $this->requireController()->action_router->action( EmailReportAlert::class, [
			'home_url'     => 'https://example.com',
			'report'       => $this->buildReportFixture( Constants::REPORT_TYPE_ALERT ),
		] )->payload();

		$text = ( new ConvertHtmlToText() )->run( $payload[ 'render_output' ] );

		$this->assertPlainTextOutputHealthy( $text, 'Alert report render conversion' );
		$this->assertStringContainsString( 'malware.php', $text );
		$this->assertStringContainsString( 'Example Forms v2.4', $text );
		$this->assertStringNotContainsString( 'legacy-shell.php', $text );
		$outstanding = $payload[ 'render_data' ][ 'body' ][ 'strings' ][ 'outstanding' ];
		$this->assertMatchesRegularExpression( '/\b1\b/', $outstanding );
		$this->assertStringContainsString( $outstanding, $text );
	}

	public function test_summary_bars_scale_each_pair_and_omit_zero_only_metrics() :void {
		$payload = $this->requireController()->action_router->action( EmailReportInfo::class, [
			'home_url' => 'https://example.com',
			'report'   => $this->buildReportFixture( Constants::REPORT_TYPE_INFO ),
		] )->payload();
		$metrics = $payload[ 'render_data' ][ 'body' ][ 'vars' ][ 'metrics' ];

		$this->assertSame( [ 14, 0 ], \array_column( $metrics, 'current' ) );
		$this->assertSame( [ 7, 3 ], \array_column( $metrics, 'previous' ) );
		$this->assertSame( [ 100, 0 ], \array_column( $metrics, 'current_width' ) );
		$this->assertSame( [ 50, 100 ], \array_column( $metrics, 'previous_width' ) );
	}

	public function test_info_report_render_converts_real_report_html_with_status_headline() :void {
		$report = $this->buildReportFixture( Constants::REPORT_TYPE_INFO );
		$html = $this->requireController()->action_router->render( EmailReportInfo::class, [
			'home_url'     => 'https://example.com',
			'report'       => $report,
		] );

		$text = ( new ConvertHtmlToText() )->run( $html );
		$this->assertPlainTextOutputHealthy( $text, 'Info report render conversion' );
		$this->assertStringContainsString( Services::WpGeneral()->getTimeStringForDisplay( $report->start_at, false ), $text );
		$this->assertMatchesRegularExpression( '/Firewall blocks[^\n]*\b14\b[^\n]*\b7\b/', $text );
		$this->assertStringContainsString( 'Example Forms v2.4', $text );
		$this->assertStringContainsString( $report->record->unique_id, $text );
		$this->assertStringNotContainsString( '/wp-content/', $text );
	}
}
