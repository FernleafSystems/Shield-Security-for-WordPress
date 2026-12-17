<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Controller\Config\Opts;

use Brain\Monkey\Functions;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\PluginBadgeMode;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;

class PluginBadgeTranslationTest extends BaseUnitTest {

	public function test_badge_label_uses_colour_translation_without_changing_saved_mode() :void {
		Functions\when( '__' )->alias( static fn( string $text ) :string => $text );
		Functions\when( '_x' )->alias(
			static fn( string $text, string $context, string $domain ) :string =>
				$text === 'Light' && $context === 'Badge colour' && $domain === 'wp-simple-firewall' ? 'Hell' : $text
		);

		$options = \array_column( PluginBadgeMode::selectOptions(), 'text', 'value_key' );
		$this->assertSame( 'Hell', $options[ PluginBadgeMode::LIGHT ] );
		$this->assertSame( 'Dark', $options[ PluginBadgeMode::DARK ] );
	}
}
