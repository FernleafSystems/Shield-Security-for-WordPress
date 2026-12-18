<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Reports;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\BaseRender;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas\ZoneComponentConfig;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ConfigureGoalPanels;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Modules\StringsOptions;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Integrations\Lib\SureSendController;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Capi\Enroll;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Provider;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\PluginTelemetry;

/**
 * @phpstan-type PrivacyDrawer array{zone_component_action:string,zone_component_slug:string,option_keys:string,configure_panel:string,form_context:string}
 * @phpstan-type PrivacyRow array{
 *   feature:string,subject:string,fields:list<string>,why:string,trigger:string,
 *   providers:list<string>,sources:array<string,string>,no_log:bool,logging:string,
 *   drawer:PrivacyDrawer|array{},settings_url:string,settings_label:string
 * }
 * @phpstan-type PrivacySection array{title:string,column:string,why:string,icon:string,limit:int,rows:array<string,PrivacyRow>}
 */
class PrivacyData extends BaseRender {

	public const SLUG = 'render_reports_privacy_data';
	public const TEMPLATE = '/wpadmin/components/reports/privacy_data.twig';

	/** @return array{vars:array{sections:array{active:PrivacySection,off:PrivacySection},providers:list<string>},strings:array<string,string>} */
	protected function getRenderData() :array {
		$sections = [
			'active' => [
				'icon'   => 'bi-check-circle text-success',
				'limit'  => 4,
				'title'  => __( 'Active on this site', 'wp-simple-firewall' ),
				'column' => __( 'What leaves this site', 'wp-simple-firewall' ),
				'why'    => __( 'Why this data is sent', 'wp-simple-firewall' ),
				'rows'   => [],
			],
			'off'    => [
				'icon'   => 'bi-dash-circle',
				'limit'  => 2,
				'title'  => __( 'Off on this site', 'wp-simple-firewall' ),
				'column' => __( 'What would be sent', 'wp-simple-firewall' ),
				'why'    => __( 'Why this data would be sent', 'wp-simple-firewall' ),
				'rows'   => [],
			],
		];
		$providers = [];
		foreach ( $this->services() as $key => [ $active, $row ] ) {
			$providers = \array_merge( $providers, $row[ 'providers' ] );
			$sections[ $active ? 'active' : 'off' ][ 'rows' ][ $key ] = $row;
		}

		$providers = \array_values( \array_unique( $providers ) );
		\sort( $providers, \SORT_NATURAL | \SORT_FLAG_CASE );
		return [
			'vars'    => [ 'sections' => $sections, 'providers' => $providers ],
			'strings' => [
				'intro'      => __( 'Shield is committed to protecting your privacy. We design each feature to send only the data it needs. You can turn off optional features to stop them from sharing data.', 'wp-simple-firewall' ),
				'privacy'    => __( 'When Shield checks for leaked passwords, the passwords themselves stay on your site. Shield’s usage statistics exclude your customer list, order history and post content. If you use ShieldBACKUPS, your encrypted backups can include these records.', 'wp-simple-firewall' ),
				'search'     => __( 'Search features or data', 'wp-simple-firewall' ),
				'provider'   => __( 'Provider', 'wp-simple-firewall' ),
				'all'        => __( 'All providers', 'wp-simple-firewall' ),
				'feature'    => __( 'Feature and provider', 'wp-simple-firewall' ),
				'logging'    => __( 'What the recipient keeps', 'wp-simple-firewall' ),
				'details'    => __( 'Provider details', 'wp-simple-firewall' ),
				'empty'      => __( 'No matching features. Try another search or provider.', 'wp-simple-firewall' ),
				'info'       => __( 'About requests and server logs', 'wp-simple-firewall' ),
				'logs'       => __( '“Shield logs no details” means Shield doesn’t retain the submitted data. Web servers may still keep temporary access logs.', 'wp-simple-firewall' ),
				'headers'    => __( 'Recipients see the sender’s IP address. WordPress normally adds your website address and WordPress version to the User-Agent header. For password checks and CrowdSec requests, Shield sends its name and version in that header instead.', 'wp-simple-firewall' ),
				'access'     => __( 'For vulnerability scans, email validation and malware checks, Shield uses a temporary key to confirm access. To get the key, it sends your website address and installation ID to Shield Security.', 'wp-simple-firewall' ),
				'wordpress'  => __( 'WordPress request defaults', 'wp-simple-firewall' ),
				'more'       => __( 'Show all', 'wp-simple-firewall' ),
				'less'       => __( 'Show fewer', 'wp-simple-firewall' ),
			],
		];
	}

