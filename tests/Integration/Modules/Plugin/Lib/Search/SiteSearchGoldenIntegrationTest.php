<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\Plugin\Lib\Search;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search\SiteSearch;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Searches that site owners make, and where each should take them, on a real site in both search boxes: Configure's
 * own, and the search dialog. The golden set was used to tune search and must put an accepted result first. The
 * held-out set was written before tuning and never used for it; an accepted result must be among the first three.
 * Results are checked by what they are (option key, topic, page), never by wording.
 */
class SiteSearchGoldenIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->loginAsSecurityAdmin();
	}

	/**
	 * @param list<string> $accepted
	 */
	#[DataProvider( 'providerGolden' )]
	public function test_golden_searches_put_what_was_meant_first( string $query, string $surface, array $accepted ) :void {
		foreach ( $this->surfaces( $surface ) as $where ) {
			$ids = $this->rankedIds( $where, $query );
			if ( empty( $accepted ) ) {
				$this->assertSame( [], $ids, $where );
			}
			else {
				$this->assertContains( $ids[ 0 ] ?? '', $accepted, $where.': '.\implode( ' | ', \array_slice( $ids, 0, 3 ) ) );
			}
		}
	}

	/**
	 * @param list<string> $accepted
	 */
	#[DataProvider( 'providerHeldOut' )]
	public function test_held_out_searches_put_what_was_meant_near_the_top( string $query, string $surface, array $accepted ) :void {
		foreach ( $this->surfaces( $surface ) as $where ) {
			$ids = \array_slice( $this->rankedIds( $where, $query ), 0, 3 );
			$this->assertNotEmpty( \array_intersect( $ids, $accepted ), $where.': '.\implode( ' | ', $ids ) );
		}
	}

	public function test_an_alert_is_not_what_a_search_for_its_topic_finds_first() :void {
		foreach ( [ 'configure', 'dialog' ] as $where ) {
			$this->assertNotSame( 'option:instant_alert_firewall_block', $this->rankedIds( $where, 'firewall' )[ 0 ] ?? '' );
			$this->assertNotSame( 'option:track_xmlrpc', $this->rankedIds( $where, 'xml-rpc' )[ 0 ] ?? '' );
		}
	}

	public function test_configure_lists_only_its_own_pages_and_they_link_to_their_pages() :void {
		$results = ( new SiteSearch() )->configure( 'hide login' );
		$this->assertSame( 'page:tool_loginhide', $results[ 0 ][ 'id' ] ?? '' );
		$this->assertNull( $results[ 0 ][ 'configure' ] );
		$this->assertSame(
			$this->requireController()->plugin_urls->adminTopNav( PluginNavs::NAV_TOOLS, PluginNavs::SUBNAV_TOOLS_LOGINHIDE ),
			$results[ 0 ][ 'link' ][ 'href' ]
		);

		$this->assertNotContains( 'page:tool_activity_log', \array_column( ( new SiteSearch() )->configure( 'activity log' ), 'id' ) );
	}

	public static function providerGolden() :array {
		return [
			'xml-rpc'          => [ 'xml-rpc', 'both', [ 'option:disable_xmlrpc', 'topic:attacks:apis' ] ],
			'xmlrpc'           => [ 'xmlrpc', 'both', [ 'option:disable_xmlrpc', 'topic:attacks:apis' ] ],
			'firewall'         => [ 'firewall', 'both', [ 'topic:attacks:firewall' ] ],
			'firewall alert'   => [ 'firewall alert', 'both', [ 'option:instant_alert_firewall_block' ] ],
			'scan schedule'    => [ 'scan schedule', 'both', [ 'option:scan_frequency' ] ],
			'2fa'              => [ '2fa', 'both', [ 'topic:accounts:two_factor' ] ],
			'two factor'       => [ 'two factor', 'both', [ 'topic:accounts:two_factor' ] ],
			'brute force'      => [ 'brute force', 'both', [ 'topic:login:login_guards' ] ],
			'lockout'          => [ 'lockout', 'both', [ 'topic:attacks:ip_blocking' ] ],
			'hide login'       => [ 'hide login', 'both', [ 'page:tool_loginhide' ] ],
			'change login url' => [ 'change login url', 'both', [ 'page:tool_loginhide' ] ],
			'white label'      => [ 'white label', 'both', [ 'page:tool_whitelabel' ] ],
			'site lockdown'    => [ 'site lockdown', 'both', [ 'page:tool_lockdown' ] ],
			'custom rules'     => [ 'custom rules', 'both', [ 'page:tool_rules_manage' ] ],
			'import export'    => [ 'import export', 'both', [ 'page:tool_importexport' ] ],
			'activity log'     => [ 'activity log', 'dialog', [ 'page:tool_activity_log' ] ],
			'audit log'        => [ 'audit log', 'dialog', [ 'page:tool_activity_log' ] ],
			'traffic log'      => [ 'traffic log', 'dialog', [ 'page:tool_traffic_log' ] ],
			'block ip'         => [ 'block ip', 'dialog', [ 'page:tool_ip_manager' ] ],
			'whitelist ip'     => [ 'whitelist ip', 'dialog', [ 'page:tool_ip_manager' ] ],
			'ip'               => [ 'ip', 'dialog', [ 'page:tool_ip_manager', 'topic:attacks:ip_blocking' ] ],
			'setup guide'      => [ 'setup guide', 'dialog', [ 'page:tool_guidedsetup' ] ],
			'license'          => [ 'license', 'dialog', [ 'page:tool_license' ] ],
			'protection level' => [ 'protection level', 'both', [ 'page:protection_level' ] ],
			'security level'   => [ 'security level', 'both', [ 'page:protection_level' ] ],
			'captcha'          => [ 'captcha', 'both', [ 'topic:attacks:silentcaptcha' ] ],
			'security headers' => [ 'security headers', 'both', [ 'topic:harden:headers' ] ],
			'file editor'      => [ 'file editor', 'both', [ 'option:disable_file_editing' ] ],
			'user enumeration' => [ 'user enumeration', 'both', [ 'option:block_author_discovery' ] ],
			'crowdsec'         => [ 'crowdsec', 'both', [ 'topic:attacks:crowdsec' ] ],
			'rate limiting'    => [ 'rate limiting', 'both', [ 'topic:attacks:rate_limiting' ] ],
			'comment spam'     => [ 'comment spam', 'both', [ 'topic:spam:comment_spam' ] ],
			'password'         => [ 'password', 'both', [ 'topic:accounts:passwords' ] ],
			'session timeout'  => [ 'session timeout', 'both', [ 'topic:accounts:sessions', 'option:session_timeout_interval', 'option:session_idle_timeout_interval' ] ],
			'logout'           => [ 'logout', 'both', [ 'topic:accounts:sessions', 'option:session_idle_timeout_interval' ] ],
			'vulnerability'    => [ 'vulnerability', 'both', [ 'topic:code:vulnerabilities', 'option:enable_wpvuln_scan' ] ],
			'malware'          => [ 'malware', 'both', [ 'topic:code:file_scanning' ] ],
			'mainwp'           => [ 'mainwp', 'both', [ 'option:enable_mainwp' ] ],
			'reports'          => [ 'reports', 'both', [ 'topic:alerts:reports' ] ],
			'instant alerts'   => [ 'instant alerts', 'both', [ 'topic:alerts:reports' ] ],
			'email alerts'     => [ 'email alerts', 'both', [ 'topic:alerts:reports', 'option:block_send_email_address' ] ],
			'security admin'   => [ 'security admin', 'both', [ 'topic:control:security_admin' ] ],
			'admin pin'        => [ 'admin pin', 'both', [ 'option:admin_access_key', 'topic:control:security_admin' ] ],
			'turn off shield'  => [ 'turn off shield', 'both', [ 'option:global_enable_plugin_features' ] ],
			'404'              => [ '404', 'both', [ 'option:track_404' ] ],
			'login'            => [ 'login', 'both', [ 'goal:login', 'topic:login:login_guards', 'topic:login:login_forms', 'page:tool_loginhide' ] ],
			'email'            => [ 'email', 'both', [ 'option:block_send_email_address', 'topic:alerts:reports', 'option:enable_email_authentication' ] ],
			'scan'             => [ 'scan', 'both', [ 'topic:code:file_scanning', 'goal:code', 'page:tool_scan_run' ] ],
			'country'          => [ 'country', 'both', [] ],
		];
	}

	public static function providerHeldOut() :array {
		return [
			'stop bots'                 => [ 'stop bots', 'both', [ 'goal:attacks', 'topic:attacks:bot_signals', 'topic:login:login_forms' ] ],
			'limit login attempts'      => [ 'limit login attempts', 'both', [ 'topic:login:login_guards' ] ],
			'rest api'                  => [ 'rest api', 'both', [ 'option:disable_anonymous_restapi', 'topic:attacks:apis' ] ],
			'pwned passwords'           => [ 'pwned passwords', 'both', [ 'option:pass_prevent_pwned' ] ],
			'idle timeout'              => [ 'idle timeout', 'both', [ 'option:session_idle_timeout_interval' ] ],
			'auto update plugins'       => [ 'auto update plugins', 'both', [ 'option:wpvuln_scan_autoupdate', 'topic:code:vulnerabilities' ] ],
			'content security policy'   => [ 'content security policy', 'both', [ 'topic:harden:csp' ] ],
			'contact form spam'         => [ 'contact form spam', 'both', [ 'topic:spam:contact_forms' ] ],
			'bot protection login form' => [ 'bot protection login form', 'both', [ 'topic:login:login_forms' ] ],
			'suspend users'             => [ 'suspend users', 'both', [ 'topic:accounts:suspensions' ] ],
			'report email'              => [ 'report email', 'both', [ 'option:block_send_email_address' ] ],
			'abandoned plugins'         => [ 'abandoned plugins', 'both', [ 'option:enabled_scan_apc' ] ],
			'file locker'               => [ 'file locker', 'both', [ 'topic:code:file_locker' ] ],
		];
	}

	/**
	 * @return list<string>
	 */
	private function surfaces( string $surface ) :array {
		return $surface === 'both' ? [ 'configure', 'dialog' ] : [ $surface ];
	}

	/**
	 * @return list<string>
	 */
	private function rankedIds( string $where, string $query ) :array {
		return \array_column( ( new SiteSearch() )->{$where}( $query ), 'id' );
	}
}
