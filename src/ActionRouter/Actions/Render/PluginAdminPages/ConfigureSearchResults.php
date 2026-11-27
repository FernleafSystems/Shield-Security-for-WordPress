<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Search\SearchResultsList;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\SecurityAdminRequired;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search\SiteSearch;

/**
 * Configure's search results, as the shared results list: one ranked list, each setting, topic or goal opening in
 * place and each page linking to its own page.
 */
class ConfigureSearchResults extends \FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\BaseRender {

	use SecurityAdminRequired;

	public const SLUG = 'render_configure_search_results';
	public const TEMPLATE = SearchResultsList::TEMPLATE;

	protected function getRenderData() :array {
		return SearchResultsList::renderData(
			[
				[
					'heading' => '',
					'results' => \array_map(
						fn( array $destination ) :array => SearchResultsList::fromDestination( $destination, true ),
						( new SiteSearch() )->configure( $this->fields()->string( 'search', '' ) )
					),
				],
			],
			__( 'No Configure results matched this search.', 'wp-simple-firewall' )
		);
	}
}
