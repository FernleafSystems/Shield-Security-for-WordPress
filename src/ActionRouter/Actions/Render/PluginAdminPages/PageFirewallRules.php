<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\{
	HitCounts,
	PageData
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas\ZoneComponentConfig;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Component\WebApplicationFirewall;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

/**
 * The firewall rules: what's in force, the last 7 days, and a tab each for the rules, the requests they blocked, and
 * the allows made for them. Each tab is its own address, so it can be linked to.
 */
class PageFirewallRules extends PageModeLandingBase {

	public const SLUG = 'admin_plugin_page_firewall_rules';
	public const TEMPLATE = '/wpadmin/plugin_pages/inner/firewall_rules.twig';

	public const TABS = [ 'rules', 'blocked', 'allows' ];

	/**
	 * The tab this request shows: `fw_tab` in the query, or the Rules tab.
	 */
	public static function currentTab() :string {
		$tab = Services::Request()->query( 'fw_tab' );
		return \in_array( $tab, self::TABS, true ) ? $tab : 'rules';
	}

	protected function getRenderData() :array {
		$con = self::con();
		$data = new PageData();
		$now = Services::Request()->ts();
		$set = $data->set();
		$enabled = $data->isEnabled();
		$killSwitch = $enabled && $data->killSwitch();
		$tab = self::currentTab();

		$status = [];
		if ( $set !== null ) {
			$issuedAt = \strtotime( $set->issuedAt );
			if ( $issuedAt !== false ) {
				$published = wp_date( Services::WpGeneral()->getDateFormat(), $issuedAt );
				$status[] = $data->isDownloaded()
					? \sprintf( __( 'Rules published %s.', 'wp-simple-firewall' ), $published )
					: \sprintf( __( 'Using the built-in rules, published %s.', 'wp-simple-firewall' ), $published );
			}
			$lastCheck = $data->lastDownloadAt();
			if ( $lastCheck > 0 ) {
				$status[] = \sprintf( __( 'Checked for updates %s.', 'wp-simple-firewall' ),
					Timestamp::Relative( $lastCheck ) );
			}
		}
		if ( $enabled && !$data->selfTestPasses() ) {
			$status[] = __( "Rule updates can't be checked on this host, so none are downloaded.", 'wp-simple-firewall' );
		}
		if ( $killSwitch ) {
			$status[] = __( 'Blocking is paused by the Shield team. Rules set to Block or Offense only log.', 'wp-simple-firewall' );
		}
		$status[] = $con->comps->firewall_rules->reportsEnabled()
			? __( 'Reports to the Shield team are on.', 'wp-simple-firewall' )
			: __( 'Reports to the Shield team are off. False positives you report are still sent.', 'wp-simple-firewall' );

		$totals = ( new HitCounts() )->eventTotals( $now );

		if ( !$enabled ) {
			$state = [
				'title'        => __( 'Firewall rules are off', 'wp-simple-firewall' ),
				'pill'         => __( 'Off', 'wp-simple-firewall' ),
				'icon_class'   => 'bi bi-dash-circle',
				'status_class' => '',
			];
		}
		elseif ( $killSwitch ) {
			$state = [
				'title'        => __( 'Firewall rules are logging only', 'wp-simple-firewall' ),
				'pill'         => __( 'Paused', 'wp-simple-firewall' ),
				'icon_class'   => 'bi bi-pause-circle',
				'status_class' => '',
			];
		}
		else {
			$state = [
				'title'        => __( 'Firewall rules are on', 'wp-simple-firewall' ),
				'pill'         => __( 'On', 'wp-simple-firewall' ),
				'icon_class'   => 'bi bi-bricks',
				'status_class' => 'is-good',
			];
		}

		$tabs = [];
		foreach ( [
			'rules'   => [ 'bi bi-list-check', __( 'Rules', 'wp-simple-firewall' ) ],
			'blocked' => [ 'bi bi-slash-circle', __( 'Blocked requests', 'wp-simple-firewall' ) ],
			'allows'  => [ 'bi bi-check2-circle', __( 'Whitelist', 'wp-simple-firewall' ) ],
		] as $key => [ $icon, $label ] ) {
			$tabs[] = [
				'key'        => $key,
				'label'      => $label,
				'icon_class' => $icon,
				'href'       => $con->plugin_urls->firewallRules( $key === 'rules' ? [] : [ 'fw_tab' => $key ] ),
				'is_current' => $key === $tab,
			];
		}

		return \array_replace_recursive( parent::getRenderData(), [
			'strings' => [
				'settings'    => __( 'Settings', 'wp-simple-firewall' ),
				'last_7_days' => __( 'Last 7 days', 'wp-simple-firewall' ),
				'no_rule_set' => __( 'No rule set is available yet.', 'wp-simple-firewall' ),
			],
			'flags'   => [
				'has_set' => $set !== null,
			],
			'vars'    => [
				'tab'      => $tab,
				'state'    => $state,
				'status'   => \implode( ' ', $status ),
				// The firewall rules' own settings, in the settings drawer. Saving reloads the page, so it shows them.
				'settings' => [
					'zone_component_action' => ZoneComponentConfig::SLUG,
					'zone_component_slug'   => WebApplicationFirewall::Slug(),
					'option_keys'           => 'fw_rules_enabled,fw_rules_reports',
					'configure_panel'       => 'attacks:firewall',
					'form_context'          => 'firewall_rules',
				],
				'stats'    => [
					[ 'label' => __( 'blocked', 'wp-simple-firewall' ), 'value' => $totals[ 'block' ] ],
					[ 'label' => __( 'given an offense', 'wp-simple-firewall' ), 'value' => $totals[ 'offense' ] ],
					[ 'label' => __( 'logged', 'wp-simple-firewall' ), 'value' => $totals[ 'log' ] ],
					[
						'label' => __( 'rules hit', 'wp-simple-firewall' ),
						'value' => \count( \array_filter( $data->hits(), fn( array $hits ) => $hits[ 'hits' ] > 0 ) ),
					],
				],
				'tabs'     => [
					'label' => __( 'Firewall rules', 'wp-simple-firewall' ),
					'tabs'  => $tabs,
				],
			],
		] );
	}

	protected function getLandingTitle() :string {
		return __( 'Firewall Rules', 'wp-simple-firewall' );
	}

	protected function getLandingSubtitle() :string {
		return __( 'Choose what each firewall rule does, and fix what it blocks.', 'wp-simple-firewall' );
	}

	protected function getLandingIcon() :string {
		return 'bricks';
	}

	protected function getLandingMode() :string {
		return PluginNavs::MODE_CONFIGURE;
	}

	protected function hasOperatorModeParent() :bool {
		return true;
	}
}
