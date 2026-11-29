<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Tests\Unit\BaseUnitTest;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Component\Base;

/**
 * Configure can call out any component that can be rated Critical or Important, and the Actions Queue then says what to
 * do and why from the component itself. So each such component says it for itself, rather than saying nothing.
 */
class AttentionGuidanceTest extends BaseUnitTest {

	/**
	 * Components that can be rated, but whose settings sit in no Configure topic, so Configure never calls them out.
	 */
	private const OUTSIDE_EVERY_TOPIC = [
		'ActivityLogging',
		'RequestLogging',
		'ServerSoftwareStatus',
		'Whitelabel',
		'WordpressUpdates',
	];

	public function test_every_component_that_can_be_called_out_says_what_to_do_and_why() :void {
		$dir = \dirname( __DIR__, 4 ).'/src/Zones/Component';
		$checked = 0;
		foreach ( \glob( $dir.'/*.php' ) as $file ) {
			$name = \basename( $file, '.php' );
			$source = (string)\file_get_contents( $file );
			if ( $name === 'Base' || \in_array( $name, self::OUTSIDE_EVERY_TOPIC, true )
				 || \preg_match( '/EnumEnabledStatus::(BAD|OKAY)\b/', $source ) !== 1 ) {
				continue;
			}
			$class = 'FernleafSystems\\Wordpress\\Plugin\\Shield\\Zones\\Component\\'.$name;
			$this->assertNotSame(
				Base::class,
				( new \ReflectionMethod( $class, 'attentionGuidance' ) )->getDeclaringClass()->getName(),
				$name.' can be called out in Configure but says nothing about what to do or why.'
			);
			$checked++;
		}
		$this->assertGreaterThan( 0, $checked );
	}
}
