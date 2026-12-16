<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin;

class ActionsQueueItemIcons {

	private const ICON_TOKEN_CLASSES = [
		'archive'                 => 'bi bi-archive-fill',
		'brush'                   => 'bi bi-palette-fill',
		'bug'                     => 'bi bi-bug-fill',
		'code-slash'              => 'bi bi-code-slash',
		'database-fill-lock'      => 'bi bi-database-fill-lock',
		'envelope'                => 'bi bi-envelope-fill',
		'eye-slash-fill'          => 'bi bi-eye-slash-fill',
		'file-lock2'              => 'bi bi-file-lock2-fill',
		'folder2-open'            => 'bi bi-folder2-open',
		'hourglass-split'         => 'bi bi-hourglass-split',
		'key-fill'                => 'bi bi-key-fill',
		'person-fill-exclamation' => 'bi bi-person-fill-exclamation',
		'person-fill-lock'        => 'bi bi-person-fill-lock',
		'plug'                    => 'bi bi-plug-fill',
		'shield-exclamation'      => 'bi bi-shield-exclamation',
		'shield-fill'             => 'bi bi-shield-fill',
		'shield-lock-fill'        => 'bi bi-shield-lock-fill',
		'sliders'                 => 'bi bi-sliders',
		'wordpress'               => 'bi bi-wordpress',
		'wrench'                  => 'bi bi-wrench',
	];

	private const SCAN_ICONS = [
		'wordpress'       => 'wordpress',
		'wpcontent'       => 'folder2-open',
		'plugins'         => 'plug',
		'themes'          => 'brush',
		'vulnerabilities' => 'shield-exclamation',
		'abandoned'       => 'archive',
		'hidden_plugins'  => 'eye-slash-fill',
		'malware'         => 'bug',
		'file_locker'     => 'file-lock2',
	];

	private const SCAN_ROW_ICON_OVERRIDES = [
		'vulnerable_assets' => 'shield-exclamation',
		'abandoned'         => 'archive',
	];

	/**
	 * The queue's own icon follows its most severe item: an alert for anything critical, a ticked shield when
	 * there's nothing to do, and otherwise a to-do list, as everything that isn't critical is a to-do.
	 */
	private const QUEUE_STATUS_ICON_CLASSES = [
		'critical' => 'bi bi-exclamation-triangle-fill',
		'good'     => 'bi bi-shield-fill-check',
	];

	private const QUEUE_TODO_ICON_CLASS = 'bi bi-clipboard-check-fill';

	private const MAINTENANCE_ICONS = [
		'maintenance_shield'     => 'shield-fill',
		'scans_blocked'          => 'hourglass-split',
		'report_email'           => 'envelope',
		'configuration'          => 'sliders',
		'wp_updates'             => 'wordpress',
		'default_admin_user'     => 'person-fill-exclamation',
		'admin_two_factor'       => 'person-fill-lock',
		'wp_plugins_updates'     => 'plug',
		'wp_plugins_inactive'    => 'plug',
		'wp_themes_updates'      => 'brush',
		'wp_themes_inactive'     => 'brush',
		'system_ssl_certificate' => 'shield-lock-fill',
		'system_php_version'     => 'code-slash',
		'system_lib_openssl'     => 'key-fill',
		'wp_db_password'         => 'database-fill-lock',
	];

	public function iconClassForQueueStatus( string $status ) :string {
		return self::QUEUE_STATUS_ICON_CLASSES[ $status ] ?? self::QUEUE_TODO_ICON_CLASS;
	}

	public function iconClassForKey( string $key ) :string {
		return $this->iconClassForIcon( $this->iconForKey( $key ) );
	}

	public function iconClassForScanKey( string $scanKey ) :string {
		return $this->iconClassForIcon( $this->iconForScanKey( $scanKey ) );
	}

	public function iconForKey( string $key ) :string {
		if ( isset( self::SCAN_ICONS[ $key ] ) ) {
			return $this->iconForScanKey( $key );
		}

		$scanDefinition = PluginNavs::actionsQueueScanDefinitionForSummaryKey( $key );
		if ( $scanDefinition !== null ) {
			return self::SCAN_ROW_ICON_OVERRIDES[ $key ] ?? $this->iconForScanKey( $scanDefinition[ 'slug' ] );
		}

		return self::MAINTENANCE_ICONS[ $key ] ?? 'wrench';
	}

	public function iconForScanKey( string $scanKey ) :string {
		return self::SCAN_ICONS[ $scanKey ] ?? 'wrench';
	}

	private function iconClassForIcon( string $icon ) :string {
		return self::ICON_TOKEN_CLASSES[ $icon ] ?? 'bi bi-wrench';
	}
}
