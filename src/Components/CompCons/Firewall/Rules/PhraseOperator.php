<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

use Kanopi\Crs\Operators\{
	OperatorInterface,
	OperatorMatch
};

/**
 * The engine's phrase match (@pm, @pmf: does the value contain any phrase on a list, ignoring case), run from an index
 * built when the set is compiled. The engine tests every phrase that starts with a byte the value contains, and on a
 * list of a thousand paths that is most of them. Here each phrase is filed under its least common byte, such as `/`,
 * `$` or `.`, and only phrases filed under a byte the value contains are tested. A phrase can only occur in a value that
 * contains each of its bytes, so the result is the same. The index is compiled once and read from the compiled set, so
 * a request never builds it.
 */
final class PhraseOperator implements OperatorInterface {

	public const NAME = 'shieldPhrases';

	/**
	 * Bytes from most to least common in what visitors send. A byte not listed counts as rarer than every listed one.
	 */
	private const COMMON = ' etaoinsrhldcumfpgwybvkxjqz0123456789';

	/**
	 * @var array<string, array<string, string[]>> index key => least common byte => phrases
	 */
	private array $indexes;

	public function __construct( array $indexes ) {
		$this->indexes = $indexes;
	}

	/**
	 * The phrases, parsed as the engine parses them, filed under each one's least common byte.
	 *
	 * @return array<string, string[]>
	 */
	public static function index( string $operator, string $argument ) :array {
		$phrases = \preg_split( \strtolower( $operator ) === 'pm' ? '/\s+/' : '/\r\n|\n|\r/', \trim( $argument ) ) ?: [];
		$index = [];
		foreach ( $phrases as $phrase ) {
			$phrase = \strtolower( \trim( $phrase ) );
			if ( $phrase !== '' ) {
				$index[ self::leastCommonByte( $phrase ) ][] = $phrase;
			}
		}
		return $index;
	}

	public function name() :string {
		return self::NAME;
	}

	public function evaluate( string $argument, string $value ) :OperatorMatch {
		$subject = \strtolower( $value );
		foreach ( $this->indexes[ $argument ] ?? [] as $byte => $phrases ) {
			if ( \str_contains( $subject, (string)$byte ) ) {
				foreach ( $phrases as $phrase ) {
					if ( \str_contains( $subject, $phrase ) ) {
						return OperatorMatch::hit( $phrase );
					}
				}
			}
		}
		return OperatorMatch::miss();
	}

	private static function leastCommonByte( string $phrase ) :string {
		$least = $phrase[ 0 ];
		$leastRank = -1;
		foreach ( \array_keys( \count_chars( $phrase, 1 ) ) as $ord ) {
			$position = \strpos( self::COMMON, \chr( $ord ) );
			$rank = $position === false ? \PHP_INT_MAX : $position;
			if ( $rank > $leastRank ) {
				$least = \chr( $ord );
				$leastRank = $rank;
			}
		}
		return $least;
	}
}
