<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\ActionsQueueItemIcons;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * Where a group's vulnerable or abandoned plugins and themes are managed, linked from its heading rather than from each
 * of its rows: the Plugins screen (only the vulnerable ones, for vulnerabilities), and the Themes screen. A group whose
 * items are all ignored still lists them, so it links there too.
 * @phpstan-import-type GroupManagementLink from ActionsQueueGroupsBuilder
 * @phpstan-import-type VulnerabilityItem from ScansVulnerabilitiesBuilder
 */
class ActionsQueueAssetManagementLinks {

	use PluginControllerConsumer;

	/**
	 * @param list<VulnerabilityItem> $items
	 * @return list<GroupManagementLink>
	 */
	public function forAssets( string $definitionKey, array $items ) :array {
		$assetTypes = \array_column( $items, 'asset_type' );
		$icons = new ActionsQueueItemIcons();
		$links = [];
		if ( \in_array( 'plugin', $assetTypes, true ) ) {
			$isVulnerable = $definitionKey === 'vulnerabilities';
			$links[] = [
				'label'      => $isVulnerable
					? __( 'Manage Vulnerable Plugins', 'wp-simple-firewall' )
					: __( 'Manage Plugins', 'wp-simple-firewall' ),
				'href'       => $isVulnerable
					? self::con()->plugin_urls->vulnerablePlugins()
					: Services::WpGeneral()->getAdminUrl_Plugins(),
				'target'     => '_blank',
				'rel'        => 'noopener noreferrer',
				'icon_class' => $icons->iconClassForScanKey( 'plugins' ),
			];
		}
		if ( \in_array( 'theme', $assetTypes, true ) ) {
			$links[] = [
				'label'      => __( 'Manage Themes', 'wp-simple-firewall' ),
				'href'       => Services::WpGeneral()->getAdminUrl_Themes(),
				'target'     => '_blank',
				'rel'        => 'noopener noreferrer',
				'icon_class' => $icons->iconClassForScanKey( 'themes' ),
			];
		}
		return $links;
	}
}
