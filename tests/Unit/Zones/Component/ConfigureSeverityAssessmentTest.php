<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Zones\Component;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Ops\BuildFileFromFileKey;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Utility\FileLockKeyApplicability;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\Provider\{
	BackupCodes,
	Email,
	GoogleAuth,
	Passkey,
	Yubikey
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginControllerInstaller;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Component\{
	AnonRestApiDisable,
	AutoIpBlocking,
	Base as ComponentBase,
	BotActions,
	CommentSpamBlockBot,
	CommentSpamBlockHuman,
	ContactFormSpamBlockBot,
	CrowdsecBlocking,
	FileEditingBlock,
	FileLocker,
	FileScanning,
	InactiveUsers,
	LoginHide,
	LoginProtectionForms,
	PasswordPolicies,
	PasswordStrength,
	PwnedPasswords,
	RateLimiting,
	ScanScheduling,
	SecadminEnabled,
	SecadminWpAdmins,
	SecadminWpOptions,
	SessionTheftProtection,
	SilentCaptcha,
	SpamUserRegisterBlock,
	TrustedCommenters,
	TwoFactorAuth,
	UsernameFishingBlock,
	VulnerabilityScanning,
	WebApplicationFirewall,
	XmlRpcDisable
};
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Zone\Firewall as FirewallZone;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Zone\Login as LoginZone;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Zone\Users as UsersZone;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\SecurityZonesCon;

class ConfigureSeverityAssessmentTest extends BaseUnitTest {

	/**
	 * Option keys the site's plan doesn't include, and "option:choice" for single choices it doesn't.
	 * @var list<string>
	 */
	private array $optionsOutsidePlan = [];

	/**
	 * Capabilities the site's licence grants, by method name: none unless a test says so.
	 * @var list<string>
	 */
	private array $capsGranted = [];

	protected function setUp() :void {
		parent::setUp();
		$_SERVER[ 'HTTP_USER_AGENT' ] = 'Unit Test Agent';
		$this->optionsOutsidePlan = [];
		$this->capsGranted = [];

		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
		Functions\when( '_n' )->alias(
			static fn( string $single, string $plural, int $count, ...$unused ) :string => $count === 1 ? $single : $plural
		);
		Functions\when( 'esc_html' )->alias( static fn( string $text ) :string => $text );
		Functions\when( 'sanitize_key' )->alias(
			static fn( $text ) :string => \is_string( $text )
				? ( \preg_replace( '/[^a-z0-9_-]/', '', \strtolower( \trim( $text ) ) ) ?? '' )
				: ''
		);
	}

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	/**
	 * Off but not called out: tuning, extras, choices that can break other things, and what another topic already
	 * says. Each is shown as off, never as a problem.
	 */
	public function test_protections_that_are_off_but_not_called_out() :void {
		$noPin = [ 'sec_admin' => new class { public function isEnabledSecAdmin() :bool { return false; } } ];
		$policiesOff = [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'isPassPoliciesEnabled' => false ] ) ];
		$cases = [
			'username fishing'    => [ fn() => new UsernameFishingBlock(), [ 'block_author_discovery' => 'N' ], [] ],
			'xml-rpc'             => [ fn() => new XmlRpcDisable(), [ 'disable_xmlrpc' => 'N' ], [] ],
			'anonymous rest api'  => [ fn() => new AnonRestApiDisable(), [ 'disable_anonymous_restapi' => 'N' ], [] ],
			'rate limiting'       => [ fn() => new RateLimiting(), [], [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'enabledTrafficLimiter' => false ] ) ] ],
			// Without a PIN there's no Security Admin to restrict them to: the PIN's topic raises that.
			'security admin options without a pin' => [ fn() => new SecadminWpOptions(), [ 'admin_access_restrict_options' => 'N' ], $noPin ],
			'security admin admins without a pin'  => [ fn() => new SecadminWpAdmins(), [ 'admin_access_restrict_admin_users' => 'N' ], $noPin ],
			// Password policies being off is raised once, by their own topic.
			'password strength without policies'   => [ fn() => new PasswordStrength(), [ 'pass_min_strength' => 2 ], $policiesOff ],
			'pwned passwords without policies'     => [ fn() => new PwnedPasswords(), [ 'pass_prevent_pwned' => 'N' ], $policiesOff ],
			'inactive users'      => [ fn() => new InactiveUsers(), [], [ 'user_suspend' => new class {
				public function isSuspendManualEnabled() :bool {
					return false;
				}

				public function isSuspendAutoIdleEnabled() :bool {
					return false;
				}

				public function isSuspendAutoPasswordEnabled() :bool {
					return false;
				}
			} ] ],
			'spam registration'   => [ fn() => new SpamUserRegisterBlock(), [], [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'getEmailValidateChecks' => [] ] ) ] ],
			'comment spam human'  => [ fn() => new CommentSpamBlockHuman(), [], [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'enabledHumanCommentSpam' => false ] ) ] ],
			'contact form spam'   => [ fn() => new ContactFormSpamBlockBot(), [], [ 'forms_spam' => new class { public function getInstalled() :array { return [ FakeSpamForm::class ]; } } ] ],
		];

		foreach ( $cases as $label => [ $factory, $optValues, $componentOverrides ] ) {
			$this->installController( $optValues, $componentOverrides );
			$row = $this->firstConfigureRow( $factory() );
			$this->assertSame( EnumEnabledStatus::OFF, $row[ 'enabled_status' ] ?? null, $label );
		}

		// Trust is tuning: said, and not even off.
		$this->installController( [], [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'getCommenterTrustedMinimum' => 1 ] ) ] );
		$this->assertSame( EnumEnabledStatus::GOOD, $this->firstConfigureRow( new TrustedCommenters() )[ 'enabled_status' ] );
	}

	/**
	 * Important: a real weakness worth deciding on, a strong recommendation Shield doesn't force.
	 */
	public function test_important_weaknesses_are_important_not_critical() :void {
		$pin = [ 'sec_admin' => new class { public function isEnabledSecAdmin() :bool { return true; } } ];
		$cases = [
			'file editing'           => [ fn() => new FileEditingBlock(), [ 'disable_file_editing' => 'N' ], [] ],
			'crowdsec'               => [ fn() => new CrowdsecBlocking(), [], [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'enabledCrowdSecAutoBlock' => false ] ) ] ],
			'comment spam bot'       => [ fn() => new CommentSpamBlockBot(), [], [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'enabledSilentCaptchaCommentSpam' => false ] ) ] ],
			'password policies'      => [ fn() => new PasswordPolicies(), [], [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'isPassPoliciesEnabled' => false ] ) ] ],
			'security admin options' => [ fn() => new SecadminWpOptions(), [ 'admin_access_restrict_options' => 'N' ], $pin ],
			'security admin admins'  => [ fn() => new SecadminWpAdmins(), [ 'admin_access_restrict_admin_users' => 'N' ], $pin ],
		];

		foreach ( $cases as $label => [ $factory, $optValues, $componentOverrides ] ) {
			$this->installController( $optValues, $componentOverrides );
			$row = $this->firstConfigureRow( $factory() );
			$this->assertSame( EnumEnabledStatus::OKAY, $row[ 'enabled_status' ] ?? null, $label );
		}
	}

	/**
	 * Critical is kept for Shield's core protections being off.
	 */
	public function test_core_protections_off_are_critical() :void {
		$cases = [
			'security admin'      => [ fn() => new SecadminEnabled(), [], [ 'sec_admin' => new class { public function isEnabledSecAdmin() :bool { return false; } } ] ],
			'automatic ip blocks' => [ fn() => new AutoIpBlocking(), [], [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'enabledIpAutoBlock' => false ] ) ] ],
		];

		foreach ( $cases as $label => [ $factory, $optValues, $componentOverrides ] ) {
			$this->installController( $optValues, $componentOverrides );
			$row = $this->firstConfigureRow( $factory() );
			$this->assertSame( EnumEnabledStatus::BAD, $row[ 'enabled_status' ] ?? null, $label );
		}
	}

	public function test_a_reason_only_a_setting_outside_the_plan_fixes_is_not_raised() :void {
		$this->optionsOutsidePlan = [ 'pass_min_strength' ];
		$this->installController(
			[ 'pass_min_strength' => 2 ],
			[ 'opts_lookup' => $this->buildOptsLookupStub( [ 'isPassPoliciesEnabled' => false ] ) ]
		);

		$row = $this->firstConfigureRow( new PasswordStrength() );

		// The component still has a setting the site can change, and nothing left to say about it.
		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );
		$this->assertSame( [], $row[ 'explanations' ] );
	}

	public function test_a_component_wholly_outside_the_plan_says_nothing() :void {
		$this->optionsOutsidePlan = [ 'reg_email_validate', 'email_checks' ];
		$this->installController(
			[],
			[ 'opts_lookup' => $this->buildOptsLookupStub( [ 'getEmailValidateChecks' => [] ] ) ]
		);

		$row = $this->firstConfigureRow( new SpamUserRegisterBlock() );

		$this->assertSame( EnumEnabledStatus::NEUTRAL, $row[ 'enabled_status' ] );
		$this->assertSame( [], $row[ 'explanations' ] );
	}

	public function test_file_scanning_only_asks_for_the_areas_the_plan_includes() :void {
		$scanning = [
			'afsEnabled'    => true,
			'fileScanAreas' => [ 'wp' ],
			'wpCoreEnabled' => true,
		];
		$outsidePlan = [
			'file_repair_areas',
			'file_scan_areas:malware_php',
			'file_scan_areas:plugins',
			'file_scan_areas:themes',
			'file_scan_areas:wpcontent',
			'file_scan_areas:wproot',
		];

		$this->optionsOutsidePlan = $outsidePlan;
		$this->installController( [], [ 'scans' => $this->buildScansComponent( $scanning ) ] );
		$onlyCoreAvailable = $this->firstConfigureRow( new FileScanning() );

		$this->optionsOutsidePlan = [];
		$this->installController( [ 'file_repair_areas' => [ 'wp', 'plugin', 'theme' ] ], [
			'scans' => $this->buildScansComponent( \array_merge( $scanning, [ 'repairWp' => true ] ) ),
		] );
		$everythingAvailable = $this->firstConfigureRow( new FileScanning() );

		$this->assertSame( EnumEnabledStatus::GOOD, $onlyCoreAvailable[ 'enabled_status' ] );
		$this->assertSame( [], $onlyCoreAvailable[ 'explanations' ] );
		// One recommendation for the unscanned areas together, and one for each repair that can't run: each said,
		// none raised.
		$this->assertSame( EnumEnabledStatus::GOOD, $everythingAvailable[ 'enabled_status' ] );
		$this->assertCount( 3, $everythingAvailable[ 'explanations' ] );
		$this->assertSame( 'file_scan_areas', $this->fixedBy( $everythingAvailable[ 'explanations' ][ 0 ] ) );
	}

	public function test_scan_scheduling_only_says_once_daily() :void {
		$this->installController( [ 'scan_frequency' => 1 ] );

		$row = $this->firstConfigureRow( new ScanScheduling() );

		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] ?? null );
		$this->assertCount( 1, $row[ 'explanations' ] ?? [] );
	}

	public function test_file_scanning_uses_shared_scan_and_repair_definitions() :void {
		$this->installController(
			[
				'enable_core_file_integrity_scan' => 'Y',
				'file_scan_areas'                 => [ 'malware_php', 'plugins', 'themes', 'wpcontent', 'wproot' ],
				'file_repair_areas'               => [ 'plugin', 'theme' ],
			],
			[
				'scans' => $this->buildScansComponent( [
					'afsEnabled'     => true,
					'fileScanAreas'  => [ 'malware_php', 'plugins', 'themes', 'wpcontent', 'wproot' ],
					'malwareEnabled' => true,
					'wpCoreEnabled'  => false,
					'pluginsEnabled' => true,
					'themesEnabled'  => true,
					'wpContentEnabled' => true,
					'wpRootEnabled'  => true,
					'repairWp'       => false,
					'repairPlugin'   => true,
					'repairTheme'    => true,
				] ),
			]
		);

		$row = $this->firstConfigureRow( new FileScanning() );

		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] ?? null );
		$this->assertCount( 2, $row[ 'explanations' ] ?? [] );
	}

	public function test_vulnerability_scanning_only_says_secondary_gaps() :void {
		$this->installController(
			[],
			[
				'scans' => $this->buildScansComponent( [
					'wpvEnabled'            => true,
					'wpvAutoupdatesEnabled' => false,
					'apcEnabled'            => false,
				] ),
			]
		);

		$row = $this->firstConfigureRow( new VulnerabilityScanning() );

		// The abandoned-plugin check and automatic updates are extras: said, not raised.
		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] ?? null );
		$this->assertCount( 2, $row[ 'explanations' ] ?? [] );
	}

	public function test_file_locker_requires_wpconfig_and_accepts_real_lock_keys() :void {
		$this->installController(
			[],
			[
				'file_locker' => new class {
					public function getFilesToLock() :array {
						return [ 'theme_functions', 'root_htaccess', 'root_index', 'root_webconfig' ];
					}

					public function lastCipherCheckFoundNone() :bool {
						return false;
					}
				},
			]
		);

		$row = $this->firstConfigureRow( $this->fileLockerForEnvironment() );

		// wp-config.php not being locked is said, not raised.
		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );
		$this->assertCount( 1, $row[ 'explanations' ] );

		$this->installController(
			[],
			[
				'file_locker' => new class {
					public function getFilesToLock() :array {
						return [ 'wpconfig', 'theme_functions', 'root_htaccess', 'root_index', 'root_webconfig' ];
					}

					public function lastCipherCheckFoundNone() :bool {
						return false;
					}
				},
			]
		);

		$row = $this->firstConfigureRow( $this->fileLockerForEnvironment() );

		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );
		$this->assertSame( [], $row[ 'explanations' ] );
	}

	public function test_file_locker_ignores_non_applicable_webconfig_in_configure() :void {
		$this->installController(
			[],
			[
				'file_locker' => new class {
					public function getFilesToLock() :array {
						return [ 'wpconfig', 'theme_functions', 'root_htaccess', 'root_index' ];
					}

					public function lastCipherCheckFoundNone() :bool {
						return false;
					}
				},
			]
		);

		$fileLocker = $this->fileLockerForEnvironment( false );
		$row = $this->firstConfigureRow( $fileLocker );

		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );
		$this->assertSame( [], $row[ 'explanations' ] );
	}

	public function test_file_locker_ignores_non_applicable_theme_functions_in_configure() :void {
		$this->installController(
			[],
			[
				'file_locker' => new class {
					public function getFilesToLock() :array {
						return [ 'wpconfig', 'root_htaccess', 'root_index', 'root_webconfig' ];
					}

					public function lastCipherCheckFoundNone() :bool {
						return false;
					}
				},
			]
		);

		$fileLocker = $this->fileLockerForEnvironment( true, [ 'theme_functions' ] );
		$row = $this->firstConfigureRow( $fileLocker );

		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );
		$this->assertSame( [], $row[ 'explanations' ] );
	}

	public function test_file_locker_saved_selection_drops_only_files_the_server_never_uses() :void {
		// A missing file stays selected: its lock is what lets the owner review or restore it.
		$applicability = $this->fileLockApplicability( false, [ 'theme_functions', 'root_htaccess' ] );

		$this->assertSame(
			[ 'wpconfig', 'root_htaccess', 'theme_functions', 'unknown_file' ],
			$applicability->removeServerUnsupportedKeys( [
				'wpconfig',
				'root_webconfig',
				'root_htaccess',
				'theme_functions',
				'unknown_file',
			] )
		);
	}

	public function test_file_locker_applicability_needs_the_server_to_use_the_file_and_the_file_to_exist() :void {
		$windowsWithoutHtaccess = $this->fileLockApplicability( true, [ 'root_htaccess' ] );
		$this->assertFalse( $windowsWithoutHtaccess->isApplicable( 'root_htaccess' ) );
		$this->assertTrue( $windowsWithoutHtaccess->isServerSupported( 'root_htaccess' ) );
		$this->assertTrue( $windowsWithoutHtaccess->isApplicable( 'root_webconfig' ) );

		$windowsWithoutWebConfig = $this->fileLockApplicability( true, [ 'root_webconfig' ] );
		$this->assertFalse( $windowsWithoutWebConfig->isApplicable( 'root_webconfig' ) );
		$this->assertTrue( $windowsWithoutWebConfig->isServerSupported( 'root_webconfig' ) );

		// A Web.config left on a non-IIS server still isn't one File Locker offers.
		$linux = $this->fileLockApplicability( false );
		$this->assertFalse( $linux->isApplicable( 'root_webconfig' ) );
		$this->assertFalse( $linux->isServerSupported( 'root_webconfig' ) );
	}

	public function test_file_locker_ignores_a_missing_root_htaccess_in_configure() :void {
		$this->installController(
			[],
			[
				'file_locker' => new class {
					public function getFilesToLock() :array {
						return [ 'wpconfig', 'theme_functions', 'root_index', 'root_webconfig' ];
					}

					public function lastCipherCheckFoundNone() :bool {
						return false;
					}
				},
			]
		);

		$row = $this->firstConfigureRow( $this->fileLockerForEnvironment( true, [ 'root_htaccess' ] ) );

		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );
		$this->assertSame( [], $row[ 'explanations' ] );
	}

	public function test_file_locker_says_a_selected_file_it_cannot_find_is_not_protected() :void {
		$this->installController(
			[],
			[
				'file_locker' => new class {
					public function getFilesToLock() :array {
						return [ 'wpconfig', 'theme_functions', 'root_htaccess', 'root_index', 'root_webconfig' ];
					}

					public function lastCipherCheckFoundNone() :bool {
						return false;
					}
				},
			]
		);

		// Which files are locked is said, never raised: only nothing locked, or nothing it can lock, is.
		$missingHtaccess = $this->fileLockerForEnvironment( true, [ 'root_htaccess' ] );
		$row = $this->firstConfigureRow( $missingHtaccess );
		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );
		$this->assertCount( 1, $row[ 'explanations' ] );
		$this->assertSame( 'file_locker', $this->fixedBy( $row[ 'explanations' ][ 0 ] ) );
		$this->assertSame( EnumEnabledStatus::GOOD, $missingHtaccess->enabledStatus() );

		$missingWpConfig = $this->fileLockerForEnvironment( true, [ 'wpconfig' ] );
		$row = $this->firstConfigureRow( $missingWpConfig );
		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );
		$this->assertCount( 1, $row[ 'explanations' ] );
		// One rule, wherever the level is read.
		$this->assertSame( $row[ 'enabled_status' ], $missingWpConfig->enabledStatus() );

		// A Web.config left selected on a server that doesn't use it isn't reported as missing.
		$row = $this->firstConfigureRow( $this->fileLockerForEnvironment( false, [ 'root_webconfig' ] ) );
		$this->assertSame( [], $row[ 'explanations' ] );
	}

	public function test_waf_is_important_not_critical_even_with_primary_rules_absent() :void {
		$this->installController( [
			'block_dir_traversal'    => 'N',
			'block_sql_queries'      => 'N',
			'block_field_truncation' => 'Y',
			'block_php_code'         => 'N',
			'block_aggressive'       => 'Y',
		] );

		$row = $this->firstConfigureRow( new WebApplicationFirewall() );

		$this->assertSame( EnumEnabledStatus::OKAY, $row[ 'enabled_status' ] ?? null );
		$this->assertCount( 4, $row[ 'explanations' ] ?? [] );
		// Each rule is its own setting, so its reason is shown there; only the summary is left for the panel's top.
		$this->assertSame(
			[ '', 'block_dir_traversal', 'block_sql_queries', 'block_php_code' ],
			\array_map( fn( string $text ) :string => $this->fixedBy( $text ), $row[ 'explanations' ] )
		);
	}

	/**
	 * The recommended level leaves the rules only Strong turns on switched off, so they're said, never raised. Any
	 * other rule switched off is Important.
	 */
	public function test_waf_rules_only_strong_turns_on_are_only_said_when_off() :void {
		$allOn = [
			'block_dir_traversal'    => 'Y',
			'block_sql_queries'      => 'Y',
			'block_field_truncation' => 'Y',
			'block_php_code'         => 'Y',
			'block_aggressive'       => 'Y',
		];
		foreach ( [
			'block_php_code'         => EnumEnabledStatus::GOOD,
			'block_aggressive'       => EnumEnabledStatus::GOOD,
			'block_field_truncation' => EnumEnabledStatus::OKAY,
		] as $ruleOff => $level ) {
			$this->installController( \array_merge( $allOn, [ $ruleOff => 'N' ] ) );

			$row = $this->firstConfigureRow( new WebApplicationFirewall() );

			$this->assertSame( $level, $row[ 'enabled_status' ], $ruleOff );
			$this->assertCount( 1, $row[ 'explanations' ], $ruleOff );
			$this->assertSame( $ruleOff, $this->fixedBy( $row[ 'explanations' ][ 0 ] ), $ruleOff );
			$this->assertSame(
				$level === EnumEnabledStatus::GOOD ? 'info' : 'warning',
				WebApplicationFirewall::explanationSeverity( $row[ 'explanations' ][ 0 ], $row[ 'enabled_status' ] ),
				$ruleOff
			);
		}
	}

	public function test_firewall_zone_owns_core_rule_components() :void {
		$this->installController();

		$zone = new FirewallZone();
		$components = $zone->components();

		$this->assertContains( WebApplicationFirewall::class, $components );
		$this->assertContains( UsernameFishingBlock::class, $components );
		$this->assertContains( FileEditingBlock::class, $components );
	}

	public function test_login_zone_owns_login_guard_components() :void {
		$this->installController();

		$zone = new LoginZone();
		$components = $zone->components();

		$this->assertContains( LoginProtectionForms::class, $components );
		$this->assertContains( LoginHide::class, $components );
		$this->assertContains( TwoFactorAuth::class, $components );
		$this->assertContains( SessionTheftProtection::class, $components );
	}

	public function test_users_zone_owns_user_management_components() :void {
		$this->installController();

		$zone = new UsersZone();

		$this->assertSame( [
			PasswordPolicies::class,
			PwnedPasswords::class,
			PasswordStrength::class,
			InactiveUsers::class,
			SpamUserRegisterBlock::class,
		], $zone->components() );
	}

	public function test_firewall_core_component_statuses_follow_options() :void {
		$enabledOptions = [
			'block_dir_traversal'    => 'Y',
			'block_sql_queries'      => 'Y',
			'block_field_truncation' => 'Y',
			'block_php_code'         => 'Y',
			'block_aggressive'       => 'Y',
			'disable_file_editing'   => 'Y',
			'block_author_discovery' => 'Y',
		];
		$this->installController( $enabledOptions );

		$enabledWaf = new WebApplicationFirewall();

		$this->assertSame( EnumEnabledStatus::GOOD, $enabledWaf->enabledStatus() );
		$this->assertSame( EnumEnabledStatus::GOOD, ( new FileEditingBlock() )->enabledStatus() );
		$this->assertSame( EnumEnabledStatus::GOOD, ( new UsernameFishingBlock() )->enabledStatus() );

		$disabledOptions = \array_merge( $enabledOptions, [
			'block_dir_traversal'    => 'N',
			'block_sql_queries'      => 'N',
			'block_field_truncation' => 'N',
			'block_php_code'         => 'N',
			'block_aggressive'       => 'N',
			'disable_file_editing'   => 'N',
			'block_author_discovery' => 'N',
		] );
		$this->installController( $disabledOptions );

		$disabledWaf = new WebApplicationFirewall();

		$this->assertSame( EnumEnabledStatus::OKAY, $disabledWaf->enabledStatus() );
		$this->assertSame( EnumEnabledStatus::OKAY, ( new FileEditingBlock() )->enabledStatus() );
		$this->assertSame( EnumEnabledStatus::OFF, ( new UsernameFishingBlock() )->enabledStatus() );
	}

	public function test_anonymous_rest_api_reason_is_shown_on_its_switch() :void {
		$this->installController( [ 'disable_anonymous_restapi' => 'N' ] );

		$row = $this->firstConfigureRow( new AnonRestApiDisable() );

		$this->assertCount( 1, $row[ 'explanations' ] );
		$this->assertSame( 'disable_anonymous_restapi', $this->fixedBy( $row[ 'explanations' ][ 0 ] ) );
	}

	public function test_spam_registration_reason_is_shown_on_the_setting_that_turns_the_checks_on() :void {
		$noChecks = [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'getEmailValidateChecks' => [] ] ) ];

		$this->installController( [ 'reg_email_validate' => 'disabled' ], $noChecks );
		$row = $this->firstConfigureRow( new SpamUserRegisterBlock() );
		$this->assertSame( 'reg_email_validate', $this->fixedBy( $row[ 'explanations' ][ 0 ] ) );

		$this->installController( [ 'reg_email_validate' => 'block' ], $noChecks );
		$row = $this->firstConfigureRow( new SpamUserRegisterBlock() );
		$this->assertSame( 'email_checks', $this->fixedBy( $row[ 'explanations' ][ 0 ] ) );
	}

	public function test_password_policies_being_off_is_said_once() :void {
		$this->installController(
			[ 'pass_prevent_pwned' => 'N', 'pass_min_strength' => 2 ],
			[ 'opts_lookup' => $this->buildOptsLookupStub( [ 'isPassPoliciesEnabled' => false ] ) ]
		);

		$fixedByPolicies = [];
		foreach ( [ new PasswordPolicies(), new PwnedPasswords(), new PasswordStrength() ] as $component ) {
			foreach ( $this->firstConfigureRow( $component )[ 'explanations' ] as $text ) {
				if ( $this->fixedBy( $text ) === 'enable_password_policies' ) {
					$fixedByPolicies[] = $text;
				}
			}
		}

		$this->assertCount( 1, $fixedByPolicies );
	}

	/**
	 * A password setting that's switched on but has no effect must say why: whether password policies are off,
	 * the setting itself is off, or both. The reason always sits on the component's own setting.
	 */
	public function test_password_settings_say_which_switch_stops_them_working() :void {
		// With policies off a setting is only said: the Password Policies component raises them being off, once. With
		// them on, pwned passwords allowed is Important, while no minimum strength is how policies start, so only said.
		$cases = [
			'pass_prevent_pwned' => [
				fn() => new PwnedPasswords(),
				[ 'pass_prevent_pwned' => 'N' ],
				[ 'pass_prevent_pwned' => 'Y' ],
				EnumEnabledStatus::OKAY,
			],
			'pass_min_strength'  => [
				fn() => new PasswordStrength(),
				[ 'pass_min_strength' => 2 ],
				[ 'pass_min_strength' => 4 ],
				EnumEnabledStatus::OFF,
			],
		];

		foreach ( $cases as $optionKey => [ $build, $settingOff, $settingOn, $levelWithPoliciesOn ] ) {
			$explanations = [];
			foreach ( [
				[ $settingOff, true, $levelWithPoliciesOn ],
				[ $settingOn, false, EnumEnabledStatus::OFF ],
				[ $settingOff, false, EnumEnabledStatus::OFF ],
			] as [ $opts, $policiesOn, $level ] ) {
				$this->installController( $opts, [
					'opts_lookup' => $this->buildOptsLookupStub( [ 'isPassPoliciesEnabled' => $policiesOn ] ),
				] );
				$row = $this->firstConfigureRow( $build() );
				$this->assertSame( $level, $row[ 'enabled_status' ], $optionKey );
				$this->assertCount( 1, $row[ 'explanations' ], $optionKey );
				$this->assertSame( $optionKey, $this->fixedBy( $row[ 'explanations' ][ 0 ] ), $optionKey );
				$explanations[] = $row[ 'explanations' ][ 0 ];
			}
			$this->assertCount( 3, \array_unique( $explanations ), $optionKey.': each cause needs its own explanation' );
		}
	}

	public function test_bot_actions_use_partial_primary_coverage() :void {
		$this->installController( [
			'track_logininvalid'   => 'disabled',
			'track_loginfailed'    => 'block',
			'track_xmlrpc'         => 'log',
			'track_fakewebcrawler' => 'disabled',
			'track_404'            => 'disabled',
			'track_linkcheese'     => 'disabled',
			'track_invalidscript'  => 'disabled',
			'track_useragent'      => 'block',
		] );

		$component = new BotActions();
		$row = $this->firstConfigureRow( $component );

		// With a main penalty on, which others are on is tuning: each is said, none is raised.
		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] ?? null );
		$this->assertCount( 6, $row[ 'explanations' ] ?? [] );

		$this->installController( [
			'track_logininvalid'   => 'disabled',
			'track_loginfailed'    => 'disabled',
			'track_xmlrpc'         => 'disabled',
			'track_fakewebcrawler' => 'block',
			'track_404'            => 'block',
			'track_linkcheese'     => 'block',
			'track_invalidscript'  => 'block',
			'track_useragent'      => 'block',
		] );
		$this->assertSame( EnumEnabledStatus::OKAY, $this->firstConfigureRow( new BotActions() )[ 'enabled_status' ] );
	}

	public function test_bot_actions_say_offenses_do_nothing_while_the_offense_limit_is_zero() :void {
		$signals = [
			'track_logininvalid'   => 'block',
			'track_loginfailed'    => 'block',
			'track_xmlrpc'         => 'block',
			'track_fakewebcrawler' => 'block',
			'track_404'            => 'block',
			'track_linkcheese'     => 'block',
			'track_invalidscript'  => 'block',
			'track_useragent'      => 'block',
		];
		$this->installController( $signals );
		$this->assertSame( EnumEnabledStatus::GOOD, $this->firstConfigureRow( new BotActions() )[ 'enabled_status' ] );

		$this->installController( $signals, [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'enabledIpAutoBlock' => false ] ) ] );
		$row = $this->firstConfigureRow( new BotActions() );

		// Said here, raised by automatic IP blocking being off.
		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );
		$this->assertSame( [ 'Responses that record an offense have no effect while the offense limit is 0.' ], $row[ 'explanations' ] );
	}

	public function test_contact_form_protection_needs_silentcaptcha_on() :void {
		$this->installController( [], [ 'opts_lookup' => $this->buildOptsLookupStub( [ 'enabledSilentCaptcha' => false ] ) ] );
		$row = $this->firstConfigureRow( new ContactFormSpamBlockBot() );

		$this->assertContains(
			"Contact forms aren't protected from bots because silentCAPTCHA is off: its minimum score is 0.",
			$row[ 'explanations' ]
		);
		// Not in effect, and not raised here: silentCAPTCHA being off is raised as Critical by its own topic.
		$this->assertSame( EnumEnabledStatus::OFF, $row[ 'enabled_status' ] );
	}

	public function test_file_scanning_says_plugin_and_theme_scans_need_a_temporary_folder() :void {
		$folderReason = "Plugin and theme files can't be scanned because Shield couldn't create a temporary folder.";

		$this->capsGranted = [ 'canScanPluginsThemesLocal' ];

		// Only core files are scanned, so nothing needs the folder.
		$this->installController( [], [
			'scans' => $this->buildScansComponent( [ 'afsEnabled' => true, 'fileScanAreas' => [ 'wp' ], 'wpCoreEnabled' => true ] ),
		], null, false );
		$row = $this->firstConfigureRow( new FileScanning() );
		$this->assertNotContains( $folderReason, $row[ 'explanations' ] );
		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );

		// Plugins are chosen, but without the folder Shield reads plugin scanning as off: it's the choice that counts.
		$this->installController( [], [
			'scans' => $this->buildScansComponent( [
				'afsEnabled'     => true,
				'fileScanAreas'  => [ 'wp', 'plugins' ],
				'wpCoreEnabled'  => true,
				'pluginsEnabled' => false,
			] ),
		], null, false );
		$row = $this->firstConfigureRow( new FileScanning() );
		$this->assertContains( $folderReason, $row[ 'explanations' ] );
		// A failure, not a choice, so it's Important where unscanned areas otherwise aren't raised.
		$this->assertSame( EnumEnabledStatus::OKAY, $row[ 'enabled_status' ] );
	}

	/**
	 * Scanning without any of the main areas still scans something, so it's Important; scanning nothing is Critical.
	 */
	public function test_file_scanning_without_the_main_areas_is_important_and_scanning_nothing_is_critical() :void {
		$this->installController( [], [
			'scans' => $this->buildScansComponent( [ 'afsEnabled' => true, 'fileScanAreas' => [ 'wpcontent' ], 'wpContentEnabled' => true ] ),
		] );
		$this->assertSame( EnumEnabledStatus::OKAY, $this->firstConfigureRow( new FileScanning() )[ 'enabled_status' ] );

		$this->installController( [], [
			'scans' => $this->buildScansComponent( [ 'afsEnabled' => true, 'fileScanAreas' => [] ] ),
		] );
		$this->assertSame( EnumEnabledStatus::BAD, $this->firstConfigureRow( new FileScanning() )[ 'enabled_status' ] );
	}

	/**
	 * Files chosen to lock, but none of them can be found: as good as nothing locked. With another file lockable,
	 * a missing one is only said.
	 */
	public function test_file_locker_with_no_lockable_file_chosen_is_important() :void {
		$this->installController( [], [
			'file_locker' => new class {
				public function getFilesToLock() :array {
					return [ 'root_htaccess' ];
				}

				public function lastCipherCheckFoundNone() :bool {
					return false;
				}
			},
		] );
		$row = $this->firstConfigureRow( $this->fileLockerForEnvironment( true, [ 'root_htaccess' ] ) );
		$this->assertSame( EnumEnabledStatus::OKAY, $row[ 'enabled_status' ] );
		// The missing file is the reason raised; wp-config.php not being locked is only said.
		$severities = \array_map( fn( string $text ) :string => ComponentBase::explanationSeverity( $text, $row[ 'enabled_status' ] ), $row[ 'explanations' ] );
		$this->assertSame( [ 'info', 'warning' ], \array_values( \array_unique( $severities ) ) );
		$missing = $row[ 'explanations' ][ \array_search( 'warning', $severities, true ) ];

		$this->installController( [], [
			'file_locker' => new class {
				public function getFilesToLock() :array {
					return [ 'wpconfig', 'root_htaccess' ];
				}

				public function lastCipherCheckFoundNone() :bool {
					return false;
				}
			},
		] );
		$row = $this->firstConfigureRow( $this->fileLockerForEnvironment( true, [ 'root_htaccess' ] ) );
		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );
		$this->assertContains( $missing, $row[ 'explanations' ] );

		// Assessed again with nothing lockable, the same reason is raised: the latest assessment wins, though the
		// one before marked it only said.
		$this->installController( [], [
			'file_locker' => new class {
				public function getFilesToLock() :array {
					return [ 'root_htaccess' ];
				}

				public function lastCipherCheckFoundNone() :bool {
					return false;
				}
			},
		] );
		$row = $this->firstConfigureRow( $this->fileLockerForEnvironment( true, [ 'root_htaccess' ] ) );
		$this->assertSame( 'warning', ComponentBase::explanationSeverity( $missing, $row[ 'enabled_status' ] ) );
	}

	public function test_file_locker_says_why_it_cannot_work_on_this_site() :void {
		$this->installController( [], [
			'file_locker' => new class {
				public function getFilesToLock() :array {
					return [ 'wpconfig', 'theme_functions', 'root_htaccess', 'root_index', 'root_webconfig' ];
				}

				public function lastCipherCheckFoundNone() :bool {
					return true;
				}
			},
			'license'     => new class {
				public function hasValidWorkingLicense() :bool {
					return true;
				}
			},
			'shieldnet'   => new class {
				public function canHandshake() :bool {
					return false;
				}
			},
		] );
		$row = $this->firstConfigureRow( $this->fileLockerForEnvironment() );

		$this->assertSame( EnumEnabledStatus::OKAY, $row[ 'enabled_status' ] );
		$this->assertSame( [
			"File Locker can't work because the last check found no encryption cipher it can use. It needs the PHP OpenSSL extension and a cipher it supports.",
			"File Locker can't work because this site can't connect to shieldnet API.",
		], $row[ 'explanations' ] );
		// Choosing files doesn't put these right, so they're recorded as put right by no setting, not left unstated:
		// otherwise a panel would show them beside the file choice, File Locker's only setting.
		$fixLookup = ComponentBase::explanationFixLookup();
		foreach ( $row[ 'explanations' ] as $explanation ) {
			$this->assertArrayHasKey( $explanation, $fixLookup );
			$this->assertSame( '', $fixLookup[ $explanation ] );
		}
	}

	public function test_silentcaptcha_only_says_low_thresholds() :void {
		$this->installController(
			[ 'antibot_minimum' => 20 ],
			[
				'altcha' => new class {
					public function complexityLevel() :string {
						return 'low';
					}
				},
			]
		);

		$row = $this->firstConfigureRow( new SilentCaptcha() );

		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] ?? null );
		$this->assertCount( 2, $row[ 'explanations' ] ?? [] );
	}

	public function test_login_protection_requires_wordpress_login_form_for_critical() :void {
		$this->installController(
			[
				'bot_protection_locations' => [ 'register' ],
				'login_limit_interval'     => 0,
			],
			[
				'forms_users' => $this->formsUsersStub(),
			]
		);

		$row = $this->firstConfigureRow( new LoginProtectionForms() );

		$this->assertSame( EnumEnabledStatus::BAD, $row[ 'enabled_status' ] ?? null );
		// One explanation for the unprotected forms, one for the cooldown.
		$this->assertCount( 2, $row[ 'explanations' ] ?? [] );
	}

	public function test_login_protection_names_every_unprotected_form_in_one_explanation() :void {
		$noProviders = [
			'forms_users' => $this->formsUsersStub(),
		];

		$explanations = [];
		foreach ( [ [ 'login', 'register' ], [ 'login' ], [] ] as $locations ) {
			$this->installController( [ 'bot_protection_locations' => $locations, 'login_limit_interval' => 5 ], $noProviders );
			$row = $this->firstConfigureRow( new LoginProtectionForms() );
			$this->assertCount( 1, $row[ 'explanations' ] );
			$this->assertSame( 'bot_protection_locations', $this->fixedBy( $row[ 'explanations' ][ 0 ] ) );
			$explanations[] = $row[ 'explanations' ][ 0 ];
		}
		$this->assertCount( 3, \array_unique( $explanations ) );

		$this->installController( [ 'bot_protection_locations' => [ 'login', 'register', 'password' ], 'login_limit_interval' => 5 ], $noProviders );
		$this->assertSame( [], $this->firstConfigureRow( new LoginProtectionForms() )[ 'explanations' ] );
	}

	public function test_login_protection_says_no_wordpress_form_is_protected_while_wordpress_is_unticked() :void {
		$this->installController(
			[ 'bot_protection_locations' => [ 'login', 'register', 'password' ], 'login_limit_interval' => 5 ],
			[ 'forms_users' => $this->formsUsersStub( [], [] ) ]
		);

		$component = new LoginProtectionForms();
		$row = $this->firstConfigureRow( $component );
		$this->assertSame( EnumEnabledStatus::BAD, $row[ 'enabled_status' ] );
		$this->assertCount( 1, $row[ 'explanations' ] );
		// Ticking the locations wouldn't help: the warning sits on the provider setting that does.
		$this->assertSame( 'user_form_providers', $this->fixedBy( $row[ 'explanations' ][ 0 ] ) );
		$this->assertSame( EnumEnabledStatus::BAD, $component->enabledStatus() );
	}

	public function test_login_protection_uses_secondary_gaps_as_warning_once_login_is_protected() :void {
		$this->capsGranted = [ 'canThirdPartyScanUsers' ];
		$this->installController(
			[
				'bot_protection_locations' => [ 'login' ],
				'login_limit_interval'     => 0,
			],
			[
				'forms_users' => $this->formsUsersStub( [ 'third_party_form' => FakeThirdPartyLoginForm::class ] ),
			]
		);

		$row = $this->firstConfigureRow( new LoginProtectionForms() );

		$this->assertSame( EnumEnabledStatus::OKAY, $row[ 'enabled_status' ] ?? null );
		// Unprotected forms, cooldown and third-party forms: one explanation each.
		$this->assertCount( 3, $row[ 'explanations' ] ?? [] );
		// The cooldown is only said, even beside an Important reason.
		$this->assertSame(
			[ 'warning', 'info', 'warning' ],
			\array_map( fn( string $text ) :string => ComponentBase::explanationSeverity( $text, $row[ 'enabled_status' ] ), $row[ 'explanations' ] )
		);
	}

	/**
	 * With the login form unprotected the topic is Critical, and that reason is too. A third-party form left
	 * unprotected beside it stays Important.
	 */
	public function test_login_protection_keeps_each_reason_at_its_own_level() :void {
		$this->capsGranted = [ 'canThirdPartyScanUsers' ];
		$this->installController(
			[ 'bot_protection_locations' => [ 'register' ], 'login_limit_interval' => 5 ],
			[ 'forms_users' => $this->formsUsersStub( [ 'third_party_form' => FakeThirdPartyLoginForm::class ] ) ]
		);

		$row = $this->firstConfigureRow( new LoginProtectionForms() );

		$this->assertSame( EnumEnabledStatus::BAD, $row[ 'enabled_status' ] );
		$this->assertSame(
			[ 'critical', 'warning' ],
			\array_map( fn( string $text ) :string => ComponentBase::explanationSeverity( $text, $row[ 'enabled_status' ] ), $row[ 'explanations' ] )
		);
	}

	/**
	 * Third-party login forms are protected only on a plan that includes them; without it they aren't raised.
	 */
	public function test_login_protection_says_nothing_of_third_party_forms_the_plan_cannot_protect() :void {
		$this->installController(
			[
				'bot_protection_locations' => [ 'login', 'register', 'password' ],
				'login_limit_interval'     => 5,
			],
			[
				'forms_users' => $this->formsUsersStub( [ 'third_party_form' => FakeThirdPartyLoginForm::class ] ),
			]
		);

		$row = $this->firstConfigureRow( new LoginProtectionForms() );

		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] );
		$this->assertSame( [], $row[ 'explanations' ] );
	}

	public function test_two_factor_general_row_uses_configure_status_path() :void {
		$this->installController( [
			'allow_backupcodes' => 'Y',
		] );

		$row = $this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_general' );

		// No method at all is Important, not Critical.
		$this->assertSame( EnumEnabledStatus::OKAY, $row[ 'enabled_status' ] ?? null );
		$this->assertCount( 1, $row[ 'explanations' ] ?? [] );
	}

	/**
	 * Configure rates the two-factor topic from its method rows, not the general row, so having no method at all
	 * is raised by the authenticator and passkey row. One working method anywhere, email included, isn't raised.
	 */
	public function test_two_factor_methods_row_raises_having_no_method_at_all() :void {
		$this->installController();
		$row = $this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_otp_passkeys' );
		$this->assertSame( EnumEnabledStatus::OKAY, $row[ 'enabled_status' ] );
		$this->assertSame(
			$this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_general' )[ 'explanations' ][ 0 ],
			$row[ 'explanations' ][ 0 ]
		);
		// With nothing working, setting up email is one way to fix it, so it's raised with the rest.
		$this->assertSame( EnumEnabledStatus::OKAY, $this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_email' )[ 'enabled_status' ] );
		// The other way is an authenticator app. Yubikey and passkeys switched off aren't put forward.
		$fixedBy = \array_map(
			static fn( string $explanation ) :string => TwoFactorAuth::explanationFixLookup()[ \trim( $explanation ) ] ?? '',
			$row[ 'explanations' ]
		);
		$this->assertContains( 'enable_google_authenticator', $fixedBy );
		$this->assertNotContains( 'enable_yubikey', $fixedBy );
		$this->assertNotContains( 'enable_passkeys', $fixedBy );
	}

	/**
	 * Switching on Yubikey or passkeys is a method chosen, even before it's complete, so having none isn't raised.
	 */
	public function test_two_factor_is_not_raised_once_yubikey_or_passkeys_are_switched_on() :void {
		foreach ( [ 'enable_yubikey', 'enable_passkeys' ] as $switch ) {
			$this->installController( [ $switch => 'Y' ] );
			foreach ( [ 'two_factor_general', 'two_factor_email', 'two_factor_otp_passkeys' ] as $rowKey ) {
				$this->assertNotSame(
					EnumEnabledStatus::OKAY,
					$this->findConfigureRowByKey( new TwoFactorAuth(), $rowKey )[ 'enabled_status' ] ?? null,
					$switch.': '.$rowKey
				);
			}
		}
	}

	public function test_two_factor_email_row_requires_end_to_end_usability() :void {
		$this->installController( [
			'enable_email_authentication' => 'Y',
			'email_can_send_verified_at'  => 12345,
			'email_any_user_set'          => 'Y',
		] );

		$emailRow = $this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_email' );
		$generalRow = $this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_general' );
		$otpRow = $this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_otp_passkeys' );

		// Email works, so neither one method nor the apps and passkeys being off is raised.
		$this->assertSame( EnumEnabledStatus::GOOD, $emailRow[ 'enabled_status' ] ?? null );
		$this->assertSame( EnumEnabledStatus::GOOD, $generalRow[ 'enabled_status' ] ?? null );
		$this->assertSame( EnumEnabledStatus::OFF, $otpRow[ 'enabled_status' ] ?? null );
	}

	public function test_two_factor_email_row_is_off_while_email_delivery_is_unverified() :void {
		$this->installController( [
			'enable_email_authentication' => 'Y',
			'email_can_send_verified_at'  => 0,
			'email_any_user_set'          => 'Y',
			'enable_google_authenticator' => 'Y',
		] );

		$row = $this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_email' );

		// Another method works, so email not being in effect isn't raised.
		$this->assertSame( EnumEnabledStatus::OFF, $row[ 'enabled_status' ] ?? null );
		$this->assertCount( 1, $row[ 'explanations' ] ?? [] );
	}

	public function test_two_factor_rows_do_not_count_a_method_that_login_no_longer_offers() :void {
		$this->installController( [
			'enable_email_authentication' => 'Y',
			'email_can_send_verified_at'  => 12345,
			'email_any_user_set'          => 'Y',
			'enable_google_authenticator' => 'Y',
		], [
			'mfa' => new class {
				public function collateMfaProviderClasses() :array {
					return [ GoogleAuth::class ];
				}

				public function isProviderOffered( string $provider ) :bool {
					return $provider === GoogleAuth::class;
				}
			},
		] );

		$emailRow = $this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_email' );
		$generalRow = $this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_general' );

		// Email is on and delivery is verified, but login doesn't offer it, so it isn't in effect and only one
		// method is usable. One is enough not to raise.
		$this->assertSame( EnumEnabledStatus::OFF, $emailRow[ 'enabled_status' ] ?? null );
		$this->assertCount( 1, $emailRow[ 'explanations' ] ?? [] );
		$this->assertSame( EnumEnabledStatus::GOOD, $generalRow[ 'enabled_status' ] ?? null );
	}

	public function test_two_factor_otp_row_says_when_a_method_is_taken_out_even_while_another_works() :void {
		// Yubikey is switched on but incomplete, and taken out as well: being taken out is what's said, as in the
		// admin two-factor drawer.
		$this->installController( [
			'enable_google_authenticator' => 'Y',
			'enable_yubikey'              => 'Y',
		], [
			'mfa' => new class {
				public function collateMfaProviderClasses() :array {
					return [ GoogleAuth::class ];
				}

				public function isProviderOffered( string $provider ) :bool {
					return $provider === GoogleAuth::class;
				}
			},
		] );

		$row = $this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_otp_passkeys' );

		// Said, not raised: the authenticator app still works.
		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] ?? null );
		$this->assertCount( 1, $row[ 'explanations' ] ?? [] );
	}

	public function test_two_factor_otp_and_passkeys_row_is_good_when_an_otp_provider_is_usable() :void {
		$this->installController( [
			'enable_google_authenticator' => 'Y',
		] );

		$row = $this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_otp_passkeys' );

		$this->assertSame( EnumEnabledStatus::GOOD, $row[ 'enabled_status' ] ?? null );
		$this->assertSame( [], $row[ 'explanations' ] ?? [] );
	}

	public function test_login_guard_configure_rows_expose_stable_contract_scopes() :void {
		$this->installController( [
			'bot_protection_locations'    => [ 'login', 'register', 'password' ],
			'login_limit_interval'        => 30,
			'rename_wplogin_path'         => 'shield-login',
			'allow_backupcodes'           => 'Y',
			'enable_email_authentication' => 'Y',
			'email_can_send_verified_at'  => 12345,
			'email_any_user_set'          => 'Y',
			'enable_google_authenticator' => 'Y',
			'enable_passkeys'             => 'N',
		] );

		$this->assertConfigureRowContract(
			$this->findConfigureRowByKey( new LoginProtectionForms(), 'login_protection_forms' ),
			'login_protection_forms',
			EnumEnabledStatus::GOOD,
			[ 'login_protection_forms' ],
			[ 'bot_protection_locations', 'login_limit_interval' ]
		);
		$this->assertConfigureRowContract(
			$this->findConfigureRowByKey( new LoginHide(), 'login_hide' ),
			'login_hide',
			EnumEnabledStatus::NEUTRAL,
			[ 'login_hide' ],
			[ 'rename_wplogin_path', 'rename_wplogin_redirect' ]
		);
		$this->assertConfigureRowContract(
			$this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_general' ),
			'two_factor_general',
			EnumEnabledStatus::GOOD,
			[ 'two_factor_auth' ],
			[ 'mfa_verify_page', 'allow_backupcodes' ]
		);
		$this->assertConfigureRowContract(
			$this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_email' ),
			'two_factor_email',
			EnumEnabledStatus::GOOD,
			[ 'two_factor_auth' ],
			[ 'enable_email_authentication', 'email_can_send_verified_at', 'two_factor_auth_user_roles' ]
		);
		$this->assertConfigureRowContract(
			$this->findConfigureRowByKey( new TwoFactorAuth(), 'two_factor_otp_passkeys' ),
			'two_factor_otp_passkeys',
			EnumEnabledStatus::GOOD,
			[ 'two_factor_auth' ],
			[ 'enable_google_authenticator', 'enable_passkeys' ]
		);
	}

	public function test_users_configure_rows_expose_stable_contract_scopes() :void {
		$this->installController(
			[
				'enable_password_policies' => 'Y',
				'pass_prevent_pwned'       => 'Y',
				'pass_min_strength'        => 3,
				'manual_suspend'           => 'Y',
				'auto_password'            => 'Y',
				'auto_idle_days'           => 14,
			],
			[
				'opts_lookup'  => $this->buildOptsLookupStub( [
					'isPassPoliciesEnabled' => true,
					'getEmailValidateChecks' => [ 'syntax' ],
					'getPassExpireTimeout'  => 90,
				] ),
				'user_suspend' => new class {
					public function isSuspendManualEnabled() :bool {
						return true;
					}

					public function isSuspendAutoIdleEnabled() :bool {
						return true;
					}

					public function isSuspendAutoPasswordEnabled() :bool {
						return true;
					}
				},
			]
		);

		$this->assertConfigureRowContract(
			$this->findConfigureRowByKey( new PasswordPolicies(), 'password_policies' ),
			'password_policies',
			EnumEnabledStatus::GOOD,
			[ 'password_policies' ],
			[ 'enable_password_policies' ]
		);
		$this->assertConfigureRowContract(
			$this->findConfigureRowByKey( new PwnedPasswords(), 'pwned_passwords' ),
			'pwned_passwords',
			EnumEnabledStatus::GOOD,
			[ 'pwned_passwords' ],
			[ 'enable_password_policies', 'pass_prevent_pwned' ]
		);
		$this->assertConfigureRowContract(
			$this->findConfigureRowByKey( new PasswordStrength(), 'password_strength' ),
			'password_strength',
			EnumEnabledStatus::GOOD,
			[ 'password_strength' ],
			[ 'enable_password_policies', 'pass_min_strength' ]
		);
		$this->assertConfigureRowContract(
			$this->findConfigureRowByKey( new InactiveUsers(), 'inactive_users' ),
			'inactive_users',
			EnumEnabledStatus::GOOD,
			[ 'inactive_users' ],
			[ 'manual_suspend', 'auto_password', 'auto_idle_days' ]
		);
		$this->assertConfigureRowContract(
			$this->findConfigureRowByKey( new SpamUserRegisterBlock(), 'spam_user_register_block' ),
			'spam_user_register_block',
			EnumEnabledStatus::GOOD,
			[ 'spam_user_register_block' ],
			[ 'reg_email_validate', 'email_checks' ]
		);
	}

	public function test_inactive_users_row_is_off_when_only_manual_suspension_is_available() :void {
		$this->installController(
			[],
			[
				'user_suspend' => new class {
					public function isSuspendManualEnabled() :bool {
						return true;
					}

					public function isSuspendAutoIdleEnabled() :bool {
						return false;
					}

					public function isSuspendAutoPasswordEnabled() :bool {
						return false;
					}
				},
			]
		);

		$row = $this->firstConfigureRow( new InactiveUsers() );

		$this->assertSame( EnumEnabledStatus::OFF, $row[ 'enabled_status' ] ?? null );
		$this->assertCount( 1, $row[ 'explanations' ] ?? [] );
	}

	public function test_inactive_users_row_explains_ineffective_password_expiry_suspension() :void {
		$this->installController(
			[
				'auto_password' => 'Y',
			],
			[
				'opts_lookup' => $this->buildOptsLookupStub( [
					'isPassPoliciesEnabled' => false,
					'getPassExpireTimeout'  => 0,
				] ),
				'user_suspend' => new class {
					public function isSuspendManualEnabled() :bool {
						return false;
					}

					public function isSuspendAutoIdleEnabled() :bool {
						return false;
					}

					public function isSuspendAutoPasswordEnabled() :bool {
						return false;
					}
				},
			]
		);

		$row = $this->firstConfigureRow( new InactiveUsers() );

		$this->assertSame( EnumEnabledStatus::OFF, $row[ 'enabled_status' ] ?? null );
		$this->assertCount( 2, $row[ 'explanations' ] ?? [] );
		$this->assertSame(
			[ 'auto_idle_days', 'auto_password' ],
			\array_map( fn( string $text ) :string => $this->fixedBy( $text ), $row[ 'explanations' ] )
		);
	}

	/**
	 * The setting an explanation is shown on in a Configure panel, or '' when it is shown at the panel's top.
	 */
	private function fixedBy( string $explanation ) :string {
		return ComponentBase::explanationFixLookup()[ \trim( $explanation ) ] ?? '';
	}

	/**
	 * @return array<string,mixed>
	 */
	private function firstConfigureRow( ComponentBase $component ) :array {
		$rows = $component->configureRows();
		$this->assertNotEmpty( $rows );
		return $rows[ 0 ];
	}

	/**
	 * @return array<string,mixed>
	 */
	private function findConfigureRowByKey( ComponentBase $component, string $rowKey ) :array {
		foreach ( $component->configureRows() as $row ) {
			if ( ( $row[ 'key' ] ?? '' ) === $rowKey ) {
				return $row;
			}
		}

		$this->fail( 'Failed to locate configure row: '.$rowKey );
	}

	private function assertConfigureRowContract(
		array $row,
		string $key,
		string $enabledStatus,
		array $zoneComponentSlugs,
		array $optionKeys
	) :void {
		$this->assertSame( $key, $row[ 'key' ] ?? null );
		$this->assertSame( $enabledStatus, $row[ 'enabled_status' ] ?? null );
		$this->assertSame( $zoneComponentSlugs, $row[ 'config_scope' ][ 'zone_component_slugs' ] ?? null );
		foreach ( $optionKeys as $optionKey ) {
			$this->assertContains( $optionKey, $row[ 'config_scope' ][ 'option_keys' ] ?? [] );
		}
	}

	private function installController(
		array $optValues = [],
		array $componentOverrides = [],
		?array $configOptions = null,
		bool $cacheDirExists = true
	) :void {
		/** @var Controller $controller */
		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		$controller->labels = new class {
			public string $Name = 'Shield';

			public function getBrandName( string $brand ) :string {
				return $brand === 'silentcaptcha' ? 'silentCAPTCHA' : $brand;
			}
		};
		$controller->svgs = new class {
			public function iconClass( string $icon ) :string {
				return 'bi bi-'.$icon;
			}
		};
		$controller->caps = new class( $this->capsGranted ) {
			private array $granted;

			public function __construct( array $granted ) {
				$this->granted = $granted;
			}

			public function __call( string $name, array $arguments ) :bool {
				return \in_array( $name, $this->granted, true );
			}
		};
		$controller->cfg = (object)[
			'configuration' => (object)[
				'options'  => $configOptions ?? $this->minimalConfigOptions(),
				'sections' => [],
			],
		];
		$controller->opts = new class( $optValues, $this->optionsOutsidePlan ) {
			private array $values;

			private array $outsidePlan;

			public function __construct( array $values, array $outsidePlan ) {
				$this->values = $values;
				$this->outsidePlan = $outsidePlan;
			}

			public function optGet( string $key ) {
				return $this->values[ $key ] ?? null;
			}

			public function optIs( string $key, $value ) :bool {
				return $this->optGet( $key ) == $value;
			}

			public function optHasAccess( string $key ) :bool {
				return !\in_array( $key, $this->outsidePlan, true );
			}

			public function optValueHasAccess( string $key, string $valueKey ) :bool {
				return $this->optHasAccess( $key ) && !\in_array( $key.':'.$valueKey, $this->outsidePlan, true );
			}
		};
		$controller->comps = (object)\array_merge(
			[
				'scans'       => $this->buildScansComponent(),
				'file_locker' => new class {
					public function getFilesToLock() :array {
						return [];
					}

					public function lastCipherCheckFoundNone() :bool {
						return false;
					}
				},
				'altcha'      => new class {
					public function complexityLevel() :string {
						return 'high';
					}
				},
				'bot_signals' => new class {
					public function getAllowableExt404s() :array {
						return [ 'jpg' ];
					}

					public function getAllowableScripts() :array {
						return [ 'index.php' ];
					}
				},
				'forms_users' => $this->formsUsersStub(),
				'forms_spam'  => new class {
					public function getInstalled() :array {
						return [];
					}
				},
				'opts_lookup' => $this->buildOptsLookupStub(),
				'user_suspend' => new class {
					public function isSuspendManualEnabled() :bool {
						return false;
					}

					public function isSuspendAutoIdleEnabled() :bool {
						return true;
					}

					public function isSuspendAutoPasswordEnabled() :bool {
						return false;
					}
				},
				'sec_admin' => new class {
					public function isEnabledSecAdmin() :bool {
						return true;
					}
				},
				'mfa' => new class {
					public function collateMfaProviderClasses() :array {
						return [ Email::class, GoogleAuth::class, Yubikey::class, BackupCodes::class, Passkey::class ];
					}

					public function isProviderOffered( string $provider ) :bool {
						return \in_array( $provider, $this->collateMfaProviderClasses(), true );
					}
				},
				'zones' => new SecurityZonesCon(),
				'license' => new class {
					public function hasValidWorkingLicense() :bool {
						return false;
					}
				},
				'shieldnet' => new class {
					public function canHandshake() :bool {
						return true;
					}
				},
			],
			$componentOverrides
		);
		$controller->cache_dir_handler = new class( $cacheDirExists ) {
			private bool $exists;

			public function __construct( bool $exists ) {
				$this->exists = $exists;
			}

			public function exists() :bool {
				return $this->exists;
			}
		};

		PluginControllerInstaller::install( $controller );
	}

	private function buildOptsLookupStub( array $overrides = [] ) :object {
		return new class( $overrides ) {
			private array $overrides;

			public function __construct( array $overrides ) {
				$this->overrides = $overrides;
			}

			public function isPassPoliciesEnabled() :bool {
				return $this->overrides[ 'isPassPoliciesEnabled' ] ?? true;
			}

			public function isPluginEnabled() :bool {
				return $this->overrides[ 'isPluginEnabled' ] ?? true;
			}

			public function enabledTrafficLimiter() :bool {
				return $this->overrides[ 'enabledTrafficLimiter' ] ?? true;
			}

			public function enabledCrowdSecAutoBlock() :bool {
				return $this->overrides[ 'enabledCrowdSecAutoBlock' ] ?? true;
			}

			public function getEmailValidateChecks() :array {
				return $this->overrides[ 'getEmailValidateChecks' ] ?? [ 'mx' ];
			}

			public function enabledSilentCaptchaCommentSpam() :bool {
				return $this->overrides[ 'enabledSilentCaptchaCommentSpam' ] ?? true;
			}

			public function enabledSilentCaptcha() :bool {
				return $this->overrides[ 'enabledSilentCaptcha' ] ?? true;
			}

			public function enabledIpAutoBlock() :bool {
				return $this->overrides[ 'enabledIpAutoBlock' ] ?? true;
			}

			public function enabledHumanCommentSpam() :bool {
				return $this->overrides[ 'enabledHumanCommentSpam' ] ?? true;
			}

			public function getCommenterTrustedMinimum() :int {
				return $this->overrides[ 'getCommenterTrustedMinimum' ] ?? 2;
			}

			public function getLoginGuardEmailAuth2FaRoles() :array {
				return $this->overrides[ 'getLoginGuardEmailAuth2FaRoles' ] ?? [];
			}

			public function getPassExpireTimeout() :int {
				return $this->overrides[ 'getPassExpireTimeout' ] ?? 0;
			}

			public function getSessionIdleInterval() :int {
				return $this->overrides[ 'getSessionIdleInterval' ] ?? 0;
			}
		};
	}

	/**
	 * @param list<string> $missingFileKeys supported files that don't exist on the site
	 */
	private function fileLockerForEnvironment( bool $isWindows = true, array $missingFileKeys = [] ) :FileLocker {
		return new FileLocker( $this->fileLockApplicability( $isWindows, $missingFileKeys ) );
	}

	/**
	 * @param array<string,string> $installed third-party providers installed
	 * @param list<string>         $selected  providers ticked in User Forms Bot Detection
	 */
	private function formsUsersStub( array $installed = [], array $selected = [ 'wordpress' ] ) :object {
		return new class( $installed, $selected ) {

			private array $installed;

			private array $selected;

			public function __construct( array $installed, array $selected ) {
				$this->installed = $installed;
				$this->selected = $selected;
			}

			public function getInstalled() :array {
				return $this->installed;
			}

			public function getSelectedProviders() :array {
				return $this->selected;
			}
		};
	}

	/**
	 * @param list<string> $missingFileKeys
	 */
	private function fileLockApplicability( bool $isWindows, array $missingFileKeys = [] ) :FileLockKeyApplicability {
		return new FileLockKeyApplicability(
			$isWindows,
			\array_values( \array_diff( BuildFileFromFileKey::SUPPORTED_FILE_KEYS, $missingFileKeys ) )
		);
	}

	private function minimalConfigOptions() :array {
		$options = [];
		foreach ( [
			'clean_wp_rubbish' => [ 'module_firewall', 'section_wordpress_obscurity_options' ],
			'bot_protection_locations' => [ 'login_protection_forms', '' ],
			'login_limit_interval' => [ 'login_protection_forms', '' ],
			'rename_wplogin_path' => [ 'login_hide,module_login', '' ],
			'rename_wplogin_redirect' => [ 'login_hide,module_login', '' ],
			'mfa_verify_page' => [ 'two_factor_auth,module_login', 'section_twofactor_auth' ],
			'allow_backupcodes' => [ 'two_factor_auth,module_login', 'section_twofactor_auth' ],
			'enable_email_authentication' => [ 'two_factor_auth,module_login', 'section_2fa_email' ],
			'email_can_send_verified_at' => [ 'two_factor_auth,module_login', 'section_2fa_email' ],
			'two_factor_auth_user_roles' => [ 'two_factor_auth,module_login', 'section_2fa_email' ],
			'enable_google_authenticator' => [ 'two_factor_auth,module_login', 'section_2fa_otp' ],
			'enable_passkeys' => [ 'two_factor_auth,module_login', 'section_2fa_passkeys' ],
			'enable_password_policies' => [ 'password_policies,password_strength,pwned_passwords,module_users', 'section_passwords' ],
			'pass_prevent_pwned' => [ 'pwned_passwords,module_users', 'section_passwords' ],
			'pass_min_strength' => [ 'password_strength,module_users', 'section_passwords' ],
			'pass_expire' => [ 'password_policies,module_users', 'section_passwords' ],
			'pass_force_existing' => [ 'password_policies,module_users', 'section_passwords' ],
			'manual_suspend' => [ 'inactive_users,module_users', 'section_suspend' ],
			'auto_password' => [ 'inactive_users,module_users', 'section_suspend' ],
			'auto_idle_days' => [ 'inactive_users,module_users', 'section_suspend' ],
			'reg_email_validate' => [ 'spam_user_register_block,module_users', 'section_user_reg' ],
			'email_checks' => [ 'spam_user_register_block,module_users', 'section_user_reg' ],
		] as $key => [ $slug, $section ] ) {
			$options[ $key ] = [
				'section'         => $section,
				'zone_comp_slugs' => \explode( ',', $slug ),
			];
		}
		return $options;
	}

	private function buildScansComponent( array $overrides = [] ) :object {
		$settings = \array_merge(
			[
				'afsEnabled'             => false,
				'fileScanAreas'          => [],
				'malwareEnabled'         => false,
				'wpCoreEnabled'          => false,
				'pluginsEnabled'         => false,
				'themesEnabled'          => false,
				'wpContentEnabled'       => false,
				'wpRootEnabled'          => false,
				'repairWp'               => false,
				'repairPlugin'           => false,
				'repairTheme'            => false,
				'wpvEnabled'             => false,
				'wpvAutoupdatesEnabled'  => false,
				'apcEnabled'             => false,
			],
			$overrides
		);

		return new class( $settings ) {
			private array $settings;

			public function __construct( array $settings ) {
				$this->settings = $settings;
			}

			public function AFS() :object {
				return new class( $this->settings ) {
					private array $settings;

					public function __construct( array $settings ) {
						$this->settings = $settings;
					}

					public function isEnabled() :bool {
						return $this->settings[ 'afsEnabled' ];
					}

					public function getFileScanAreas() :array {
						return $this->settings[ 'fileScanAreas' ];
					}

					public function isEnabledMalwareScanPHP() :bool {
						return $this->settings[ 'malwareEnabled' ];
					}

					public function isScanEnabledWpCore() :bool {
						return $this->settings[ 'wpCoreEnabled' ];
					}

					public function isScanEnabledPlugins() :bool {
						return $this->settings[ 'pluginsEnabled' ];
					}

					public function isScanEnabledThemes() :bool {
						return $this->settings[ 'themesEnabled' ];
					}

					public function isScanEnabledWpContent() :bool {
						return $this->settings[ 'wpContentEnabled' ];
					}

					public function isScanEnabledWpRoot() :bool {
						return $this->settings[ 'wpRootEnabled' ];
					}

					public function isRepairFileWP() :bool {
						return $this->settings[ 'repairWp' ];
					}

					public function isRepairFilePlugin() :bool {
						return $this->settings[ 'repairPlugin' ];
					}

					public function isRepairFileTheme() :bool {
						return $this->settings[ 'repairTheme' ];
					}
				};
			}

			public function WPV() :object {
				return new class( $this->settings ) {
					private array $settings;

					public function __construct( array $settings ) {
						$this->settings = $settings;
					}

					public function isEnabled() :bool {
						return $this->settings[ 'wpvEnabled' ];
					}

					public function isAutoupdatesEnabled() :bool {
						return $this->settings[ 'wpvAutoupdatesEnabled' ];
					}
				};
			}

			public function APC() :object {
				return new class( $this->settings ) {
					private array $settings;

					public function __construct( array $settings ) {
						$this->settings = $settings;
					}

					public function isEnabled() :bool {
						return $this->settings[ 'apcEnabled' ];
					}
				};
			}
		};
	}
}

class FakeThirdPartyLoginForm {

	public function isEnabled() :bool {
		return false;
	}

	public function getHandlerName() :string {
		return 'Third-party Login Form';
	}
}

class FakeSpamForm {

	public function isEnabled() :bool {
		return false;
	}

	public function getHandlerName() :string {
		return 'Fake Spam Form';
	}
}
