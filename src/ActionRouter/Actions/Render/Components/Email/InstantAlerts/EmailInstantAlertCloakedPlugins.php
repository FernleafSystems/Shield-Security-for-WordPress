<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts;

class EmailInstantAlertCloakedPlugins extends EmailSecurityAlert {

	public const SLUG = 'email_instant_alert_cloaked_plugins';
	protected const OPTION = 'instant_alert_hidden_plugins';

	protected function buildAlert( array $data ) :array {
		$plugins = $data[ 'hidden_plugins' ];
		$lines = [];
		foreach ( $plugins as $plugin ) {
			$lines[] = $this->alertLine( __( 'Plugin', 'wp-simple-firewall' ), $plugin[ 'name' ] );
			$lines[] = $this->alertLine( __( 'File path', 'wp-simple-firewall' ), $plugin[ 'location' ], self::LINE_STYLE_CODE );
		}
		$count = \count( $plugins );
		$name = $count === 1 ? $this->displayText( $plugins[ 0 ][ 'name' ] ) : '';
		return [
			/* translators: %s: plugin name */
			'subject'    => $count === 1 ? sprintf( __( 'Hidden plugin detected — %s', 'wp-simple-firewall' ), $name ) : null,
			'category'   => _n( 'Hidden plugin', 'Hidden plugins', $count, 'wp-simple-firewall' ),
			'title'      => $count === 1
				? sprintf(
					/* translators: %s: name of a plugin missing from the WordPress plugins list. */
					__( 'WordPress isn’t listing %s', 'wp-simple-firewall' ),
					$name
				)
				: sprintf(
					/* translators: %s: number of plugins missing from the WordPress list */
					_n( 'WordPress isn’t listing %s plugin', 'WordPress isn’t listing %s plugins', $count, 'wp-simple-firewall' ),
					$count
				),
			'intro'      => _n( 'Check whether this plugin belongs on your site.', 'Check whether these plugins belong on your site.', $count, 'wp-simple-firewall' ),
			'lines'      => $lines,
			'review'     => __( 'Review hidden plugins', 'wp-simple-firewall' ),
			'review_url' => self::con()->plugin_urls->actionsQueueScans(),
			'note'       => __( 'Check with your site administrator before removing a plugin you don’t recognise.', 'wp-simple-firewall' ),
		];
	}
}
