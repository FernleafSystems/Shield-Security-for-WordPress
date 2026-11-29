<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Modules\Plugin\Lib\Search;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search\SearchText;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\BrainMonkeyWordPressWrapperFunctions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use PHPUnit\Framework\Attributes\DataProvider;

class SearchTextTest extends BaseUnitTest {

	use BrainMonkeyWordPressWrapperFunctions;

	private SearchText $text;

	protected function setUp() :void {
		parent::setUp();
		$this->registerWordPressWrapperFunctions();
		$this->text = new SearchText();
	}

	public function test_hyphenated_spaced_and_joined_forms_are_the_same_word() :void {
		$words = $this->text->words( 'XML-RPC Access' );

		foreach ( [ 'xml-rpc', 'xmlrpc', 'xml rpc' ] as $typed ) {
			$this->assertSame( [], \array_diff( $this->text->queryWords( $typed ), $words ), $typed );
		}
		$this->assertSame( [ 'xmlrpc' ], $this->text->queryWords( 'xml-rpc' ) );
		$this->assertSame( $this->text->queryWords( '2fa' ), $this->text->queryWords( '2-fa' ) );
		$this->assertContains( $this->text->queryWords( '2-fa' )[ 0 ], $this->text->words( '2FA Remember Me' ) );
	}

	public function test_list_punctuation_separates_words() :void {
		$this->assertSame( $this->text->queryWords( 'disable xml rpc' ), $this->text->queryWords( 'disable,xml/rpc' ) );
		$this->assertCount( 3, $this->text->queryWords( 'disable,xml/rpc' ) );
	}

	public function test_more_than_two_joined_parts_are_each_a_word() :void {
		$words = $this->text->queryWords( 'wp-login.php' );

		$this->assertSame( [ 'wp', 'login', 'php' ], $words );
		$this->assertSame( [], \array_diff( [ 'wp', 'login' ], $this->text->words( 'Hide wp-login page' ) ) );
	}

	public function test_two_letter_words_are_kept_and_words_carrying_nothing_are_dropped() :void {
		$this->assertSame( [ 'ip' ], $this->text->queryWords( 'my IP' ) );
		$this->assertContains( 'ip', $this->text->words( 'Manage IPs' ) );
		$this->assertSame( [], $this->text->queryWords( 'how to' ) );
	}

	#[DataProvider( 'providerSameStem' )]
	public function test_word_endings_are_read_the_same_way_on_both_sides( string $typed, string $text ) :void {
		$this->assertContains( $this->text->queryWords( $typed )[ 0 ], $this->text->words( $text ) );
	}

	public static function providerSameStem() :array {
		return [
			'plural'           => [ 'password', 'Prevent Pwned Passwords' ],
			'-ies'             => [ 'policy', 'Enforce Password Policies' ],
			'-ed'              => [ 'suspend', 'Suspended accounts' ],
			'-ing'             => [ 'block', 'Automatic IP blocking' ],
			'doubled before'   => [ 'scan', 'File scanning' ],
			'-sses'            => [ 'address', 'IP addresses' ],
			'"ss" is kept'     => [ 'access', 'XML-RPC Access' ],
			'plural of -ing'   => [ 'setting', 'Settings' ],
			'final e, -ed'     => [ 'disable', 'Disabled comments' ],
			'final e, -ing'    => [ 'cache', 'Page caching' ],
			'"ee" is kept'     => [ 'free', 'Freeing space' ],
			'upper and accent' => [ 'SÉCURITÉ', 'Sécurité avancée' ],
			'combining marks'  => [ 'प्रवेश', 'प्रवेश नियंत्रण' ],
		];
	}

	public function test_an_accent_typed_as_a_separate_mark_matches_one_that_is_not() :void {
		if ( !\class_exists( '\Normalizer' ) ) {
			$this->markTestSkipped( 'Needs the intl extension.' );
		}
		$this->assertContains( $this->text->queryWords( "se\u{0301}curite\u{0301}" )[ 0 ], $this->text->words( 'Sécurité' ) );
	}
}
