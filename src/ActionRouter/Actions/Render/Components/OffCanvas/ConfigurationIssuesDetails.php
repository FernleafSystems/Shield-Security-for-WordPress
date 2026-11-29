<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ConfigureAttention,
	OperatorChromeContract
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\SecurityAdminRequired;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\MeterAnalysis\Component\ConfigurationIssues;

/**
 * The configuration to-do, opened from its row in the Actions Queue: the Configure topics rated Critical, then those
 * rated Important, each opening the settings that put it right.
 */
class ConfigurationIssuesDetails extends OffCanvasBase {

	use SecurityAdminRequired;

	public const SLUG = 'offcanvas_configuration_issues';

	private ?ConfigureAttention $attention = null;

	protected function buildCanvasTitle() :string {
		return ( new ConfigurationIssues( $this->attention() ) )->title();
	}

	protected function buildCanvasBody() :string {
		$sections = [];
		foreach ( [ 'critical' => __( 'Critical', 'wp-simple-firewall' ), 'warning' => __( 'Important', 'wp-simple-firewall' ) ] as $level => $heading ) {
			$rows = [];
			foreach ( $this->attention()->topics() as $topic ) {
				if ( $topic[ 'status' ] === $level ) {
					$rows[] = [
						'icon_class'  => $topic[ 'icon_class' ],
						'label'       => $topic[ 'label' ],
						'summary'     => $topic[ 'summary' ],
						'drawer_json' => ConfigurationIssueTopic::requestJsonFor( $topic[ 'goal' ], $topic[ 'topic' ] ),
					];
				}
			}
			if ( !empty( $rows ) ) {
				$sections[] = [
					'status'  => $level,
					'heading' => $heading,
					'rows'    => $rows,
				];
			}
		}

		return self::con()
				   ->comps
				   ->render
				   ->setTemplate( '/wpadmin/components/actions_queue/configuration_drawer.twig' )
				   ->setData( [
					   'strings' => [
						   'none' => ( new ConfigurationIssues( $this->attention() ) )->descProtected(),
					   ],
					   'vars'    => [
						   'sections' => $sections,
					   ],
				   ] )
				   ->render();
	}

	private function attention() :ConfigureAttention {
		return $this->attention ??= new ConfigureAttention();
	}
}