	/**
	 * Describe configured behaviour without performing lookups, testing connections or collecting payloads.
	 * @return array<string,array{bool,PrivacyRow}>
	 */
	private function services() :array {
		$con = self::con();
		$comps = $con->comps;
		$lookup = $comps->opts_lookup;
		$enabled = $lookup->isPluginEnabled() && !$con->this_req->is_force_off;
		$pro = $con->isPremiumActive();
		$afs = $comps->scans->AFS();
		$areas = [ 'enable_core_file_integrity_scan', 'file_scan_areas' ];
		$site = __( 'Website address and Shield installation ID', 'wp-simple-firewall' );
		$names = __( 'Names and versions', 'wp-simple-firewall' );
		$assets = __( 'Plugin and theme data', 'wp-simple-firewall' );
		$noLog = null;
		$periodic = __( 'Periodic checks', 'wp-simple-firewall' );
		$wordpress = [ 'WordPress.org' => 'https://wordpress.org/about/privacy/' ];
		$crowdSec = [ 'CrowdSec' => 'https://www.crowdsec.net/privacy-policy' ];
		$wpLogs = __( 'WordPress.org collects IP addresses and keeps service logs.', 'wp-simple-firewall' );
		$labels = new StringsOptions();
		$diagnostics = __( 'When you request Debug Info', 'wp-simple-firewall' );
		$standard = __( 'Server IP address and website address', 'wp-simple-firewall' );
		$rows = [];

		$rows[ 'vulnerabilities' ] = $this->row(
			$enabled && $comps->scans->WPV()->isEnabled(), $labels->getFor( 'enable_wpvuln_scan' )[ 'name' ],
			$assets, [ $names ], __( 'Shield uses each name and version to check whether a known security flaw affects your installed copy.', 'wp-simple-firewall' ),
			$noLog, [ 'enable_wpvuln_scan' ], __( 'During a vulnerability scan', 'wp-simple-firewall' )
		);

		// Snapshot maintenance also runs independently of scans on the main site.
		$snapshots = is_main_network() && is_main_site();
		$integrity = [ $names ];
		$contributesHashes = $snapshots && $pro && $con->is_mode_live;
		if ( $contributesHashes ) {
			$integrity[] = __( 'File names and folders within each plugin or theme', 'wp-simple-firewall' );
			$integrity[] = __( 'Digital fingerprints of files (no file contents)', 'wp-simple-firewall' );
		}
		$rows[ 'integrity' ] = $this->row(
			$snapshots || ( $enabled && ( $afs->isScanEnabledPlugins() || $afs->isScanEnabledThemes() ) ),
			$labels->getFor( 'enable_core_file_integrity_scan' )[ 'name' ].' · '.__( 'Plugins and themes', 'wp-simple-firewall' ), $assets, $integrity,
			$snapshots ? __( 'Shield uses the name and version to find the original files for comparison. It checks for originals even when scans are off.', 'wp-simple-firewall' )
				: __( 'Shield uses the name and version to find the original files so the scanner can spot changes.', 'wp-simple-firewall' ),
			$contributesHashes ? __( 'Shield saves file names, folders and fingerprints to recognise matching copies of the same file.', 'wp-simple-firewall' ) : $noLog,
			$areas, $snapshots ? __( 'Automatic background checks', 'wp-simple-firewall' ) : __( 'During a file scan', 'wp-simple-firewall' )
		);
		$automatic = $enabled && $afs->isEnabledMalwareScanPHP() && $pro;
		$canSubmit = $con->caps->canScanMalwareMalai() && !$afs->isRestricted();
		$manualOnly = $canSubmit && !$automatic;
		$sample = __( 'File name, type and full contents of each submitted file', 'wp-simple-firewall' );
		$rows[ 'malware' ] = $this->row(
			$automatic || $canSubmit, __( 'WordPress File Scanner · PHP Malware', 'wp-simple-firewall' ), __( 'Suspicious files', 'wp-simple-firewall' ),
			$manualOnly ? [ $sample ] : [ __( 'Digital fingerprints of suspicious files', 'wp-simple-firewall' ), $sample ],
			$manualOnly ? __( 'When you select MAL{ai} in Scan Results, Shield needs the file contents to check the code for malware.', 'wp-simple-firewall' )
				: __( 'Shield uses the fingerprint to check for known malware. If it needs a closer look, it requests the full file to examine the code.', 'wp-simple-firewall' ),
			__( 'Shield may save the file, its name, fingerprint and result. It doesn’t link the sample to your website.', 'wp-simple-firewall' ),
			$areas,
			$manualOnly ? __( 'Only when you submit a file', 'wp-simple-firewall' ) : ( $canSubmit ? __( 'After a scan or when you submit a file', 'wp-simple-firewall' ) : __( 'After a malware scan', 'wp-simple-firewall' ) )
		);
		$rows[ 'telemetry' ] = $this->row(
			( new PluginTelemetry() )->isEnabled(), __( 'Usage Statistics (telemetry)', 'wp-simple-firewall' ), __( 'Website and usage data', 'wp-simple-firewall' ),
			[
				$pro ? __( 'Website address, site fingerprint and Shield installation ID', 'wp-simple-firewall' ) : __( 'Site fingerprint and Shield installation ID', 'wp-simple-firewall' ),
				__( 'WordPress, PHP and Shield versions, language and selected Shield settings', 'wp-simple-firewall' ),
				__( 'Counts of plugins, available updates and security events', 'wp-simple-firewall' ),
			],
			__( 'The installation ID connects daily summaries from the same site. The totals show which features people use.', 'wp-simple-firewall' ),
			__( 'Shield saves each summary with your installation ID.', 'wp-simple-firewall' ), [ 'enable_tracking' ], __( 'Daily if you opt in', 'wp-simple-firewall' )
		);
		$rows[ 'detection' ] = $this->row(
			true, __( 'Accurate visitor IP detection', 'wp-simple-firewall' ), '',
			[ __( 'Administrator’s public IP address', 'wp-simple-firewall' ), __( 'Website address sent by the administrator’s browser', 'wp-simple-firewall' ) ],
			__( 'Shield uses an administrator’s public IP address to check that it can identify visitors correctly.', 'wp-simple-firewall' ),
			$noLog, [ 'visitor_address_source' ], __( 'Periodically on admin pages', 'wp-simple-firewall' )
		);
		$rows[ 'hostname' ] = $this->row(
			true, __( 'IP Analysis', 'wp-simple-firewall' ), '',
			$pro ? [ __( 'IP address you look up', 'wp-simple-firewall' ), $site, __( 'One-time verification code', 'wp-simple-firewall' ) ] : [ __( 'IP address you look up', 'wp-simple-firewall' ) ],
			__( 'Shield uses the IP address to find its country and hostname. It can send that IP to CrowdSec to check for reported attacks.', 'wp-simple-firewall' ),
			__( 'We haven’t confirmed how long Shield or CrowdSec keeps these requests.', 'wp-simple-firewall' ), [], __( 'When you open IP details or request them by API', 'wp-simple-firewall' ),
			[ 'Shield Security' => '' ] + $crowdSec
		);
		$rows[ 'crawler' ] = $this->row(
			$enabled, __( 'Facebook crawler verification', 'wp-simple-firewall' ), '', [ __( 'The bot’s IPv6 address', 'wp-simple-firewall' ) ],
			__( 'Shield checks who owns the IP address to verify that a visit really came from Facebook.', 'wp-simple-firewall' ),
			$noLog, [], __( 'When Shield can’t verify a Facebook crawler locally', 'wp-simple-firewall' )
		);
		$rows[ 'email' ] = $this->row(
			$enabled && !empty( $lookup->getEmailValidateChecks() ), $labels->getFor( 'reg_email_validate' )[ 'name' ], '', [ __( 'User’s email address', 'wp-simple-firewall' ) ],
			__( 'Shield needs the email address to run the checks you chose under Email Validation Checks.', 'wp-simple-firewall' ), $noLog,
			[ 'reg_email_validate', 'email_checks' ], __( 'When WordPress creates or updates an account', 'wp-simple-firewall' )
		);
		$rows[ 'suresend' ] = $this->row(
			Provider\Email::ProviderEnabled() && ( new SureSendController() )->isEnabledFor2FA(),
			__( 'SureSend Emails · Login codes', 'wp-simple-firewall' ), __( 'Administrator login', 'wp-simple-firewall' ),
			[ __( 'Email address and IP address used to sign in', 'wp-simple-firewall' ), __( 'One-time code, login time and time zone', 'wp-simple-firewall' ), $site ],
			__( 'SureSend gives Postmark the address and code to deliver the email. The IP and time help the administrator recognise the sign-in attempt.', 'wp-simple-firewall' ),
			__( 'Shield logs no details. Postmark keeps the email and delivery history for 45 days by default.', 'wp-simple-firewall' ),
			[ 'enable_email_authentication', 'suresend_emails' ], __( 'When an administrator needs an email code', 'wp-simple-firewall' ),
			[ 'Shield Security' => '', 'Postmark' => 'https://postmarkapp.com/support/article/how-does-the-retention-add-on-work' ]
		);
		$files = $comps->file_locker->getFilesToLock();
		$locked = $enabled && $con->opts->optHasAccess( 'file_locker' ) && !empty( $files );
		$lockerFields = [
			__( 'Protect a file — website address and Shield installation ID to request an encryption key', 'wp-simple-firewall' ),
			__( 'View or restore the original — the encrypted file, encrypted password and key ID when needed', 'wp-simple-firewall' ),
			__( 'Compare changes — full contents of the original and current files', 'wp-simple-firewall' ),
		];
		if ( !$locked || \in_array( 'wpconfig', $files, true ) ) {
			$lockerFields[] = __( 'For wp-config.php, this can include database passwords and security keys', 'wp-simple-firewall' );
		}
		$rows[ 'locker' ] = $this->row(
			$locked, $labels->getFor( 'file_locker' )[ 'name' ], '', $lockerFields,
			__( 'File Locker saves the encrypted copy on your site. Shield needs that copy to unlock the original and both versions to show what changed.', 'wp-simple-firewall' ),
			$noLog, [ 'file_locker' ], __( 'When you protect, review or restore a file', 'wp-simple-firewall' )
		);
		$rows[ 'comparison' ] = $this->row(
			true, __( 'Scan Results · Compare files', 'wp-simple-firewall' ), '',
			[ __( 'WordPress.org receives the file path and software version', 'wp-simple-firewall' ), __( 'Shield receives both files in full', 'wp-simple-firewall' ) ],
			__( 'WordPress.org uses the path and version to find the original. Shield compares both copies to show which lines changed.', 'wp-simple-firewall' ),
			__( 'Shield logs no details.', 'wp-simple-firewall' ).' '.$wpLogs, [], __( 'When you open a file comparison', 'wp-simple-firewall' ), [ 'Shield Security' => '' ] + $wordpress
		);
		$rows[ 'pdf' ] = $this->row(
			true, __( 'Reports · PDF download', 'wp-simple-firewall' ), '', [ __( 'Full report, including your website address and security findings', 'wp-simple-firewall' ) ],
			__( 'Shield needs the entire report to turn it into a PDF on its servers.', 'wp-simple-firewall' ), $noLog, [], __( 'When you request a PDF', 'wp-simple-firewall' )
		);
		$rows[ 'licence' ] = $this->row(
			true, __( 'ShieldPRO licence', 'wp-simple-firewall' ), '',
			[ $site, __( 'Shield and PHP versions', 'wp-simple-firewall' ), __( 'API key only if you activate through WP-CLI', 'wp-simple-firewall' ) ],
			__( 'Shield uses the website address and installation ID to confirm which site your licence covers.', 'wp-simple-firewall' ),
			__( 'Shield records licence checks and activations for your website.', 'wp-simple-firewall' ), [],
			$pro ? __( 'At activation and periodically afterwards', 'wp-simple-firewall' ) : __( 'When you check or activate a licence', 'wp-simple-firewall' ),
			[ 'Shield Security' => '' ], $con->plugin_urls->licenseCheck(), __( 'Open License', 'wp-simple-firewall' )
		);
		$rows[ 'handshake' ] = $this->row(
			$pro, __( 'ShieldPRO · Website verification', 'wp-simple-firewall' ), '', [ $site, __( 'One-time verification code', 'wp-simple-firewall' ) ],
			__( 'ShieldNET checks the code with your website to confirm the request really came from this installation.', 'wp-simple-firewall' ),
			$noLog, [], __( 'When connecting to ShieldPRO services', 'wp-simple-firewall' )
		);
		$rows[ 'translations' ] = $this->row(
			$enabled, __( 'Shield dashboard translations', 'wp-simple-firewall' ), '', [ $site, __( 'Requested language', 'wp-simple-firewall' ) ],
			__( 'Shield uses your WordPress language to select the right translation for the dashboard.', 'wp-simple-firewall' ), $noLog, [], __( 'When Shield checks for language updates', 'wp-simple-firewall' )
		);
		$rows[ 'bot_rules' ] = $this->row(
			$enabled, __( 'silentCAPTCHA · Bot detection', 'wp-simple-firewall' ), '',
			$pro ? [ $site, __( 'One-time verification code', 'wp-simple-firewall' ) ] : [ $standard ],
			__( 'Shield requests updated rules for silentCAPTCHA. It applies the rules locally without sending visitor activity.', 'wp-simple-firewall' ),
			$noLog, [], __( 'When silentCAPTCHA checks for new rules', 'wp-simple-firewall' )
		);
		$rows[ 'bot_test' ] = $this->row(
			true, __( 'Debug Info · silentCAPTCHA', 'wp-simple-firewall' ), '', [ $site, __( 'Address of the silentCAPTCHA script', 'wp-simple-firewall' ) ],
			__( 'If the local test fails, ShieldNET needs the page and script addresses to check whether visitors can load silentCAPTCHA.', 'wp-simple-firewall' ),
			$noLog, [], $diagnostics
		);
		$rows[ 'backups' ] = $this->row(
			$con->caps->canRestAPILevel2() && $comps->backups->isEnabled(), $con->labels->getBrandName( 'shieldbackups' ),
			__( 'WordPress files and database', 'wp-simple-firewall' ),
			[
				__( 'Uploads, plugins and themes', 'wp-simple-firewall' ),
				__( 'Posts, settings, user accounts and email addresses', 'wp-simple-firewall' ),
				__( 'Customer records and orders stored in your database', 'wp-simple-firewall' ),
			],
			__( 'ShieldBACKUPS needs both your files and database to restore your website if the original is lost.', 'wp-simple-firewall' ),
			__( 'ShieldBACKUPS keeps encrypted backups. Your site records when each backup ran and whether it succeeded.', 'wp-simple-firewall' ),
			[], __( 'When a backup runs', 'wp-simple-firewall' )
		);

		$rows[ 'sync' ] = $this->networkSync();

		$github = [ 'GitHub' => 'https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement' ];
		$githubLogs = __( 'GitHub collects IP addresses and request times.', 'wp-simple-firewall' );
		$rows[ 'patterns' ] = $this->row(
			$enabled && $afs->isEnabled(), __( 'WordPress File Scanner · Malware definitions', 'wp-simple-firewall' ), '',
			[ __( 'A request for detection rules, without any of your files', 'wp-simple-firewall' ) ],
			__( 'The scanner needs the rules to identify malicious code locally. It can request them from GitHub if Shield’s list is missing or incomplete.', 'wp-simple-firewall' ),
			__( 'Shield logs no details. If the scanner contacts GitHub, GitHub collects the server IP address and request time.', 'wp-simple-firewall' ), $areas, __( 'During a file scan', 'wp-simple-firewall' ), [ 'Shield Security' => '' ] + $github
		);
		$rows[ 'spam' ] = $this->row(
			$enabled && $lookup->enabledHumanCommentSpam(), __( 'Comment spam · Block Human SPAM', 'wp-simple-firewall' ), '',
			[ $standard ],
			__( 'Shield requests a list of spam terms from GitHub. It checks comments locally, so GitHub receives no comment text or author details.', 'wp-simple-firewall' ),
			$githubLogs, [ 'enable_comments_human_spam_filter' ], __( 'When a spam check needs a new word list', 'wp-simple-firewall' ), $github
		);
		$blocking = $enabled && $lookup->enabledCrowdSecAutoBlock();
		$rows[ 'blocklist' ] = $this->row(
			$blocking, $labels->getFor( 'cs_block' )[ 'name' ], '',
			[ __( 'A random CrowdSec machine ID and a password generated just for CrowdSec', 'wp-simple-firewall' ) ],
			__( 'CrowdSec uses these to recognise this Shield installation. The ID contains no name, email or website address.', 'wp-simple-firewall' ),
			__( 'CrowdSec keeps the registration and machine ID.', 'wp-simple-firewall' ),
			[ 'cs_block' ], __( 'When Shield connects to CrowdSec', 'wp-simple-firewall' ), $crowdSec
		);
		$rows[ 'enrolment' ] = $this->row(
			$blocking && !empty( ( new Enroll() )->configuredId() ),
			__( 'CrowdSec Console', 'wp-simple-firewall' ), '',
			[ __( 'Site name (your website address by default)', 'wp-simple-firewall' ), __( 'CrowdSec Enroll ID and tags', 'wp-simple-firewall' ), __( 'CrowdSec machine ID', 'wp-simple-firewall' ) ],
			__( 'The Enroll ID connects this site to your CrowdSec account. The name and tags help you find it in the console.', 'wp-simple-firewall' ),
			__( 'CrowdSec keeps the enrolment details.', 'wp-simple-firewall' ),
			[ 'cs_enroll_id' ], __( 'When you set an Enroll ID with CrowdSec IP Blocking on', 'wp-simple-firewall' ), $crowdSec
		);
		$rows[ 'crowdsec' ] = $this->row(
			$blocking && $con->is_mode_live,
			__( 'CrowdSec IP Blocking · Threat reports', 'wp-simple-firewall' ), __( 'Suspicious requests', 'wp-simple-firewall' ),
			[ __( 'Visitor IP address and browser identification', 'wp-simple-firewall' ), __( 'Requested page, request method and response code', 'wp-simple-firewall' ), __( 'Security event, time and CrowdSec machine ID', 'wp-simple-firewall' ) ],
			__( 'CrowdSec uses the IP address and request details to spot attacks reported by multiple sites. The machine ID identifies which installation reported each event.', 'wp-simple-firewall' ),
			__( 'CrowdSec usually keeps attacking IP addresses for up to three months, or up to a year for investigations or training.', 'wp-simple-firewall' ),
			[ 'cs_block' ], __( 'After a firewall block, spam attempt or similar event on a live site', 'wp-simple-firewall' ), $crowdSec
		);
		$rows[ 'passwords' ] = $this->row(
			$enabled && $lookup->isPassPreventPwned(), $labels->getFor( 'pass_prevent_pwned' )[ 'name' ], '',
			[ __( 'First five characters of a digital fingerprint of the password', 'wp-simple-firewall' ), __( 'Shield version', 'wp-simple-firewall' ) ],
			__( 'Those five characters let Shield request possible matches from known data breaches. Shield checks the full match locally without sending the password.', 'wp-simple-firewall' ),
			__( 'Have I Been Pwned keeps server logs for up to 31 days. It stores no details about who owns the password.', 'wp-simple-firewall' ),
			[ 'enable_password_policies', 'pass_prevent_pwned' ], __( 'At sign-in, registration or password change', 'wp-simple-firewall' ), [ 'Have I Been Pwned' => 'https://haveibeenpwned.com/Privacy' ]
		);
		$rows[ 'yubikey' ] = $this->row(
			Provider\Yubikey::ProviderEnabled(), __( 'YubiKey one-time passwords', 'wp-simple-firewall' ), '',
			[ __( 'One-time password including the key’s public ID', 'wp-simple-firewall' ), __( 'Yubico client ID and a random verification code', 'wp-simple-firewall' ) ],
			__( 'Yubico uses the key ID to verify the code and check that nobody has used it before.', 'wp-simple-firewall' ),
			__( 'Yubico keeps a counter for each key to prevent reuse, plus system and access logs.', 'wp-simple-firewall' ),
			[ 'enable_yubikey', 'yubikey_app_id', 'yubikey_api_key' ], __( 'When you register a YubiKey or sign in with it', 'wp-simple-firewall' ),
			[ 'Yubico' => 'https://downloads.yubico.com/support/YubiCloud_OTP_ValidationService_1.2_en.pdf' ]
		);
		$rows[ 'help' ] = $this->row(
			true, __( 'Shield Help widget', 'wp-simple-firewall' ), __( 'Administrator’s browser', 'wp-simple-firewall' ),
			[ __( 'IP address, browser and device ID', 'wp-simple-firewall' ), __( 'Page addresses and help articles viewed', 'wp-simple-firewall' ), __( 'Name, email and message if you contact support', 'wp-simple-firewall' ) ],
			__( 'Loading the widget connects your browser to Help Scout, even when it stays closed. Help Scout uses your email to reply if you contact support.', 'wp-simple-firewall' ),
			__( 'Help Scout remembers your device ID and saves support conversations.', 'wp-simple-firewall' ),
			[], __( 'When you visit Shield admin pages', 'wp-simple-firewall' ), [ 'Help Scout' => 'https://docs.helpscout.com/article/1233-manage-beacon-contact-settings' ]
		);
		$rows[ 'server' ] = $this->row(
			true, __( 'IP Blocking · Server IP detection', 'wp-simple-firewall' ), '', [ __( 'Server’s public IPv4 or IPv6 address', 'wp-simple-firewall' ) ],
			__( 'Shield asks ipify for your server’s public IP address so it can avoid blocking your own website.', 'wp-simple-firewall' ),
			__( 'ipify does not log visitor information.', 'wp-simple-firewall' ), [], $periodic, [ 'ipify' => 'https://www.ipify.org/' ]
		);
		$rows[ 'clock' ] = $this->row(
			true, __( 'Debug Info · Server clock check', 'wp-simple-firewall' ), '', [ $standard ],
			__( 'Debug Info asks Shield for the current time to check your server clock. This request includes no diagnostic results.', 'wp-simple-firewall' ), $noLog, [], $diagnostics
		);
		return $rows;
	}

