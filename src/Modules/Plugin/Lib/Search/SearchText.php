<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search;

/**
 * How search reads text, the same way for what's typed and for what's searched: lower-cased (accents and all),
 * split into words at anything that isn't a letter, accent mark or digit, each word reduced to its stem.
 * Hyphenated and spaced-out forms of a word count as the same word: "XML-RPC", "xmlrpc" and "xml rpc" all match.
 */
class SearchText {

	/**
	 * Words that carry nothing about what's being looked for, dropped from what's typed only.
	 */
	private const STOPWORDS = [
		'a', 'an', 'and', 'by', 'can', 'do', 'for', 'from', 'how', 'i', 'in', 'is', 'me', 'my', 'of', 'on', 'or',
		'the', 'to', 'with',
	];

	/**
	 * The words of a text, and each pair of neighbouring words joined, so a hyphenated or spaced-out name also
	 * matches when it's typed as one word.
	 * @return list<string>
	 */
	public function words( string $text ) :array {
		$words = $this->split( $text );
		$joined = [];
		for ( $i = 1, $count = \count( $words ); $i < $count; $i++ ) {
			$joined[] = $words[ $i - 1 ].$words[ $i ];
		}
		return \array_values( \array_unique( \array_merge( $words, $joined ) ) );
	}

	/**
	 * The words of what's typed, each one a thing to look for. Words are separated by spaces and list punctuation
	 * (commas, slashes). Two parts joined by a hyphen or dot ("xml-rpc", "2-fa") are one word, joined up, as names
	 * are read; more parts than that ("wp-login.php") are each a word. Small words that carry no meaning are dropped.
	 * @return list<string>
	 */
	public function queryWords( string $query ) :array {
		$words = [];
		foreach ( \preg_split( '#[\s,;/|+&]+#u', $this->lower( $query ), -1, \PREG_SPLIT_NO_EMPTY ) ?: [] as $chunk ) {
			$pieces = $this->pieces( $chunk );
			foreach ( \count( $pieces ) === 2 ? [ \implode( '', $pieces ) ] : $pieces as $piece ) {
				if ( !\in_array( $piece, self::STOPWORDS, true ) ) {
					$word = $this->stem( $piece );
					if ( \mb_strlen( $word ) > 1 ) {
						$words[] = $word;
					}
				}
			}
		}
		return \array_values( \array_unique( $words ) );
	}

	/**
	 * @return list<string>
	 */
	private function split( string $text ) :array {
		$words = [];
		foreach ( $this->pieces( $this->lower( $text ) ) as $piece ) {
			$word = $this->stem( $piece );
			if ( \mb_strlen( $word ) > 1 ) {
				$words[] = $word;
			}
		}
		return $words;
	}

	/**
	 * Runs of letters (with their accents and other marks) and digits.
	 * @return list<string>
	 */
	private function pieces( string $text ) :array {
		return \preg_split( '#[^\p{L}\p{M}\p{N}]+#u', $text, -1, \PREG_SPLIT_NO_EMPTY ) ?: [];
	}

	/**
	 * Lower-cased, and where PHP can, put in one Unicode form, so an accent typed as a separate mark matches one
	 * that isn't.
	 */
	private function lower( string $text ) :string {
		$text = \html_entity_decode( \wp_strip_all_tags( $text ), \ENT_QUOTES, 'UTF-8' );
		if ( \class_exists( '\Normalizer' ) ) {
			$text = \Normalizer::normalize( $text, \Normalizer::FORM_C ) ?: $text;
		}
		return \mb_strtolower( $text, 'UTF-8' );
	}

	/**
	 * A word reduced to its stem, the same way wherever it's read, so "passwords", "policies", "blocking",
	 * "suspended", "scanning" and "disabled" match "password", "policy", "block", "suspend", "scan" and "disable".
	 * Only common English endings are taken off, and only from words long enough to leave a stem of three letters.
	 */
	private function stem( string $word ) :string {
		$length = \mb_strlen( $word );
		if ( $length > 4 && \mb_substr( $word, -3 ) === 'ies' ) {
			return \mb_substr( $word, 0, -3 ).'y';
		}
		if ( $length > 4 && \mb_substr( $word, -4 ) === 'sses' ) {
			return \mb_substr( $word, 0, -2 );
		}
		// A plural "s" first, then the ending beneath it: "settings" is "setting" is "set".
		if ( $length > 2 && \mb_substr( $word, -1 ) === 's' && \mb_substr( $word, -2 ) !== 'ss' ) {
			$word = \mb_substr( $word, 0, -1 );
		}
		foreach ( [ 'ing', 'ed' ] as $ending ) {
			$stem = \mb_substr( $word, 0, -\mb_strlen( $ending ) );
			if ( \mb_substr( $word, -\mb_strlen( $ending ) ) === $ending && \mb_strlen( $stem ) > 2 ) {
				// "scann" and "logg" lose the letter doubled before the ending; "call", "pass" and "free" keep theirs.
				$last = \mb_substr( $stem, -1 );
				return \mb_substr( $stem, -2, 1 ) === $last && !\in_array( $last, [ 'e', 'l', 's', 'f', 'z' ], true )
					? \mb_substr( $stem, 0, -1 )
					: $stem;
			}
		}
		// A final "e" goes as it does before those endings: "disable" and "cache" are "disabled" and "caching".
		return \mb_strlen( $word ) > 3 && \mb_substr( $word, -1 ) === 'e' && \mb_substr( $word, -2 ) !== 'ee'
			? \mb_substr( $word, 0, -1 )
			: $word;
	}
}
