<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

class HighValueEvents {

	use PluginControllerConsumer;

	/**
	 * @return string[]
	 */
	public function forDashboardTicker() :array {
		return $this->existing( \array_merge( $this->siteChanges(), [
			'login_block',
			'ip_offense',
			'ip_blocked',
			'ip_block_auto',
			'firewall_block',
		] ) );
	}

	/**
	 * Changes to the site itself, kept for the longest retention. Blocks and offences come in volume on an attacked
	 * site, so they keep their level's retention instead.
	 * @return string[]
	 */
	public function forRetention() :array {
		return $this->existing( $this->siteChanges() );
	}

	private function siteChanges() :array {
		return [
			'plugin_upgraded',
			'plugin_activated',
			'plugin_deactivated',
			'plugin_installed',
			'plugin_uninstalled',
			'theme_upgraded',
			'theme_activated',
			'theme_installed',
			'theme_uninstalled',
			'core_updated',
		];
	}

	/**
	 * @return string[]
	 */
	private function existing( array $slugs ) :array {
		return \array_values( \array_filter(
			\array_unique( $slugs ),
			fn( string $slug ) => self::con()->comps->events->eventExists( $slug )
		) );
	}
}
