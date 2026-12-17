<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Rest;

use FernleafSystems\Wordpress\Plugin\Shield\Rest\v1\Process\{
	OptionsBulkGet,
	OptionsSingleSet
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * The options REST API reads and changes every transferable setting. Options import exclusions only protect settings
 * from imports, so they don't hide anything here.
 */
class OptionsProcessIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionsSnapshot = [];

	public function set_up() {
		parent::set_up();
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [ 'xfer_excluded', 'enable_tracking' ] );
		$this->requireController()->opts
			->optSet( 'xfer_excluded', [ 'enable_tracking' ] )
			->optSet( 'enable_tracking', 'N' )
			->store();
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->optionsSnapshot );
		parent::tear_down();
	}

	public function test_bulk_get_lists_options_including_those_excluded_from_imports() :void {
		$options = \array_column( ( new OptionsBulkGetTestDouble() )->processForTest( [] ), 'value', 'key' );

		$this->assertArrayHasKey( 'enable_tracking', $options );
		$this->assertSame( 'N', $options[ 'enable_tracking' ] );
	}

	public function test_single_set_changes_an_option_excluded_from_imports() :void {
		$options = \array_column( ( new OptionsSingleSetTestDouble() )->processForTest( [
			'key'   => 'enable_tracking',
			'value' => 'Y',
		] ), 'value', 'key' );

		$this->assertSame( 'Y', $options[ 'enable_tracking' ] );
		$this->assertSame( 'Y', $this->requireController()->opts->optGet( 'enable_tracking' ) );
	}
}

class OptionsBulkGetTestDouble extends OptionsBulkGet {

	public function processForTest( array $params ) :array {
		$request = new \WP_REST_Request( 'GET', '/shield/v1/options' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$this->setWpRestRequest( $request );
		return $this->process();
	}
}

class OptionsSingleSetTestDouble extends OptionsSingleSet {

	public function processForTest( array $params ) :array {
		$request = new \WP_REST_Request( 'PUT', '/shield/v1/options' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$this->setWpRestRequest( $request );
		return $this->process();
	}
}
