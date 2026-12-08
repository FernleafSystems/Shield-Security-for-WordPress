<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Components\CompCons\Firewall\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\{
	Compiler,
	Inspector,
	PhraseOperator,
	RuleSet
};
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers\FirewallRulesFixture;
use Kanopi\Crs\Operators\{
	PmfOperator,
	PmOperator
};
use PHPUnit\Framework\TestCase;

/**
 * The indexed phrase match must agree with the engine's own @pm and @pmf on every value.
 */
class PhraseOperatorTest extends TestCase {

	private const PM_LIST = 'eval( system( $_get bin/bash ../etc/passwd';

	private const PMF_LIST = "/etc/passwd\n.htaccess\nprogram files\nwp-config_\n".'${IFS}'."\n";

	private const VALUES = [
		'', 'garden chairs', 'GET /ETC/PASSWD now', 'x.HTACCESS', 'Program Files (x86)', 'wp-config_bak', 'a${ifs}b',
		'evaluation', 'Eval(1)', '/bin/bash -c', 'bin/bas', '..\\etc\\passwd', 'program  files', 'SYSTEM(', '$_GET[x]',
	];

	public function test_it_agrees_with_the_engine_phrase_match() :void {
		foreach ( [ 'pm' => [ new PmOperator(), self::PM_LIST ], 'pmf' => [ new PmfOperator(), self::PMF_LIST ] ] as $name => [ $engine, $list ] ) {
			$ours = new PhraseOperator( [ 'k' => PhraseOperator::index( $name, $list ) ] );
			foreach ( self::VALUES as $value ) {
				$this->assertSame( $engine->evaluate( $list, $value )->matched, $ours->evaluate( 'k', $value )->matched, "@{$name} on ".$value );
			}
		}
	}

	public function test_a_compiled_phrase_rule_uses_the_index_and_still_matches() :void {
		$payload = FirewallRulesFixture::payload();
		$payload[ 'rules' ][ 1 ][ 'engine' ][ 'operator' ] = 'pm';
		$payload[ 'rules' ][ 1 ][ 'engine' ][ 'operator_arg' ] = 'phrasesentinel othersentinel';
		$compiled = ( new Compiler() )->compile( RuleSet::fromPayload( (string)\json_encode( $payload ) ), [], [], false );

		$this->assertSame( PhraseOperator::NAME, $compiled[ 'rules' ][ 1 ][ 'operator' ] );
		$this->assertArrayHasKey( $compiled[ 'rules' ][ 1 ][ 'operator_arg' ], $compiled[ 'phrases' ] );

		$request = [ 'method' => 'GET', 'uri' => '/', 'query' => '', 'path' => '/', 'args_get' => [ 'q' => 'an OtherSentinel here' ],
			'args_post' => [], 'headers' => [ 'Host' => 'example.com' ], 'body' => '', 'body_processor' => null, 'ip' => '203.0.113.9' ];
		$this->assertSame( 'block', ( new Inspector( $compiled, fn() => 'anon' ) )->inspect( $request )->action );
	}
}