	/** @return array{bool,PrivacyRow} */
	private function networkSync() :array {
		$con = self::con();
		$sync = $con->comps->import_export;
		$hasMaster = $sync->getImportExportMasterImportUrl() !== '';
		$hasClients = ( new SiteRepository() )->countActiveRows() > 0;
		$fields = [];
		if ( $hasMaster ) {
			$fields[] = __( 'Import settings — the master site receives this site’s address and import ID, plus a setup key if you enter one', 'wp-simple-firewall' );
		}
		if ( $hasClients ) {
			$fields[] = __( 'Invite client sites — they receive this site’s address', 'wp-simple-firewall' );
			$fields[] = __( 'Share settings — connected clients receive the settings you select, Shield version and export time', 'wp-simple-firewall' );
			$fields[] = __( 'IP bypass rules and sidebar shortcuts if included in your sync profile', 'wp-simple-firewall' );
		}
		$configured = $hasMaster || $hasClients;
		if ( !$configured ) {
			$fields = [
				__( 'A master site receives this site’s address and import ID', 'wp-simple-firewall' ),
				__( 'Client sites receive the Shield settings you choose to share', 'wp-simple-firewall' ),
			];
		}

		return $this->row(
			$sync->isSyncEnabled() && $configured, __( 'Network Sync', 'wp-simple-firewall' ),
			$configured ? '' : __( 'No master or client sites configured', 'wp-simple-firewall' ), $fields,
			$configured ? __( 'Network Sync uses the site address and import ID to make sure each connected WordPress site gets the settings chosen for it.', 'wp-simple-firewall' )
				: __( 'Nothing is sent. Network Sync lets you import settings from a master site or share them with client sites.', 'wp-simple-firewall' ),
			__( 'Connected sites record sync activity and save the settings they import.', 'wp-simple-firewall' ),
			[], __( 'When you invite a site or sync settings', 'wp-simple-firewall' ), [ __( 'Other WordPress sites', 'wp-simple-firewall' ) => '' ],
			$con->plugin_urls->adminTopNav( PluginNavs::NAV_TOOLS, PluginNavs::SUBNAV_TOOLS_IMPORT ),
			$hasClients ? __( 'View client sites in Network Sync', 'wp-simple-firewall' ) : ( $hasMaster ? __( 'View master site in Network Sync', 'wp-simple-firewall' ) : __( 'Open Network Sync', 'wp-simple-firewall' ) )
		);
	}

