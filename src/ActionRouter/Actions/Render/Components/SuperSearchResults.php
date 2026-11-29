<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Search\SearchResultsList;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\SecurityAdminRequired;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\IpLookupAnswer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search\SiteSearch;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SelectSearchData;

/**
 * The search dialog's results, in the shared results list: everything search can find, ranked as one list, and
 * the IP addresses that match. A whole IP address typed is answered, blocked or not, first.
 */
class SuperSearchResults extends \FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\BaseRender {

	use SecurityAdminRequired;

	public const SLUG = 'render_super_search_results';
	public const TEMPLATE = SearchResultsList::TEMPLATE;

	protected function getRenderData() :array {
		$search = $this->fields()->string( 'search', '' );

		$ranked = [
			'heading' => '',
			'results' => \array_map(
				fn( array $destination ) :array => SearchResultsList::fromDestination( $destination, false ),
				( new SiteSearch() )->dialog( $search )
			),
		];
		$ips = [
			'heading' => __( 'IP Addresses', 'wp-simple-firewall' ),
			'results' => ( new SelectSearchData() )->ipResults( $search ),
		];

		return SearchResultsList::renderData(
			IpLookupAnswer::IsWholeAddress( $search ) ? [ $ips, $ranked ] : [ $ranked, $ips ],
			__( 'Sorry, there were no results for this search.', 'wp-simple-firewall' )
		);
	}
}
