<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\Report\Changes;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\ActivityLogs\LogRecord;

class ZoneReportWordpress extends BaseZoneReport {

	protected function buildSummaryLinesForLog( LogRecord $log ) :array {
		switch ( $log->event_slug ) {
			case 'core_updated':
				/* translators: %1$s: old version, %2$s: new version */
				$text = sprintf( __( 'Core Upgraded: %1$s -> %2$s', 'wp-simple-firewall' ),
					$log->meta_data[ 'from' ] ?? __( 'missing data', 'wp-simple-firewall' ),
					$log->meta_data[ 'to' ] ?? __( 'missing data', 'wp-simple-firewall' ) );
				break;
			case 'core_reinstalled':
				/* translators: %s: WordPress version number */
				$text = sprintf( __( 'Core Reinstalled: v%s', 'wp-simple-firewall' ),
					$log->meta_data[ 'version' ] ?? __( 'missing data', 'wp-simple-firewall' ) );
				break;
			case 'permalinks_structure':
				/* translators: %1$s: previous permalink structure, %2$s: new permalink structure. */
				$text = sprintf( __( 'Permalinks changed: %1$s -> %2$s', 'wp-simple-firewall' ),
					$log->meta_data[ 'from' ] ?? __( 'missing data', 'wp-simple-firewall' ),
					$log->meta_data[ 'to' ] ?? __( 'missing data', 'wp-simple-firewall' )
				);
				break;
			case 'wp_option_admin_email':
				/* translators: %1$s: previous site email address, %2$s: new site email address. */
				$text = sprintf( __( 'Site email changed: %1$s -> %2$s', 'wp-simple-firewall' ),
					$log->meta_data[ 'from' ] ?? __( 'missing data', 'wp-simple-firewall' ),
					$log->meta_data[ 'to' ] ?? __( 'missing data', 'wp-simple-firewall' )
				);
				break;
			case 'wp_option_blogname':
				/* translators: %1$s: previous site title, %2$s: new site title. */
				$text = sprintf( __( 'Title changed: %1$s -> %2$s', 'wp-simple-firewall' ),
					$log->meta_data[ 'from' ] ?? __( 'missing data', 'wp-simple-firewall' ),
					$log->meta_data[ 'to' ] ?? __( 'missing data', 'wp-simple-firewall' )
				);
				break;
			case 'wp_option_blogdescription':
				/* translators: %1$s: previous site tagline, %2$s: new site tagline. */
				$text = sprintf( __( 'Tagline changed: %1$s -> %2$s', 'wp-simple-firewall' ),
					$log->meta_data[ 'from' ] ?? __( 'missing data', 'wp-simple-firewall' ),
					$log->meta_data[ 'to' ] ?? __( 'missing data', 'wp-simple-firewall' )
				);
				break;
			case 'wp_option_home':
				/* translators: %1$s: previous home URL, %2$s: new home URL. */
				$text = sprintf( __( 'Home URL changed: %1$s -> %2$s', 'wp-simple-firewall' ),
					$log->meta_data[ 'from' ] ?? __( 'missing data', 'wp-simple-firewall' ),
					$log->meta_data[ 'to' ] ?? __( 'missing data', 'wp-simple-firewall' )
				);
				break;
			case 'wp_option_siteurl':
				/* translators: %1$s: previous WordPress site URL, %2$s: new WordPress site URL. */
				$text = sprintf( __( 'Site URL changed: %1$s -> %2$s', 'wp-simple-firewall' ),
					$log->meta_data[ 'from' ] ?? __( 'missing data', 'wp-simple-firewall' ),
					$log->meta_data[ 'to' ] ?? __( 'missing data', 'wp-simple-firewall' )
				);
				break;
			case 'wp_option_default_role':
				/* translators: %1$s: previous default user role, %2$s: new default user role. */
				$text = sprintf( __( 'Default user role changed: %1$s -> %2$s', 'wp-simple-firewall' ),
					$log->meta_data[ 'from' ] ?? __( 'missing data', 'wp-simple-firewall' ),
					$log->meta_data[ 'to' ] ?? __( 'missing data', 'wp-simple-firewall' )
				);
				break;
			case 'wp_option_users_can_register':
				/* translators: %1$s: previous registration setting, %2$s: new registration setting. */
				$text = sprintf( __( 'Anyone can register changed: %1$s -> %2$s', 'wp-simple-firewall' ),
					$log->meta_data[ 'from' ] ?? __( 'missing data', 'wp-simple-firewall' ),
					$log->meta_data[ 'to' ] ?? __( 'missing data', 'wp-simple-firewall' )
				);
				break;
			default:
				return parent::buildSummaryLinesForLog( $log );
		}
		return [ (string)$text ];
	}

	public function getZoneName() :string {
		return __( 'WordPress', 'wp-simple-firewall' );
	}

	protected function getLoadLogsWheres() :array {
		return [
			sprintf( "(`log`.`event_slug` IN ('%s') OR `log`.`event_slug` LIKE 'wp_option_%%')", \implode( "','", [
				'core_updated',
				'core_reinstalled',
				'permalinks_structure',
			] ) ),
		];
	}

	protected function getNameForLog( LogRecord $log ) :string {
		return [
				   'core_updated'                 => __( 'WordPress Upgraded', 'wp-simple-firewall' ),
				   'core_reinstalled'             => __( 'WordPress Reinstalled', 'wp-simple-firewall' ),
				   'permalinks_structure'         => __( 'Permalinks', 'wp-simple-firewall' ),
				   'wp_option_admin_email'        => __( 'Site Admin Email', 'wp-simple-firewall' ),
				   'wp_option_blogname'           => __( 'Site Title', 'wp-simple-firewall' ),
				   'wp_option_blogdescription'    => __( 'Site Tagline', 'wp-simple-firewall' ),
				   'wp_option_home'               => __( 'Home URL', 'wp-simple-firewall' ),
				   'wp_option_siteurl'            => __( 'Site URL', 'wp-simple-firewall' ),
				   'wp_option_default_role'       => __( 'Default User Role', 'wp-simple-firewall' ),
				   'wp_option_users_can_register' => __( 'Anyone Can Register', 'wp-simple-firewall' ),
			   ][ $log->event_slug ] ?? parent::getNameForLog( $log );
	}

	protected function getUniqFromLog( LogRecord $log ) :string {
		return $log->event_slug;
	}
}
