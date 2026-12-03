<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules;

if ( !\function_exists( __NAMESPACE__.'\\shield_security_get_plugin' ) ) {
	function shield_security_get_plugin() {
		return \FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginStore::$plugin;
	}
}

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Controller\Config;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\ScansEnable;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\OptsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\License\Lib\Capabilities;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Support\PluginControllerInstaller;

/**
 * "Can this plan use this?" for an option and for each of its choices, and the scans' own question built on it.
 */
class OptsHandlerValueAccessTest extends BaseUnitTest {

	protected function tearDown() :void {
		PluginControllerInstaller::reset();
		parent::tearDown();
	}

	/**
	 * @param list<string> $caps
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'providerChoiceAccess' )]
	public function test_choice_access_follows_its_capability_and_premium_flag(
		string $choice,
		bool $isPremium,
		array $caps,
		bool $expected
	) :void {
		$this->installController( $isPremium, $caps );

		$this->assertSame( $expected, ( new OptsHandler() )->optValueHasAccess( 'areas', $choice ) );
	}

	public static function providerChoiceAccess() :array {
		return [
			'plain choice on free'                    => [ 'plain', false, [], true ],
			'premium choice on free'                  => [ 'premium_only', false, [], false ],
			'premium choice on pro'                   => [ 'premium_only', true, [], true ],
			'capability choice without the cap'       => [ 'with_cap', true, [], false ],
			'capability choice with the cap'          => [ 'with_cap', true, [ 'whitelabel' ], true ],
			'capability choice with the cap on free'  => [ 'with_cap', false, [ 'whitelabel' ], false ],
			'unknown choice'                          => [ 'unknown', true, [ 'whitelabel' ], false ],
		];
	}

	public function test_no_choice_is_available_when_the_option_itself_is_not() :void {
		$this->installController( true, [ 'whitelabel' ] );

		$this->assertFalse( ( new OptsHandler() )->optValueHasAccess( 'capped_option', 'plain' ) );
	}

	/**
	 * @param list<string> $caps
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'providerScansInPlan' )]
	public function test_scans_in_plan_read_the_option_access( bool $isPremium, array $caps, array $expected ) :void {
		$this->installController( $isPremium, $caps );

		$actual = [];
		foreach ( \array_keys( $expected ) as $key ) {
			$actual[ $key ] = ScansEnable::isInPlan( $key );
		}
		$this->assertSame( $expected, $actual );
	}

	public static function providerScansInPlan() :array {
		$keys = [ ScansEnable::FILE_SCANNING, 'wordpress', 'plugins', 'themes', 'malware', 'vulnerabilities', 'abandoned', 'unknown' ];
		return [
			'free'               => [
				false,
				[],
				\array_combine( $keys, [ true, true, false, false, false, false, true, false ] ),
			],
			'pro with every cap' => [
				true,
				[ 'scan_malware_local', 'scan_pluginsthemes_local', 'scan_vulnerabilities' ],
				\array_combine( $keys, [ true, true, true, true, true, true, true, false ] ),
			],
			'pro without malware or vulnerabilities' => [
				true,
				[ 'scan_pluginsthemes_local' ],
				\array_combine( $keys, [ true, true, true, true, false, false, true, false ] ),
			],
			// A capability that includes another gives it too.
			'pro with MalAI and remote scanning only' => [
				true,
				[ 'scan_malware_malai', 'scan_pluginsthemes_remote' ],
				\array_combine( $keys, [ true, true, true, true, true, false, true, false ] ),
			],
		];
	}

	/**
	 * @param list<string> $caps
	 */
	private function installController( bool $isPremium, array $caps ) :void {
		/** @var Controller $controller */
		$controller = ( new \ReflectionClass( Controller::class ) )->newInstanceWithoutConstructor();
		$controller->cfg = (object)[
			'configuration' => (object)[
				'options' => [
					'areas'                           => [
						'value_options' => [
							[ 'value_key' => 'plain' ],
							[ 'value_key' => 'premium_only', 'premium' => true ],
							[ 'value_key' => 'with_cap', 'premium' => true, 'cap' => 'whitelabel' ],
						],
					],
					'capped_option'                   => [
						'cap'           => 'site_blockdown',
						'value_options' => [
							[ 'value_key' => 'plain' ],
						],
					],
					// The scan options, as plugin-spec has them.
					'enable_core_file_integrity_scan' => [],
					'file_scan_areas'                 => [
						'value_options' => [
							[ 'value_key' => 'wp' ],
							[ 'value_key' => 'malware_php', 'premium' => true, 'cap' => 'scan_malware_local' ],
							[ 'value_key' => 'plugins', 'premium' => true, 'cap' => 'scan_pluginsthemes_local' ],
							[ 'value_key' => 'themes', 'premium' => true, 'cap' => 'scan_pluginsthemes_local' ],
						],
					],
					'enabled_scan_apc'                => [],
					'enable_wpvuln_scan'              => [ 'premium' => true, 'cap' => 'scan_vulnerabilities' ],
				],
			],
		];
		$controller->caps = new Capabilities();
		$controller->comps = (object)[
			'license' => new class( $isPremium, $caps ) {
				private bool $isPremium;
				private array $caps;

				public function __construct( bool $isPremium, array $caps ) {
					$this->isPremium = $isPremium;
					$this->caps = $caps;
				}

				public function hasValidWorkingLicense() :bool {
					return $this->isPremium;
				}

				public function getLicense() :object {
					return (object)[
						'capabilities' => $this->caps,
						'lic_version'  => 1,
					];
				}
			},
		];
		$controller->opts = new OptsHandler();
		PluginControllerInstaller::install( $controller );
	}
}
