<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email\InstantAlerts;

class EmailInstantAlertFileLocker extends EmailSecurityAlert {

	public const SLUG = 'email_instant_alert_filelocker';
	protected const OPTION = 'instant_alert_filelocker';

	protected function buildAlert( array $data ) :array {
		$labels = [
			'wpconfig'        => __( 'Configuration', 'wp-simple-firewall' ),
			'theme_functions' => __( 'Theme functions', 'wp-simple-firewall' ),
			'root_htaccess'   => __( 'Root .htaccess', 'wp-simple-firewall' ),
			'root_index'      => __( 'Root index.php', 'wp-simple-firewall' ),
			'root_webconfig'  => __( 'Root Web.config', 'wp-simple-firewall' ),
		];
		$lines = [];
		foreach ( $data[ 'filelocker' ] as $type => $path ) {
			$lines[] = $this->alertLine( $labels[ $type ] ?? __( 'Protected file', 'wp-simple-firewall' ), $path, self::LINE_STYLE_CODE );
		}
		$count = \count( $lines );
		return [
			'category'   => __( 'File Locker', 'wp-simple-firewall' ),
			/* translators: %s: number of protected files */
			'title'      => sprintf( _n( '%s protected file changed', '%s protected files changed', $count, 'wp-simple-firewall' ), $count ),
			'intro'      => __( 'Check these changes against your recent site updates before accepting them.', 'wp-simple-firewall' ),
			'lines'      => $lines,
			'review'     => __( 'Review file changes', 'wp-simple-firewall' ),
			'review_url' => self::con()->plugin_urls->actionsQueueScans(),
		];
	}
}
