<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ConfigureLandingRenderContracts;

/**
 * Puts what was most likely meant first, for every search: settings, Configure topics and goals, pages, integrations
 * and links, ranked together.
 *
 * Each word typed is scored by the best place it's found in a destination: its name or one of its aliases, then the
 * topic or goal it belongs to, then its summary, then the rest of its text. Destinations named for more of what was
 * typed always come first, so a word found only in passing can't lift something above a destination named for what
 * was asked. Instant alerts and bot-signal settings, which carry topic words in their names, count for half, and a
 * setting that sits beneath another a little less, in both its words named and its score, unless what's typed names
 * the topic they belong to.
 *
 * @phpstan-import-type ConfigureSearchResult from ConfigureLandingRenderContracts
 * @phpstan-type SearchLink array{
 *   href:string,
 *   is_external:bool
 * }
 * @phpstan-type SearchDestination array{
 *   id:string,
 *   kind:'setting'|'topic'|'goal'|'page'|'integration'|'link',
 *   weight_class:'normal'|'nested'|'alert'|'signal',
 *   label:string,
 *   context:string,
 *   summary:string,
 *   body:string,
 *   configure:ConfigureSearchResult|null,
 *   link:SearchLink|null
 * }
 * @phpstan-type SearchFields array{
 *   name:list<string>,
 *   name_phrase:list<string>,
 *   context:list<string>,
 *   summary:list<string>,
 *   body:list<string>,
 *   alias_phrases:list<list<string>>,
 *   alias_words:list<string>
 * }
 */
class SearchRanker {

	private const WEIGHT_NAME = 10;
	private const WEIGHT_CONTEXT = 5;
	private const WEIGHT_SUMMARY = 3;
	private const WEIGHT_BODY = 1;
	private const PREFIX_FACTOR = 0.6;

	/**
	 * All that was typed found together, in order, in the name or an alias.
	 */
	private const BONUS_PHRASE = 20;

	/**
	 * All that was typed is the whole name or alias.
	 */
	private const BONUS_EXACT = 10;

	private const WEIGHT_CLASS_FACTORS = [
		'normal' => 1.0,
		'nested' => 0.8,
		'alert'  => 0.5,
		'signal' => 0.5,
	];

	/**
	 * Between equals, the broader place first: a topic or goal named for what was typed shows all of it.
	 */
	private const KIND_ORDER = [ 'topic', 'goal', 'setting', 'page', 'integration', 'link' ];

	private SearchText $text;

	private SearchAliases $aliases;

	public function __construct( ?SearchText $text = null, ?SearchAliases $aliases = null ) {
		$this->text = $text ?? new SearchText();
		$this->aliases = $aliases ?? new SearchAliases();
	}

	/**
	 * @param list<SearchDestination> $destinations
	 * @return list<SearchDestination> those that match, best first, at most $limit of them
	 */
	public function rank( string $search, array $destinations, int $limit ) :array {
		$words = $this->text->queryWords( $search );
		if ( empty( $words ) ) {
			return [];
		}
		$fields = \array_map( fn( array $destination ) :array => $this->fields( $destination ), $destinations );

		// The last word may be the start of a longer one still being typed, unless it's already a whole word in
		// some name ("log" is, so it doesn't also find "login").
		$last = \end( $words );
		$isWholeWord = false;
		foreach ( $fields as $field ) {
			$isWholeWord = $isWholeWord || \in_array( $last, $field[ 'name' ], true ) || \in_array( $last, $field[ 'alias_words' ], true );
		}
		$prefix = !$isWholeWord && \mb_strlen( $last ) > 2 ? $last : '';

		$scored = [];
		foreach ( $destinations as $i => $destination ) {
			[ $strong, $score ] = $this->score( $words, $prefix, $fields[ $i ], $destination[ 'weight_class' ] );
			if ( $score > 0 ) {
				$scored[] = [ $strong, $score, $destination ];
			}
		}

		\usort( $scored, function ( array $a, array $b ) :int {
			return [ $b[ 0 ], $b[ 1 ], $this->kindRank( $a[ 2 ] ), \mb_strlen( $a[ 2 ][ 'label' ] ), $a[ 2 ][ 'label' ] ]
				   <=> [ $a[ 0 ], $a[ 1 ], $this->kindRank( $b[ 2 ] ), \mb_strlen( $b[ 2 ][ 'label' ] ), $b[ 2 ][ 'label' ] ];
		} );

		return \array_slice( \array_column( $scored, 2 ), 0, $limit );
	}

