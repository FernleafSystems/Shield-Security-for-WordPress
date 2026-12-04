<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\Plugin\Lib\Search;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search\{
	SearchAliases,
	SearchRanker
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\BrainMonkeyWordPressWrapperFunctions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

/**
 * The ranking rules, on made-up destinations: what each word is found in, how many words a name covers, and the
 * order among equals.
 */
class SearchRankerTest extends BaseUnitTest {

	use BrainMonkeyWordPressWrapperFunctions;

	protected function setUp() :void {
		parent::setUp();
		$this->registerWordPressWrapperFunctions();
		Functions\when( '__' )->returnArg();
	}

	public function test_a_name_covering_more_of_what_was_typed_comes_first() :void {
		$ranked = $this->rank( 'alpha beta', [
			$this->destination( 'one', 'setting', 'Alpha', 'Beta', 'Beta beta', 'Beta alpha' ),
			$this->destination( 'two', 'setting', 'Alpha Beta Gamma' ),
		] );

		$this->assertSame( [ 'two', 'one' ], $ranked );
	}

	public function test_a_word_found_only_in_passing_ranks_below_one_found_in_a_name() :void {
		$ranked = $this->rank( 'delta', [
			$this->destination( 'body', 'setting', 'Something Else', '', '', 'mentions delta' ),
			$this->destination( 'summary', 'setting', 'Another Thing', '', 'about delta' ),
			$this->destination( 'context', 'setting', 'Third Thing', 'Delta topic' ),
			$this->destination( 'name', 'setting', 'Delta Switch' ),
		] );

		$this->assertSame( [ 'name', 'context', 'summary', 'body' ], $ranked );
	}

	public function test_an_alert_counts_for_half_unless_its_topic_is_asked_for() :void {
		$destinations = [
			$this->destination( 'alert', 'setting', 'Gamma Blocks', 'Notices', '', '', 'alert' ),
			$this->destination( 'rules', 'topic', 'Gamma rules' ),
		];

		$this->assertSame( [ 'rules', 'alert' ], $this->rank( 'gamma', $destinations ) );
		$this->assertSame( [ 'alert', 'rules' ], $this->rank( 'gamma notices', $destinations ) );
	}

	public function test_an_alert_naming_more_of_what_was_typed_still_counts_for_half() :void {
		$destinations = [
			$this->destination( 'alert', 'setting', 'Gamma Delta Blocks', 'Notices', '', '', 'alert' ),
			$this->destination( 'rules', 'topic', 'Gamma rules', '', 'Blocks' ),
		];

		$this->assertSame( [ 'rules', 'alert' ], $this->rank( 'gamma blocks', $destinations ) );
	}

	public function test_an_alias_counts_as_a_name_only_when_all_of_it_is_typed() :void {
		$destinations = [
			$this->destination( 'aliased', 'page', 'Unrelated Page' ),
			$this->destination( 'named', 'setting', 'Epsilon Option' ),
		];
		$aliases = [ 'aliased' => [ 'zeta epsilon' ] ];

		$this->assertSame( [ 'aliased', 'named' ], $this->rank( 'zeta epsilon', $destinations, $aliases ) );
		$this->assertSame( [ 'named', 'aliased' ], $this->rank( 'epsilon', $destinations, $aliases ) );
	}

	public function test_the_last_word_matches_the_start_of_a_name_while_it_is_being_typed() :void {
		$destinations = [ $this->destination( 'one', 'setting', 'Firewall Rules' ) ];

		$this->assertSame( [ 'one' ], $this->rank( 'firew', $destinations ) );
		// Only the last word: one before it is taken as typed.
		$this->assertSame( [], $this->rank( 'firew alerts', [ $this->destination( 'two', 'setting', 'Firewall Notices' ) ] ) );
	}

	public function test_a_last_word_that_is_already_a_whole_name_word_is_not_also_the_start_of_others() :void {
		$destinations = [
			$this->destination( 'log', 'page', 'Activity Log' ),
			$this->destination( 'login', 'topic', 'Login Forms' ),
		];

		$this->assertSame( [ 'log' ], $this->rank( 'log', $destinations ) );
	}

	public function test_between_equals_the_broader_place_comes_first() :void {
		$ranked = $this->rank( 'theta', [
			$this->destination( 'setting', 'setting', 'Theta' ),
			$this->destination( 'page', 'page', 'Theta' ),
			$this->destination( 'goal', 'goal', 'Theta' ),
			$this->destination( 'topic', 'topic', 'Theta' ),
		] );

		$this->assertSame( [ 'topic', 'goal', 'setting', 'page' ], $ranked );
	}

	public function test_nothing_matching_and_the_limit() :void {
		$destinations = [
			$this->destination( 'one', 'setting', 'Iota One' ),
			$this->destination( 'two', 'setting', 'Iota Two' ),
		];

		$this->assertSame( [], $this->rank( 'kappa', $destinations ) );
		$this->assertCount( 1, ( new SearchRanker() )->rank( 'iota', $destinations, 1 ) );
	}

	/**
	 * @param list<array<string,mixed>>   $destinations
	 * @param array<string,list<string>> $aliases
	 * @return list<string>
	 */
	private function rank( string $search, array $destinations, array $aliases = [] ) :array {
		$searchAliases = new class( $aliases ) extends SearchAliases {
			private array $aliases;

			public function __construct( array $aliases ) {
				$this->aliases = $aliases;
			}

			public function for( string $destinationId ) :array {
				return $this->aliases[ $destinationId ] ?? [];
			}
		};
		return \array_column( ( new SearchRanker( null, $searchAliases ) )->rank( $search, $destinations, 10 ), 'id' );
	}

	private function destination(
		string $id,
		string $kind,
		string $label,
		string $context = '',
		string $summary = '',
		string $body = '',
		string $weightClass = 'normal'
	) :array {
		return [
			'id'           => $id,
			'kind'         => $kind,
			'weight_class' => $weightClass,
			'label'        => $label,
			'context'      => $context,
			'summary'      => $summary,
			'body'         => $body,
			'configure'    => null,
			'link'         => null,
		];
	}
}
