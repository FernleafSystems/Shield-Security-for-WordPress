<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ScanResultsDisplayOptions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class ScanResultsDisplayOptionsTest extends BaseUnitTest {

	public function test_normalize_returns_all_display_flags() :void {
		$options = ( new ScanResultsDisplayOptions() )->normalize( [
			'include_ignored'  => 'yes',
			'include_repaired' => 1,
			'ignored_only'     => true,
		] );

		$this->assertSame(
			[
				'include_ignored'  => true,
				'include_repaired' => true,
				'include_predicted_clean' => false,
				'include_deleted'  => false,
				'ignored_only'     => true,
			],
			$options
		);
	}

	public function test_normalize_treats_false_like_strings_as_false() :void {
		$options = ( new ScanResultsDisplayOptions() )->normalize( [
			'include_ignored'  => 'false',
			'include_repaired' => '0',
			'include_deleted'  => 'off',
			'ignored_only'     => 'false',
		] );

		$this->assertSame(
			[
				'include_ignored'  => false,
				'include_repaired' => false,
				'include_predicted_clean' => false,
				'include_deleted'  => false,
				'ignored_only'     => false,
			],
			$options
		);
	}

	public function test_queue_tables_loaded_before_an_update_keep_their_explicit_filters() :void {
		$helper = new ScanResultsDisplayOptions();
		$options = [ 'ignored_only' => true ];

		$this->assertSame( $helper->ignoredOnly(), $helper->buildExplicitActionData( $options )[ 'results_display_options' ] );
		$this->assertSame( $helper->ignoredOnly(), $helper->mergeIntoActionData( [], $options )[ 'results_display_options' ] );
	}

	public function test_current_options_from_action_data_defaults_to_active_only() :void {
		$helper = new ScanResultsDisplayOptions();
		$this->assertSame(
			[
				'include_ignored'  => false,
				'include_repaired' => false,
				'include_predicted_clean' => false,
				'include_deleted'  => false,
				'ignored_only'     => false,
			],
			$helper->currentOptionsFromActionData( [
				'display_context' => ScanResultsDisplayOptions::DISPLAY_CONTEXT,
			] )
		);
	}

	public function test_active_and_ignored_keeps_terminal_filters_out_of_liveness_scope() :void {
		$helper = new ScanResultsDisplayOptions();

		$this->assertSame(
			[
				'include_ignored'  => true,
				'include_repaired' => false,
				'include_predicted_clean' => false,
				'include_deleted'  => false,
				'ignored_only'     => false,
			],
			$helper->activeAndIgnored()
		);
	}
}
