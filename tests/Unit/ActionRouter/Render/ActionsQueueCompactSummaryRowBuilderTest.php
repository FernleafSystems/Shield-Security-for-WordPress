<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ActionsQueueCompactSummaryRowBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class ActionsQueueCompactSummaryRowBuilderTest extends BaseUnitTest {

	/**
	 * A vulnerable or abandoned plugin's row in the queue leaves out the link to the plugin itself, which its group's
	 * heading already gives, and keeps the others: where it's updated, and its vulnerability lookup.
	 */
	public function test_asset_row_leaves_out_the_link_to_the_asset_itself() :void {
		$row = ( new ActionsQueueCompactSummaryRowBuilder() )->buildForAsset( [
			'key'         => 'vulnerability-plugin-example',
			'asset_key'   => 'example/example.php',
			'asset_type'  => 'plugin',
			'label'       => 'Example Plugin',
			'description' => '1 known vulnerability',
			'count'       => 1,
			'severity'    => 'critical',
			'actions'     => [
				[ 'href' => '/asset', 'label' => 'asset-link', 'type' => 'navigate', 'is_asset_link' => true ],
				[ 'href' => '/updates', 'label' => 'updates-link', 'type' => 'update' ],
				[
					'href'       => '/lookup',
					'label'      => 'lookup-link',
					'type'       => 'navigate',
					'icon'       => 'bi bi-box-arrow-up-right',
					'attributes' => [ 'target' => '_blank' ],
				],
			],
		] );

		$this->assertSame( [ '/updates', '/lookup' ], \array_column( $row[ 'actions' ], 'href' ) );
		$this->assertSame( '_blank', $row[ 'actions' ][ 1 ][ 'target' ] );
	}
}
