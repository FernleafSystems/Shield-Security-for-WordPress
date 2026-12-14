<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Email;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\BackupCodeUsed;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts\EmailInstantAlertAdminLogin;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts\EmailInstantAlertFirewallBlock;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Reports\Contexts\EmailReportAlert;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Reports\Contexts\EmailReportInfo;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Email\EmailVO;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting\{
	BuildAlertDigestContract,
	Constants,
	ReportGenerator
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Email\Support\BuildReportEmailFixture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Email\Support\LocalEmailCapture;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Email\Support\PlainTextEmailAssertions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

class MultipartPlainTextEmailTest extends ShieldIntegrationTestCase {

	use BuildReportEmailFixture;
	use LocalEmailCapture;
	use PlainTextEmailAssertions;

	public function set_up() {
		parent::set_up();
		$this->startLocalEmailCapture();
	}

	public function tear_down() {
		$this->stopLocalEmailCapture();
		parent::tear_down();
	}

	public function test_admin_email_transport_generates_alt_body_with_admin_footer() :void {
		$con = $this->requireController();
		$html = $con->action_router->render( EmailInstantAlertAdminLogin::class, [
			'alert_data' => [
				'admin_login' => [
					'role_name'   => 'Administrator+',
					'username'    => 'managedadmin',
					'user_email'  => 'managedadmin@example.com',
					'ip'          => '198.51.100.23',
					'ip_identity' => 'iControlWP',
				]
			],
		] );

		$con->email_con->sendVO( EmailVO::Factory( 'recipient@example.com', 'Admin login test', $html ) );

		$mail = $this->lastCapturedMail();
		$this->assertSame( 'text/html', $mail[ 'content_ty' ] );
		$this->assertNotSame( '', \trim( (string)$mail[ 'html_body' ] ) );

		$plain = (string)$mail[ 'alt_body' ];
		$this->assertPlainTextOutputHealthy( $plain, 'Admin transport alt body' );
		$this->assertNotSame( '', \trim( $plain ) );
	}

	public function test_user_style_email_transport_preserves_user_footer_contract() :void {
		$con = $this->requireController();
		$html = $con->action_router->render( BackupCodeUsed::class, [
			'home_url' => 'https://example.com',
			'username' => 'mfauser',
			'ip'       => '203.0.113.87',
		] );

		$con->email_con->sendVO( EmailVO::Factory( 'recipient@example.com', 'Backup code test', $html ) );

		$plain = (string)$this->lastCapturedMail()[ 'alt_body' ];
		$this->assertPlainTextOutputHealthy( $plain, 'User transport alt body' );
		$this->assertNotSame( '', \trim( $plain ) );
	}

	public function test_table_heavy_email_transport_generates_readable_alt_body() :void {
		$con = $this->requireController();
		$html = $con->action_router->render( EmailInstantAlertFirewallBlock::class, [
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

		$con->email_con->sendVO( EmailVO::Factory( 'recipient@example.com', 'Firewall block test', $html ) );

		$plain = (string)$this->lastCapturedMail()[ 'alt_body' ];
		$this->assertPlainTextOutputHealthy( $plain, 'Firewall transport alt body' );
		$this->assertNotSame( '', \trim( $plain ) );
	}

	public function test_alert_report_email_transport_generates_alert_only_alt_body() :void {
		$report = $this->buildReportFixture( Constants::REPORT_TYPE_ALERT );
		// A larger, lower priority category leads the stored report, but not the alert.
		$data = $report->areas_data;
		$assets = &$data[ Constants::REPORT_AREA_SCANS ][ 'scan_results' ][ 1 ];
		$assets[ 'count' ] = $assets[ 'new_count' ] = $assets[ 'items_total' ] = 5;
		$assets[ 'notification_target_ids' ] = \range( 23, 27 );
		$assets[ 'items' ] = \array_map( static fn( int $id ) :array => [
			'label'  => 'Example plugin '.$id,
			'is_new' => true,
		], \range( 1, 5 ) );
		$report->areas_data = $data;
		$report->alert_digest = ( new BuildAlertDigestContract() )->build( $report );
		$this->assertSame( 'wpv', $report->alert_digest[ 'rows' ][ 0 ][ 'slug' ] );
		( new ReportGenerator() )->sendNotificationEmail( $report );

		$mail = $this->lastCapturedMail();
		$this->assertPlainTextOutputHealthy( $mail[ 'alt_body' ], 'Alert report transport alt body' );
		$this->assertStringContainsString( '#c62f3e', $mail[ 'html_body' ] );
		$this->assertStringContainsString( EmailReportAlert::subject( $report ), $mail[ 'subject' ] );
		$this->assertStringContainsString( 'malware.php', $mail[ 'alt_body' ] );
		$this->assertStringContainsString( 'Example plugin 1', $mail[ 'alt_body' ] );
		$this->assertStringNotContainsString( 'Example plugin 2', $mail[ 'alt_body' ] );
		$this->assertStringContainsString( $report->alert_digest[ 'summary' ][ 'actions_queue_href' ], $mail[ 'alt_body' ] );
		$this->assertStringNotContainsString( $report->record->unique_id, $mail[ 'alt_body' ] );
	}

	public function test_only_new_scan_categories_determine_the_lead_and_colour() :void {
		$report = $this->buildReportFixture( Constants::REPORT_TYPE_ALERT );
		$data = $report->areas_data;
		$scans = $data[ Constants::REPORT_AREA_SCANS ][ 'scan_results' ];
		$scans[ 0 ][ 'new_count' ] = 0;
		$scans[ 0 ][ 'notification_target_ids' ] = [];
		$scans[ 0 ][ 'items' ] = [ [ 'label' => 'old.php', 'is_new' => false ] ];
		$scans[ 0 ][ 'count' ] = 1;
		$scans[ 1 ][ 'slug' ] = 'apc';
		$scans[ 1 ][ 'name' ] = 'Abandoned fixture';
		$scans[ 2 ] = $scans[ 1 ];
		$scans[ 2 ][ 'slug' ] = 'afs_plugin';
		$scans[ 2 ][ 'name' ] = 'Modified fixture';
		$scans[ 2 ][ 'notification_target_ids' ] = [ 24 ];
		$scans[ 2 ][ 'items' ] = [ [ 'label' => 'modified.php', 'is_new' => true ] ];

		foreach ( [ '#edb41d' => 'Modified fixture', '#0ea8c7' => 'Abandoned fixture' ] as $accent => $lead ) {
			$data[ Constants::REPORT_AREA_SCANS ][ 'scan_results' ] = $scans;
			$report->areas_data = $data;
			$report->alert_digest = ( new BuildAlertDigestContract() )->build( $report );
			( new ReportGenerator() )->sendNotificationEmail( $report );
			$mail = $this->lastCapturedMail();
			$this->assertStringContainsString( $lead, $mail[ 'subject' ] );
			$this->assertStringContainsString( $accent, $mail[ 'html_body' ] );
			$this->assertStringNotContainsString( 'old.php', $mail[ 'alt_body' ] );
			unset( $scans[ 2 ] );
		}
	}

	public function test_info_report_transport_uses_the_snapshot_for_subject_and_body() :void {
		$report = $this->buildReportFixture( Constants::REPORT_TYPE_INFO );
		( new ReportGenerator() )->sendNotificationEmail( $report );

		$mail = $this->lastCapturedMail();
		$this->assertPlainTextOutputHealthy( $mail[ 'alt_body' ], 'Info report transport alt body' );
		$this->assertStringContainsString( $report->info_headline[ 'summary' ][ 'title' ], $mail[ 'subject' ] );
		$this->assertStringContainsString( $report->info_headline[ 'summary' ][ 'title' ], $mail[ 'alt_body' ] );
		$this->assertStringContainsString( $this->requireController()->plugin_urls->actionsQueueScans( '' ), $mail[ 'alt_body' ] );
	}

	public function test_weekly_summary_without_issues_links_to_report_and_omits_review() :void {
		$report = $this->buildReportFixture( Constants::REPORT_TYPE_INFO );
		$headline = $report->info_headline;
		$headline[ 'summary' ][ 'state' ] = 'all_clear';
		$headline[ 'summary' ][ 'title' ] = 'All clear';
		$headline[ 'summary' ][ 'total_issues' ] = 0;
		$headline[ 'priorities' ] = [];
		$report->info_headline = $headline;
		$data = $report->areas_data;
		$data[ Constants::REPORT_AREA_SCANS ] = [ 'scan_results' => [], 'scan_repairs' => [] ];
		$data[ Constants::REPORT_AREA_STATS ] = [];
		$report->areas_data = $data;
		$dailySubject = EmailReportInfo::subject( $report );
		$report->interval = 'weekly';
		$report->end_at = $report->start_at + 7 * \DAY_IN_SECONDS - 1;
		( new ReportGenerator() )->sendNotificationEmail( $report );

		$mail = $this->lastCapturedMail();
		$this->assertStringNotContainsString( $dailySubject, $mail[ 'subject' ] );
		$this->assertStringContainsString( EmailReportInfo::subject( $report ), $mail[ 'subject' ] );
		$this->assertStringContainsString( $report->record->unique_id, $mail[ 'alt_body' ] );
		$this->assertStringNotContainsString( $this->requireController()->plugin_urls->actionsQueueScans( '' ), $mail[ 'alt_body' ] );
	}

	public function test_send_vo_prefers_explicit_plain_text_alt_body() :void {
		$con = $this->requireController();
		$plainText = "Plain override line 1.\nPlain override line 2.";

		$con->email_con->sendVO(
			EmailVO::Factory(
				'recipient@example.com',
				'Explicit plain text test',
				'<html><body><p>HTML body that should not be used.</p></body></html>',
				$plainText
			)
		);

		$this->assertSame( $plainText, (string)$this->lastCapturedMail()[ 'alt_body' ] );
	}

	public function test_send_vo_preserves_existing_global_phpmailer_instance() :void {
		global $phpmailer;
		$originalPhpMailer = $phpmailer ?? null;
		$sentinelMailer = (object)[ 'shield_test_marker' => __METHOD__ ];
		$phpmailer = $sentinelMailer;

		try {
			$this->requireController()->email_con->sendVO(
				EmailVO::Factory(
					'recipient@example.com',
					'Global PHPMailer preservation test',
					'<html><body><p>HTML body.</p></body></html>'
				)
			);

			$this->assertSame( $sentinelMailer, $phpmailer );
		}
		finally {
			$phpmailer = $originalPhpMailer;
		}
	}

	public function test_send_vo_does_not_leave_phpmailer_alt_body_hook_active() :void {
		$con = $this->requireController();
		$html = $con->action_router->render( EmailInstantAlertAdminLogin::class, [
			'alert_data' => [
				'admin_login' => [
					'role_name'   => 'Administrator+',
					'username'    => 'managedadmin',
					'user_email'  => 'managedadmin@example.com',
					'ip'          => '198.51.100.23',
					'ip_identity' => '',
				]
			],
		] );

		$con->email_con->sendVO( EmailVO::Factory( 'recipient@example.com', 'Scoped hook test', $html ) );

		$unrelatedMailer = (object)[
			'Body'        => '<html><body><p>Outside Shield email path.</p></body></html>',
			'AltBody'     => '',
			'ContentType' => 'text/html',
		];
		\do_action( 'phpmailer_init', $unrelatedMailer );

		$this->assertSame( '', (string)$unrelatedMailer->AltBody, 'EmailCon phpmailer_init hook should be removed after send.' );
	}

	public function test_back_to_back_sends_do_not_reuse_previous_alt_body() :void {
		$con = $this->requireController();
		$con->email_con->sendVO(
			EmailVO::Factory(
				'recipient@example.com',
				'First explicit test',
				'<html><body><p>Ignored HTML</p></body></html>',
				"Explicit body A\nLine 2"
			)
		);

		$report = $this->buildReportFixture( Constants::REPORT_TYPE_INFO );
		$html = $con->action_router->render( EmailReportInfo::class, [
			'home_url'     => 'https://example.com',
			'report'       => $report,
		] );
		$con->email_con->sendVO( EmailVO::Factory( 'recipient@example.com', 'Second generated test', $html ) );

		$mails = $this->capturedMails();
		$this->assertCount( 2, $mails );
		$this->assertSame( "Explicit body A\nLine 2", (string)$mails[ 0 ][ 'alt_body' ] );
		$this->assertNotSame( (string)$mails[ 0 ][ 'alt_body' ], (string)$mails[ 1 ][ 'alt_body' ] );
		$this->assertNotSame( '', \trim( (string)$mails[ 1 ][ 'alt_body' ] ) );
	}
}
