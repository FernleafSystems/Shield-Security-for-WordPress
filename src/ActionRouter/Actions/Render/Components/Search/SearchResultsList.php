<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Search;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ConfigureLandingRenderContracts;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\IpLookupAnswer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search\SearchRanker;

/**
 * One results list for every search: Configure's own, and the search dialog's. Both render
 * search/results_list.twig with what this builds, so a result reads the same wherever it's found.
 *
 * @phpstan-import-type ConfigureSearchResult from ConfigureLandingRenderContracts
 * @phpstan-import-type SearchDestination from SearchRanker
 * @phpstan-import-type IpAction from IpLookupAnswer
 * @phpstan-type SearchListResult array{
 *   label:string,
 *   type_label:string,
 *   path:string,
 *   summary:string,
 *   value:string,
 *   is_pro_only:bool,
 *   href:string,
 *   is_external:bool,
 *   classes:list<string>,
 *   attributes:array<string,string>,
 *   action:?IpAction
 * }
 * @phpstan-type SearchListSection array{heading:string,results:list<SearchListResult>}
 */
class SearchResultsList {

	public const TEMPLATE = '/wpadmin/components/search/results_list.twig';

	/**
	 * A result of either search, ranked. What Configure finds opens in place when the search is Configure's own;
	 * everything else is a link to its page.
	 * @param SearchDestination $destination
	 * @return SearchListResult
	 */
	public static function fromDestination( array $destination, bool $opensInPlace ) :array {
		if ( $destination[ 'configure' ] !== null ) {
			return self::fromConfigureResult( $destination, $destination[ 'configure' ], $opensInPlace );
		}
		$link = $destination[ 'link' ];
		return [
			'label'       => $destination[ 'label' ],
			// Pages are labelled, as goals are; integrations and links say what they are in their names.
			'type_label'  => $destination[ 'kind' ] === 'page' ? __( 'Page', 'wp-simple-firewall' ) : '',
			'path'        => '',
			'summary'     => '',
			'value'       => '',
			'is_pro_only' => false,
			'href'        => $link[ 'href' ],
			'is_external' => $link[ 'is_external' ],
			'classes'     => [],
			'attributes'  => [],
			'action'      => null,
		];
	}

	/**
	 * A setting, topic or goal found in Configure. Within Configure, a result opens its goal in place,
	 * so it carries what the page needs for that; elsewhere its link opens Configure on it.
	 * @param SearchDestination     $destination
	 * @param ConfigureSearchResult $result
	 * @return SearchListResult
	 */
	private static function fromConfigureResult( array $destination, array $result, bool $opensInPlace ) :array {
		return [
			'label'       => $destination[ 'label' ],
			// Settings are the norm, so only goals are labelled.
			'type_label'  => $destination[ 'kind' ] === 'goal' ? __( 'Goal', 'wp-simple-firewall' ) : '',
			'path'        => $result[ 'path' ],
			'summary'     => $result[ 'summary' ],
			'value'       => $result[ 'value' ],
			// A setting outside the site's plan says so as Configure does, in place of its value.
			'is_pro_only' => $result[ 'is_pro_only' ],
			'href'        => $result[ 'href' ],
			'is_external' => false,
			'classes'     => [],
			'attributes'  => $opensInPlace && $result[ 'selection_json' ] !== ''
				? [
					'data-configure-search-result' => '1',
					'data-drill-zone-selection'    => $result[ 'selection_json' ],
					'data-configure-focus-request' => $result[ 'focus_request_json' ],
				]
				: [],
			'action'      => null,
		];
	}

	/**
	 * @param list<SearchListSection> $sections
	 * @return array{flags:array{has_results:bool},strings:array<string,string>,vars:array{sections:list<SearchListSection>}}
	 */
	public static function renderData( array $sections, string $noResults ) :array {
		$sections = \array_values( \array_filter( $sections, fn( array $section ) :bool => !empty( $section[ 'results' ] ) ) );
		$count = \array_sum( \array_map( fn( array $section ) :int => \count( $section[ 'results' ] ), $sections ) );
		return [
			'flags'   => [
				'has_results' => $count > 0,
			],
			'strings' => [
				'no_results'  => $noResults,
				'best_label'  => __( 'Best match', 'wp-simple-firewall' ),
				'more_label'  => __( 'Other matches', 'wp-simple-firewall' ),
				/* translators: %s: number of search results */
				'count_label' => \sprintf( _n( '%s result', '%s results', $count, 'wp-simple-firewall' ), $count ),
				'move_label'  => __( 'move', 'wp-simple-firewall' ),
				'open_label'  => __( 'open', 'wp-simple-firewall' ),
			],
			'vars'    => [
				'sections' => $sections,
			],
		];
	}
}
