<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search;

/**
 * Other ways people ask for something, each tied to the one place search should take them. An alias points one
 * way, to its destination only, so it can't blur two settings that sound alike. Each is its own string for
 * translators. Added only where a destination's name doesn't carry what people type.
 */
class SearchAliases {

	/**
	 * @var array<string,list<string>>|null
	 */
	private ?array $all = null;

	/**
	 * @return list<string>
	 */
	public function for( string $destinationId ) :array {
		// Translated once, then looked up for every destination a search ranks.
		$this->all ??= $this->all();
		return $this->all[ $destinationId ] ?? [];
	}

	/**
	 * @return array<string,list<string>>
	 */
	private function all() :array {
		return [
			'topic:accounts:two_factor'           => [
				__( '2FA', 'wp-simple-firewall' ),
				__( 'MFA', 'wp-simple-firewall' ),
				__( 'two-step login', 'wp-simple-firewall' ),
				__( 'authenticator', 'wp-simple-firewall' ),
			],
			'topic:accounts:sessions'             => [
				__( 'logout', 'wp-simple-firewall' ),
			],
			'topic:login:login_guards'            => [
				__( 'brute force', 'wp-simple-firewall' ),
				__( 'login attempts', 'wp-simple-firewall' ),
				__( 'limit logins', 'wp-simple-firewall' ),
				__( 'failed logins', 'wp-simple-firewall' ),
			],
			'option:block_author_discovery'       => [
				__( 'user enumeration', 'wp-simple-firewall' ),
				__( 'author scans', 'wp-simple-firewall' ),
			],
			'topic:alerts:reports'                 => [
				__( 'reports', 'wp-simple-firewall' ),
				__( 'instant alerts', 'wp-simple-firewall' ),
				__( 'email alerts', 'wp-simple-firewall' ),
			],
			'option:instant_alert_firewall_block' => [
				__( 'firewall alert', 'wp-simple-firewall' ),
			],
			'topic:attacks:firewall'              => [
				__( 'WAF', 'wp-simple-firewall' ),
			],
			'topic:attacks:ip_blocking'           => [
				__( 'ban IP', 'wp-simple-firewall' ),
				__( 'lockout', 'wp-simple-firewall' ),
				__( 'locked out', 'wp-simple-firewall' ),
			],
			'topic:attacks:silentcaptcha'         => [
				__( 'CAPTCHA', 'wp-simple-firewall' ),
				__( 'reCAPTCHA', 'wp-simple-firewall' ),
			],
			'option:disable_xmlrpc'               => [
				__( 'block XML-RPC', 'wp-simple-firewall' ),
				__( 'turn off XML-RPC', 'wp-simple-firewall' ),
			],
			'option:scan_frequency'               => [
				__( 'scan schedule', 'wp-simple-firewall' ),
				__( 'how often to scan', 'wp-simple-firewall' ),
			],
			'topic:code:file_scanning'            => [
				__( 'malware', 'wp-simple-firewall' ),
				__( 'hacked files', 'wp-simple-firewall' ),
			],
			'option:disable_file_editing'         => [
				__( 'file editor', 'wp-simple-firewall' ),
				__( 'theme editor', 'wp-simple-firewall' ),
				__( 'plugin editor', 'wp-simple-firewall' ),
			],
			'topic:harden:headers'                => [
				__( 'security headers', 'wp-simple-firewall' ),
				__( 'HTTP headers', 'wp-simple-firewall' ),
			],
			'option:global_enable_plugin_features' => [
				__( 'turn off Shield', 'wp-simple-firewall' ),
				__( 'disable Shield', 'wp-simple-firewall' ),
			],
			'page:protection_level'               => [
				__( 'security level', 'wp-simple-firewall' ),
				__( 'security profile', 'wp-simple-firewall' ),
				__( 'security preset', 'wp-simple-firewall' ),
			],
			'page:tool_loginhide'                 => [
				__( 'change login URL', 'wp-simple-firewall' ),
				__( 'custom login URL', 'wp-simple-firewall' ),
				__( 'rename login', 'wp-simple-firewall' ),
				'wp-login',
			],
			'page:tool_ip_manager'                => [
				__( 'whitelist IP', 'wp-simple-firewall' ),
				__( 'allowlist', 'wp-simple-firewall' ),
				__( 'block IP', 'wp-simple-firewall' ),
				__( 'unblock IP', 'wp-simple-firewall' ),
				__( 'IP address', 'wp-simple-firewall' ),
			],
			'page:tool_activity_log'              => [
				__( 'audit log', 'wp-simple-firewall' ),
				__( 'audit trail', 'wp-simple-firewall' ),
			],
			'page:tool_traffic_log'               => [
				__( 'request log', 'wp-simple-firewall' ),
			],
			'page:tool_whitelabel'                => [
				__( 'rebrand', 'wp-simple-firewall' ),
			],
		];
	}
}
