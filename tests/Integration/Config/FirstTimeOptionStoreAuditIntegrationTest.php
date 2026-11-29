<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Config;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Controller;
use FernleafSystems\Wordpress\Plugin\Shield\Profiles\Levels;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\RuntimeTestState;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * Storing an option's default for the first time isn't a setting change and mustn't reach the activity log.
 * A first-time store of any other value is a real change and must.
 */
class FirstTimeOptionStoreAuditIntegrationTest extends ShieldIntegrationTestCase {

	public function test_a_fresh_site_storing_its_defaults_logs_no_option_changes() :void {
		$con = $this->startAsFreshSite();

		foreach ( \array_keys( $con->cfg->configuration->options ) as $opt ) {
			$con->opts->optGet( $opt );
		}
		$con->opts->store();

		$this->assertSame( [], $this->changedOptionKeys() );
	}

	public function test_an_option_first_stored_with_a_value_other_than_its_default_is_logged() :void {
		$con = $this->startAsFreshSite();

		$con->opts
			->optSet( 'admin_access_timeout', (int)$con->opts->optDefault( 'admin_access_timeout' ) + 1 )
			->store();

		$this->assertSame( [ 'admin_access_timeout' ], $this->changedOptionKeys() );
	}

	public function test_applying_a_protection_level_on_a_fresh_site_logs_every_setting_it_changes() :void {
		$con = $this->startAsFreshSite();

		$con->comps->security_profiles->applyLevel( Levels::STRONG );
		$con->opts->store();
		$logged = $this->changedOptionKeys();

		$notDefault = [];
		foreach ( $con->cfg->configuration->options as $opt => $def ) {
			if ( $def[ 'section' ] !== 'section_hidden' && !$con->opts->optIs( $opt, $def[ 'default' ] ) ) {
				$notDefault[] = $opt;
			}
		}
		$this->assertNotEmpty( $notDefault );
		$this->assertEqualsCanonicalizing( $notDefault, $logged );
	}

	/**
	 * Remove every stored option, as on a site where Shield has just been installed. The test's database
	 * transaction restores them, and the next test reloads them.
	 */
	private function startAsFreshSite() :Controller {
		$con = $this->requireController();
		$con->opts->delete();
		RuntimeTestState::resetOptionsRuntimeCache();
		$this->captureShieldEvents();
		return $con;
	}

	/**
	 * @return string[]
	 */
	private function changedOptionKeys() :array {
		return \array_map(
			fn( array $event ) => $event[ 'meta' ][ 'audit_params' ][ 'key' ] ?? '',
			$this->getCapturedEventsByKey( 'plugin_option_changed' )
		);
	}
}