	/**
	 * @param list<string> $fields
	 * @param list<string> $options
	 * @param array<string,string> $providers Provider name to policy URL, empty when there is no link.
	 * @return array{bool,PrivacyRow}
	 */
	private function row( bool $active, string $feature, string $subject, array $fields, string $why, ?string $logging,
						  array $options = [], string $trigger = '', array $providers = [ 'Shield Security' => '' ],
						  string $settingsUrl = '', string $settingsLabel = '' ) :array {
		if ( !empty( $options ) ) {
			$setting = ( new StringsOptions() )->getFor( $options[ 0 ] )[ 'name' ];
			$settingsLabel = __( 'Change settings', 'wp-simple-firewall' ).' · '.$setting;
		}
		return [ $active, [
			'feature'        => $feature,
			'subject'        => $subject,
			'fields'         => $fields,
			'why'            => $why,
			'trigger'        => $trigger,
			'providers'      => \array_keys( $providers ),
			'sources'        => \array_filter( $providers ),
			'no_log'         => $logging === null,
			'logging'        => $logging ?? __( 'Shield logs no details', 'wp-simple-firewall' ),
			'drawer'         => empty( $options ) ? [] : $this->settings( $options ),
			'settings_url'   => $settingsUrl,
			'settings_label' => $settingsLabel,
		] ];
	}

	/**
	 * Use the same panel as Configure, including parent switches for dependent options.
	 * @param non-empty-list<string> $options
	 * @return PrivacyDrawer
	 */
	private function settings( array $options ) :array {
		$panel = ConfigureGoalPanels::topicForOption( $options[ 0 ] );
		$zones = [];
		foreach ( $options as $option ) {
			$zones[] = self::con()->opts->optDef( $option )[ 'zone_comp_slugs' ][ 0 ];
		}
		return [
			'zone_component_action' => ZoneComponentConfig::SLUG,
			'zone_component_slug'   => \implode( ',', \array_unique( $zones ) ),
			'option_keys'           => \implode( ',', $options ),
			'configure_panel'       => $panel[ 'goal' ].':'.$panel[ 'topic' ],
			'form_context'          => 'reports_privacy',
		];
	}
}
