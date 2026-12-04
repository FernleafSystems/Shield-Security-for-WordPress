<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\MeterAnalysis\Component;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ConfigureAttention;

/**
 * A to-do while Configure rates any of its topics Critical or Important. It's critical, and so in Fix now, while any
 * topic is Critical. Its drawer lists the topics and puts each one right.
 */
class ConfigurationIssues extends Base {

	public const SLUG = 'configuration';

	private ?ConfigureAttention $attention;

	public function __construct( ?ConfigureAttention $attention = null ) {
		$this->attention = $attention;
	}

	public function channel() :string {
		return self::CHANNEL_ACTION;
	}

	protected function testIfProtected() :bool {
		return $this->attention()->level() === 'good';
	}

	protected function isCritical() :bool {
		return $this->attention()->level() === 'critical';
	}

	public function title() :string {
		switch ( $this->attention()->level() ) {
			case 'critical':
				return __( 'Critical configuration issues', 'wp-simple-firewall' );
			case 'warning':
				return __( 'Important configuration items', 'wp-simple-firewall' );
			default:
				return __( 'Configuration', 'wp-simple-firewall' );
		}
	}

	public function descProtected() :string {
		return __( 'Nothing in Configure needs attention.', 'wp-simple-firewall' );
	}

	/**
	 * The topics, by name: the Critical ones, then the Important ones as well.
	 */
	public function descUnprotected() :string {
		$labels = [ 'critical' => [], 'warning' => [] ];
		foreach ( $this->attention()->topics() as $topic ) {
			$labels[ $topic[ 'status' ] ][] = $topic[ 'label' ];
		}
		if ( empty( $labels[ 'critical' ] ) && empty( $labels[ 'warning' ] ) ) {
			return '';
		}
		if ( empty( $labels[ 'critical' ] ) || empty( $labels[ 'warning' ] ) ) {
			return wp_sprintf( '%l', \array_merge( $labels[ 'critical' ], $labels[ 'warning' ] ) );
		}
		return sprintf(
			/* translators: %1$s: list of settings rated critical, %2$s: list of settings rated important */
			__( '%1$s. Also important: %2$s', 'wp-simple-firewall' ),
			wp_sprintf( '%l', $labels[ 'critical' ] ),
			wp_sprintf( '%l', $labels[ 'warning' ] )
		);
	}

	private function attention() :ConfigureAttention {
		return $this->attention ??= new ConfigureAttention();
	}
}