	/**
	 * A destination's text as words, field by field.
	 * @param SearchDestination $destination
	 * @return SearchFields
	 */
	private function fields( array $destination ) :array {
		$aliases = $this->aliases->for( $destination[ 'id' ] );
		return [
			'name'          => $this->text->words( $destination[ 'label' ] ),
			'name_phrase'   => $this->text->queryWords( $destination[ 'label' ] ),
			'context'       => $this->text->words( $destination[ 'context' ] ),
			'summary'       => $this->text->words( $destination[ 'summary' ] ),
			'body'          => $this->text->words( $destination[ 'body' ] ),
			'alias_phrases' => \array_map( fn( string $alias ) :array => $this->text->queryWords( $alias ), $aliases ),
			'alias_words'   => \array_merge( [], ...\array_map( fn( string $alias ) :array => $this->text->words( $alias ), $aliases ) ),
		];
	}

	/**
	 * @param list<string> $words
	 * @param SearchFields $fields
	 * @return array{float,float} how many words were found in its name or an alias, and its score, each weighed
	 *                            by its weight class
	 */
	private function score( array $words, string $prefix, array $fields, string $weightClass ) :array {
		// An alias counts as a name only when all of it was typed.
		$typedAliases = \array_values( \array_filter(
			$fields[ 'alias_phrases' ],
			fn( array $phrase ) :bool => !empty( $phrase ) && empty( \array_diff( $phrase, $words ) )
		) );
		$typedAliasWords = \array_merge( [], ...$typedAliases );

		$strong = 0;
		$score = 0.0;
		$namesItsTopic = false;
		foreach ( $words as $word ) {
			$namesItsTopic = $namesItsTopic || \in_array( $word, $fields[ 'context' ], true );
			if ( \in_array( $word, $fields[ 'name' ], true ) || \in_array( $word, $typedAliasWords, true ) ) {
				$strong++;
				$score += self::WEIGHT_NAME;
			}
			elseif ( $word === $prefix && $this->startsAnyOf( $word, \array_merge( $fields[ 'name' ], $fields[ 'alias_words' ] ) ) ) {
				$strong++;
				$score += self::WEIGHT_NAME*self::PREFIX_FACTOR;
			}
			elseif ( \in_array( $word, $fields[ 'context' ], true ) ) {
				$score += self::WEIGHT_CONTEXT;
			}
			elseif ( \in_array( $word, $fields[ 'summary' ], true ) || \in_array( $word, $fields[ 'alias_words' ], true ) ) {
				// Part of an alias counts as much as a summary: a hint, not a name.
				$score += self::WEIGHT_SUMMARY;
			}
			elseif ( \in_array( $word, $fields[ 'body' ], true ) ) {
				$score += self::WEIGHT_BODY;
			}
		}

		if ( $score > 0 ) {
			$score += $this->phraseBonus( $words, \array_merge( [ $fields[ 'name_phrase' ] ], $typedAliases ) );
		}

		// Asking within its topic ("firewall alert") is asking for it, so it counts in full.
		$factor = $namesItsTopic ? 1.0 : self::WEIGHT_CLASS_FACTORS[ $weightClass ];
		return [ $strong*$factor, $score*$factor ];
	}

	/**
	 * @param list<string>       $words
	 * @param list<list<string>> $phrases the name and each alias, as words
	 */
	private function phraseBonus( array $words, array $phrases ) :int {
		$typed = ' '.\implode( ' ', $words ).' ';
		$bonus = 0;
		foreach ( $phrases as $phrase ) {
			if ( $phrase === $words ) {
				return self::BONUS_PHRASE + self::BONUS_EXACT;
			}
			if ( \str_contains( ' '.\implode( ' ', $phrase ).' ', $typed ) ) {
				$bonus = self::BONUS_PHRASE;
			}
		}
		return $bonus;
	}

	/**
	 * @param list<string> $candidates
	 */
	private function startsAnyOf( string $prefix, array $candidates ) :bool {
		foreach ( $candidates as $candidate ) {
			if ( \mb_strpos( $candidate, $prefix ) === 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param SearchDestination $destination
	 */
	private function kindRank( array $destination ) :int {
		return (int)\array_search( $destination[ 'kind' ], self::KIND_ORDER, true );
	}
}
