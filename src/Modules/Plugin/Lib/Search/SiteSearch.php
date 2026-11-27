<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ConfigureSearchResultsBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\SelectSearchData;

/**
 * What each search box looks through, ranked as one list: Configure's search finds settings, topics and goals,
 * and the pages listed under Configure; the search dialog finds everything.
 *
 * @phpstan-import-type SearchDestination from SearchRanker
 */
class SiteSearch {

	public const CONFIGURE_LIMIT = 20;
	public const DIALOG_LIMIT = 15;

	private ConfigureSearchResultsBuilder $configure;

	private SelectSearchData $elsewhere;

	private SearchRanker $ranker;

	public function __construct(
		?ConfigureSearchResultsBuilder $configure = null,
		?SelectSearchData $elsewhere = null,
		?SearchRanker $ranker = null
	) {
		$this->configure = $configure ?? new ConfigureSearchResultsBuilder();
		$this->elsewhere = $elsewhere ?? new SelectSearchData();
		$this->ranker = $ranker ?? new SearchRanker();
	}

	/**
	 * @return list<SearchDestination>
	 */
	public function configure( string $search ) :array {
		return $this->configure->withCurrentValues( $this->ranker->rank(
			$search,
			\array_merge(
				$this->configure->destinations(),
				$this->elsewhere->pageDestinations( PluginNavs::MODE_CONFIGURE )
			),
			self::CONFIGURE_LIMIT
		) );
	}

	/**
	 * @return list<SearchDestination>
	 */
	public function dialog( string $search ) :array {
		return $this->configure->withCurrentValues( $this->ranker->rank(
			$search,
			\array_merge(
				$this->configure->destinations(),
				$this->elsewhere->pageDestinations(),
				$this->elsewhere->integrationDestinations(),
				$this->elsewhere->linkDestinations()
			),
			self::DIALOG_LIMIT
		) );
	}
}
