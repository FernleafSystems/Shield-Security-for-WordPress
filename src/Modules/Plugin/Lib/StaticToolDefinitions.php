<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\CommonDisplayStrings;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

class StaticToolDefinitions {

	use PluginControllerConsumer;

	/**
	 * A tool links to its page, at its nav and subnav, unless it has a link of its own (href). The setup guide has:
	 * it opens over Configure, and isn't a page to be on. A tool's search_tokens are untranslated English keywords
	 * that match on a site in any language, so they repeat words from its label and aliases on purpose.
	 * @return list<array{
	 *   id:string,
	 *   title:string,
	 *   icon:string,
	 *   nav:string,
	 *   subnav:string,
	 *   href?:string,
	 *   modes:list<string>,
	 *   search_text?:string,
	 *   search_tokens?:string,
	 *   show_in_search?:bool
	 * }>
	 */
	public static function all() :array {
		return [
			[
				'id'           => 'tool_scan_run',
				'title'        => __( 'Run Manual Scan', 'wp-simple-firewall' ),
				'icon'         => 'play-circle',
				'nav'          => PluginNavs::NAV_SCANS,
				'subnav'       => PluginNavs::SUBNAV_SCANS_RUN,
				'modes'        => [ PluginNavs::MODE_ACTIONS ],
				'search_text'  => __( 'Run A File Scan', 'wp-simple-firewall' ),
				'search_tokens'=> 'scan run file modified hacked missing core wordpress plugins themes malware',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_ip_manager',
				'title'        => __( 'Bots & IP Rules', 'wp-simple-firewall' ),
				'icon'         => 'diagram-3',
				'nav'          => PluginNavs::NAV_IPS,
				'subnav'       => PluginNavs::SUBNAV_IPS_RULES,
				'modes'        => [ PluginNavs::MODE_INVESTIGATE ],
				'search_text'  => __( 'Manage IP Rules', 'wp-simple-firewall' ),
				'search_tokens'=> 'ip address analyse analysis rule manager block black white list bypass crowdsec table',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_activity_log',
				'title'        => __( 'WP Activity Log', 'wp-simple-firewall' ),
				'icon'         => 'person-lines-fill',
				'nav'          => PluginNavs::NAV_ACTIVITY,
				'subnav'       => PluginNavs::SUBNAV_LOGS,
				'modes'        => [ PluginNavs::MODE_INVESTIGATE ],
				'search_text'  => __( 'View User Activity Log', 'wp-simple-firewall' ),
				'search_tokens'=> 'audit trail activity log table review',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_traffic_log',
				'title'        => CommonDisplayStrings::get( 'web_request_log_label' ),
				'icon'         => 'globe',
				'nav'          => PluginNavs::NAV_TRAFFIC,
				'subnav'       => PluginNavs::SUBNAV_LOGS,
				'modes'        => [ PluginNavs::MODE_INVESTIGATE ],
				'search_text'  => __( 'View Traffic and Request Log', 'wp-simple-firewall' ),
				'search_tokens'=> 'log table traffic request bots review',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_sessions',
				'title'        => __( 'User Sessions', 'wp-simple-firewall' ),
				'icon'         => 'person-badge',
				'nav'          => PluginNavs::NAV_ACTIVITY,
				'subnav'       => PluginNavs::SUBNAV_ACTIVITY_SESSIONS,
				'modes'        => [ PluginNavs::MODE_INVESTIGATE ],
				'search_text'  => __( 'View User Sessions', 'wp-simple-firewall' ),
				'search_tokens'=> 'user session expire discard logout',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_firewall_rules',
				'title'        => __( 'Firewall Rules', 'wp-simple-firewall' ),
				'icon'         => 'bricks',
				'nav'          => PluginNavs::NAV_RULES,
				'subnav'       => PluginNavs::SUBNAV_RULES_FIREWALL,
				'modes'        => [ PluginNavs::MODE_CONFIGURE ],
				'search_tokens'=> 'firewall waf rules blocked requests allow false positive',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_rules_manage',
				'title'        => __( 'Custom Rules Manager', 'wp-simple-firewall' ),
				'icon'         => 'node-plus-fill',
				'nav'          => PluginNavs::NAV_RULES,
				'subnav'       => PluginNavs::SUBNAV_RULES_MANAGE,
				'modes'        => [ PluginNavs::MODE_CONFIGURE ],
				'search_tokens'=> 'custom rule conditions responses',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_rules_build',
				'title'        => __( 'New Custom Rule', 'wp-simple-firewall' ),
				'icon'         => 'plus-circle',
				'nav'          => PluginNavs::NAV_RULES,
				'subnav'       => PluginNavs::SUBNAV_RULES_BUILD,
				'modes'        => [ PluginNavs::MODE_CONFIGURE ],
			],
			[
				'id'           => 'tool_lockdown',
				'title'        => __( 'Site Lockdown', 'wp-simple-firewall' ),
				'icon'         => 'lock-fill',
				'nav'          => PluginNavs::NAV_TOOLS,
				'subnav'       => PluginNavs::SUBNAV_TOOLS_BLOCKDOWN,
				'modes'        => [ PluginNavs::MODE_CONFIGURE ],
				'search_tokens'=> 'lockdown lock site block everyone',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_importexport',
				'title'        => __( 'Import / Export', 'wp-simple-firewall' ),
				'icon'         => 'arrow-left-right',
				'nav'          => PluginNavs::NAV_TOOLS,
				'subnav'       => PluginNavs::SUBNAV_TOOLS_IMPORT,
				'modes'        => [ PluginNavs::MODE_CONFIGURE ],
				'search_text'  => __( 'Import / Export Settings', 'wp-simple-firewall' ),
				'search_tokens'=> 'sync import export transfer download settings configuration options slave master network',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_whitelabel',
				'title'        => __( 'White Label', 'wp-simple-firewall' ),
				'icon'         => 'palette',
				'nav'          => PluginNavs::NAV_TOOLS,
				'subnav'       => PluginNavs::SUBNAV_TOOLS_WHITELABEL,
				'modes'        => [ PluginNavs::MODE_CONFIGURE ],
				'search_tokens'=> 'white label brand name logo',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_loginhide',
				'title'        => __( 'Hide Login', 'wp-simple-firewall' ),
				'icon'         => 'person-lock',
				'nav'          => PluginNavs::NAV_TOOLS,
				'subnav'       => PluginNavs::SUBNAV_TOOLS_LOGINHIDE,
				'modes'        => [ PluginNavs::MODE_CONFIGURE ],
				'search_tokens'=> 'hide login page wp-login rename url address',
				'show_in_search' => true,
			],
			[
				// Not in search: it's listed only where linking is switched on.
				'id'           => 'tool_central',
				'title'        => __( 'Shield Central', 'wp-simple-firewall' ),
				'icon'         => 'link-45deg',
				'nav'          => PluginNavs::NAV_TOOLS,
				'subnav'       => PluginNavs::SUBNAV_TOOLS_CENTRAL,
				'modes'        => [ PluginNavs::MODE_CONFIGURE ],
			],
			[
				'id'           => 'tool_guidedsetup',
				// Named as the guide it opens is named everywhere else.
				'title'        => __( 'Setup Guide', 'wp-simple-firewall' ),
				'icon'         => 'compass',
				'nav'          => PluginNavs::NAV_ZONES,
				'subnav'       => PluginNavs::SUBNAV_ZONES_OVERVIEW,
				'href'         => self::con()->plugin_urls->setupGuide(),
				'modes'        => [ PluginNavs::MODE_CONFIGURE ],
				'search_text'  => __( 'Open the Setup Guide', 'wp-simple-firewall' ),
				'search_tokens'=> 'setup guide wizard',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_debug',
				'title'        => __( 'Debug Info', 'wp-simple-firewall' ),
				'icon'         => 'bug',
				'nav'          => PluginNavs::NAV_TOOLS,
				'subnav'       => PluginNavs::SUBNAV_TOOLS_DEBUG,
				'modes'        => [ PluginNavs::MODE_CONFIGURE ],
				'search_text'  => __( 'View Debug Info', 'wp-simple-firewall' ),
				'search_tokens'=> 'debug info help',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_license',
				'title'        => __( 'License', 'wp-simple-firewall' ),
				'icon'         => 'award',
				'nav'          => PluginNavs::NAV_LICENSE,
				'subnav'       => PluginNavs::SUBNAV_LICENSE_CHECK,
				'modes'        => [],
				'search_tokens'=> 'pro license shieldpro upgrade buy purchase pricing',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_overview',
				'title'        => __( 'Overview', 'wp-simple-firewall' ),
				'icon'         => 'speedometer',
				'nav'          => PluginNavs::NAV_DASHBOARD,
				'subnav'       => PluginNavs::SUBNAV_DASHBOARD_OVERVIEW,
				'modes'        => [],
				'search_text'  => __( 'My Security Overview', 'wp-simple-firewall' ),
				'search_tokens'=> 'overview grade charts performance dashboard summary',
				'show_in_search' => true,
			],
			[
				'id'           => 'tool_reports',
				'title'        => __( 'Reports', 'wp-simple-firewall' ),
				'icon'         => PluginNavs::modeIcon( PluginNavs::MODE_REPORTS ),
				'nav'          => PluginNavs::NAV_REPORTS,
				'subnav'       => PluginNavs::SUBNAV_REPORTS_OVERVIEW,
				'modes'        => [],
				'search_tokens'=> 'report alert',
				'show_in_search' => true,
			],
		];
	}

	/**
	 * @return list<array{
	 *   id:string,
	 *   title:string,
	 *   icon:string,
	 *   nav:string,
	 *   subnav:string,
	 *   href?:string,
	 *   modes:list<string>,
	 *   search_text?:string,
	 *   search_tokens?:string,
	 *   show_in_search?:bool
	 * }>
	 */
	public static function forMode( string $mode ) :array {
		return \array_values( \array_filter(
			self::all(),
			static fn( array $definition ) :bool => \in_array( $mode, $definition[ 'modes' ], true )
		) );
	}

	/**
	 * @return list<array{
	 *   id:string,
	 *   title:string,
	 *   icon:string,
	 *   nav:string,
	 *   subnav:string,
	 *   href?:string,
	 *   modes:list<string>,
	 *   search_text?:string,
	 *   search_tokens?:string,
	 *   show_in_search?:bool
	 * }>
	 */
	public static function forSearch() :array {
		return \array_values( \array_filter(
			self::all(),
			static fn( array $definition ) :bool => (bool)( $definition[ 'show_in_search' ] ?? false )
		) );
	}
}
