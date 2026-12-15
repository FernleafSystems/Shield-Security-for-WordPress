<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Modules\HackGuard\Scan;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\BuildOptionsForDisplay;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\FileScanAreas;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Component\FileScanning;

/**
 * File scan areas are a setting on every plan: WordPress core files can be chosen on Free, and the other
 * areas need Pro.
 */
class FileScanAreasPlanIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionsSnapshot = [];

	public function set_up() {
		parent::set_up();
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [ 'file_scan_areas', 'enable_core_file_integrity_scan' ] );
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->optionsSnapshot );
		$this->disablePremiumCapabilities();
		parent::tear_down();
	}

	public function test_free_plan_can_choose_wordpress_core_files_only() :void {
		$this->disablePremiumCapabilities();
		$this->requireController()->opts->optSet( 'file_scan_areas', [ 'wp' ] )->store();

		$option = $this->displayedAreas();
		$this->assertFalse( $option[ 'disabled' ] );
		$this->assertTrue( $option[ 'value_options' ][ 'wp' ][ 'is_available' ] );
		$this->assertSame( '', $option[ 'value_options' ][ 'wp' ][ 'unavailable_title' ] );
		foreach ( [ 'malware_php', 'plugins', 'themes', 'wpcontent', 'wproot' ] as $proArea ) {
			$this->assertFalse( $option[ 'value_options' ][ $proArea ][ 'is_available' ], $proArea );
			// A choice the plan doesn't include says so when hovered.
			$this->assertNotSame( '', $option[ 'value_options' ][ $proArea ][ 'unavailable_title' ], $proArea );
		}
		$this->assertSame( [ 'wp' ], \array_values( $option[ 'value' ] ) );
	}

	public function test_free_plan_scans_only_the_areas_it_includes() :void {
		$this->disablePremiumCapabilities();
		$this->requireController()->opts->optSet( 'file_scan_areas', [ 'wp', 'plugins', 'wproot' ] )->store();

		$this->assertSame( [ 'wp' ], $this->requireController()->comps->scans->AFS()->getFileScanAreas() );
	}

	public function test_pro_plan_can_choose_every_area() :void {
		$this->enablePremiumCapabilities( [ 'scan_malware_local', 'scan_pluginsthemes_local', 'scan_files_everywhere' ] );
		$this->requireController()->opts->optSet( 'file_scan_areas', [ 'wp', 'plugins', 'wproot' ] )->store();

		$option = $this->displayedAreas();
		$groups = \array_column( $option[ 'scan_groups' ], 'areas' );
		$this->assertSame( [ [ 'wp', 'plugins', 'themes' ], [ 'malware_php' ], [ 'wpcontent', 'wproot' ] ], $groups );
		$this->assertEqualsCanonicalizing( \array_keys( $option[ 'value_options' ] ), \array_merge( ...$groups ) );
		foreach ( $option[ 'value_options' ] as $area => $choice ) {
			$this->assertTrue( $choice[ 'is_available' ], $area );
		}
		$this->assertSame( [ 'wp', 'plugins', 'wproot' ], $this->requireController()->comps->scans->AFS()->getFileScanAreas() );
	}

	public function test_free_plan_only_recommends_core_when_no_scans_are_selected() :void {
		$this->disablePremiumCapabilities();
		$this->requireController()->opts->optSet( 'enable_core_file_integrity_scan', 'Y' )->optSet( 'file_scan_areas', [] )->store();

		$this->assertRecommendedAreas( [ 'wp' ] );
	}

	public function test_only_missing_primary_scans_in_the_plan_are_recommended() :void {
		$this->enablePremiumCapabilities( [ 'scan_malware_local', 'scan_files_everywhere' ] );
		$opts = $this->requireController()->opts;
		$opts->optSet( 'enable_core_file_integrity_scan', 'Y' )->optSet( 'file_scan_areas', [ 'wp' ] )->store();

		$scanning = new FileScanning();
		$this->assertRecommendedAreas( [ 'malware_php' ] );
		$recommendation = $scanning->attentionGuidance()[ 'action' ];
		$this->assertContains( $recommendation, $scanning->explanation() );
		$opts->optSet( 'file_scan_areas', [ 'wp', 'malware_php' ] )->store();
		$this->assertNotContains( $recommendation, $scanning->explanation() );
		$this->assertSame( '', $scanning->attentionGuidance()[ 'action' ] );
	}

	public function test_discovery_alone_does_not_replace_primary_scans() :void {
		$this->enablePremiumCapabilities( [ 'scan_pluginsthemes_local', 'scan_files_everywhere' ] );
		$this->requireController()->opts->optSet( 'enable_core_file_integrity_scan', 'Y' )->optSet( 'file_scan_areas', [ 'wpcontent' ] )->store();
		$this->assertRecommendedAreas( [ 'wp', 'plugins', 'themes' ] );
	}

	/** @param list<string> $expected */
	private function assertRecommendedAreas( array $expected ) :void {
		$action = ( new FileScanning() )->attentionGuidance()[ 'action' ];
		$labels = FileScanAreas::labels();
		$expectedLabels = \array_map( static fn( string $area ) :string => $labels[ $area ], $expected );
		$this->assertStringContainsString( wp_sprintf( '%l', $expectedLabels ), $action );
		foreach ( \array_diff( $labels, $expectedLabels ) as $excluded ) {
			$this->assertStringNotContainsString( $excluded, $action );
		}
	}

	private function displayedAreas() :array {
		foreach ( ( new BuildOptionsForDisplay( [ 'file_scan_areas' ] ) )->standard() as $section ) {
			foreach ( $section[ 'options' ] as $option ) {
				if ( $option[ 'key' ] === 'file_scan_areas' ) {
					return $option;
				}
			}
		}
		$this->fail( 'File scan areas were not displayed.' );
	}
}
