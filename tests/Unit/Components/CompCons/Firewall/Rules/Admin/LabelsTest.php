<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Components\CompCons\Firewall\Rules\Admin;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\Labels;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A blocked request's place, named as the site's owner knows it rather than by the path an allow is matched on.
 */
class LabelsTest extends BaseUnitTest {

	protected function setUp() :void {
		parent::setUp();
		Functions\stubTranslationFunctions();
	}

	#[DataProvider( 'providePlaces' )]
	public function test_a_place_is_named_by_what_it_is( string $path, string $type, string $name ) :void {
		$place = Labels::place( $path );
		$this->assertSame( $type, $place[ 'type' ] );
		$this->assertSame( $name, $place[ 'name' ] );
	}

	public function test_a_rules_line_marks_up_its_id_and_escapes_the_rest() :void {
		Functions\stubEscapeFunctions();
		$line = Labels::ruleLine( 942270, '<b>family</b>', '' );
		$this->assertStringContainsString( '<code>942270</code>', $line );
		$this->assertStringContainsString( '&lt;b&gt;family&lt;/b&gt;', $line );
		$this->assertStringNotContainsString( '<b>', $line );
		// An empty part leaves no separator behind.
		$this->assertSame( 1, \substr_count( $line, ' · ' ) );
	}

	public static function providePlaces() :array {
		return [
			'page'                => [ '/contact/', 'page', '/contact/' ],
			'any number'          => [ '/product/{n}/reviews', 'page', '/product/*/reviews' ],
			'AJAX action'         => [ '/wp-admin/admin-ajax.php?action=save_form', 'ajax', 'save_form' ],
			'admin-post action'   => [ '/wp-admin/admin-post.php?action=export', 'post', 'export' ],
			'REST API route'      => [ '/wp-json/wp/v2/posts/{n}', 'rest', '/wp/v2/posts/*' ],
			'admin-ajax, no name' => [ '/wp-admin/admin-ajax.php', 'page', '/wp-admin/admin-ajax.php' ],
		];
	}
}
