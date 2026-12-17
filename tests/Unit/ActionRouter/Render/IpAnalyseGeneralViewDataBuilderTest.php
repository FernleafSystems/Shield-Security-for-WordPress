<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\ActionRouter\Render;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\IpAnalyse\GeneralViewDataBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class IpAnalyseGeneralViewDataBuilderTest extends BaseUnitTest {

	protected function setUp() :void {
		parent::setUp();
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
		Functions\when( 'rawurlencode_deep' )->alias( static fn( $value ) => \is_array( $value ) ? \array_map( 'rawurlencode', $value ) : \rawurlencode( (string)$value ) );
		Functions\when( 'add_query_arg' )->alias(
			static fn( array $params, string $url ) :string => $url.'?'.\http_build_query( $params )
		);
	}

	public function test_build_emits_required_twig_contract_for_available_data() :void {
		$data = $this->builder( true )->build( '198.51.100.10' );

		$this->assertArrayHasKey( 'hrefs', $data );
		$this->assertArrayHasKey( 'strings', $data );
		$this->assertArrayHasKey( 'vars', $data );
		$this->assertSame( '198.51.100.10', $data[ 'vars' ][ 'ip' ] );
		$this->assertSame( 'https://clk.shldscrty.com/botornot?ip=198.51.100.10', $data[ 'hrefs' ][ 'ip_details' ] );
		$this->assertSame( 'crawler.example.test', $data[ 'vars' ][ 'identity' ][ 'rdns' ] );
		$this->assertSame( '+100', $data[ 'vars' ][ 'signals' ][ 'positive' ][ 'rows' ][ 0 ][ 'score_label' ] );
		$this->assertSame( 'success', $data[ 'vars' ][ 'overview' ][ 'verdict_bar' ][ 'fill_class' ] );
	}

	public function test_build_owns_unavailable_display_values() :void {
		$data = $this->builder( false, false )->build( '198.51.100.20' );

		$this->assertSame( 'Data not available', $data[ 'vars' ][ 'identity' ][ 'rdns' ] );
		$this->assertSame( 'Unknown', $data[ 'vars' ][ 'signals' ][ 'negative' ][ 'rows' ][ 0 ][ 'name' ] );
	}

	/**
	 * Shield has never seen the address: every signal reads "Never Recorded", so the score is made only of what hasn't
	 * happened. It's shown as having no rating, never as a bot, however that score falls.
	 */
	public function test_an_address_never_seen_has_no_rating_and_is_never_called_a_bot() :void {
		$overview = $this->builder( true, false, true )->build( '203.0.113.50' )[ 'vars' ][ 'overview' ];

		$this->assertNotSame( '', $overview[ 'never_seen_note' ] );
		$this->assertSame( 'bi-question-circle', $overview[ 'verdict_icon_class' ] );
		$this->assertSame( 'secondary', $overview[ 'verdict_text_class' ] );
		$this->assertSame( 'secondary', $overview[ 'local_reputation_badge_class' ] );
	}

	public function test_an_address_seen_on_the_site_is_rated() :void {
		$overview = $this->builder( true, true, true )->build( '203.0.113.51' )[ 'vars' ][ 'overview' ];

		$this->assertSame( '', $overview[ 'never_seen_note' ] );
		$this->assertSame( 'bi-robot', $overview[ 'verdict_icon_class' ] );
		$this->assertSame( 'danger', $overview[ 'verdict_text_class' ] );
	}

	private function builder( bool $available, bool $isRated = true, bool $isBot = false ) :GeneralViewDataBuilder {
		return new class( $available, $isRated, $isBot ) extends GeneralViewDataBuilder {
			private bool $available;
			private bool $isRated;
			private bool $isBot;

			public function __construct( bool $available, bool $isRated, bool $isBot ) {
				$this->available = $available;
				$this->isRated = $isRated;
				$this->isBot = $isBot;
			}

			protected function buildAnalysisData( string $ip ) :array {
				return [
					'ip'                   => $ip,
					'ip_rules'             => [
						'offenses'   => 0,
						'is_blocked' => false,
						'is_exempt'  => false,
						'is_bypass'  => false,
						'block_type' => '',
						'unblock_confirm' => '',
					],
					'identity'             => [
						'key'  => 'unknown',
						'name' => 'Unknown',
					],
					'geo'                  => [
						'country_code' => $this->available ? 'US' : '',
					],
					'rdns'                 => [
						'is_available' => $this->available,
						'hostname'     => $this->available ? 'crawler.example.test' : '',
					],
					'bot'                  => [
						'is_available'       => true,
						'is_rated'           => $this->isRated,
						'is_bot'             => $this->isBot,
						'human_probability'  => 82,
						'local_score'        => 100,
						'bot_risk_score'     => 18,
						'human_threshold'    => 45,
						'bot_risk_threshold' => 55,
						'is_high_bot_risk'   => false,
					],
					'signals'              => [
						'total'          => 2,
						'positive_total' => 100,
						'negative_total' => -25,
						'positive_rows'  => [
							[
								'key'   => 'known',
								'name'  => 'Known',
								'when'  => 'N/A',
								'score' => 100,
							],
						],
						'negative_rows'  => [
							[
								'key'   => 'brandnew',
								'name'  => 'Unknown',
								'when'  => 'Never Recorded',
								'score' => -25,
							],
						],
						'rest_map'       => [
							'Unknown' => 'Never Recorded',
						],
					],
				];
			}
		};
	}

}
