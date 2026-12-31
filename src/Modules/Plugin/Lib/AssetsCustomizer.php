<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\{
	ActionData,
	Actions
};
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	InvestigateTabs,
	PageFirewallRules
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin\FixButton;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor\{
	EmailDeliveryVerificationDialog,
	EmailDeliveryVerifiedDialog
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\FirewallRules\{
	ForAllows,
	ForBlocked,
	ForRules
};
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\{
	ForActivityLog,
	ForImportExportSites,
	ForIpRules,
	ForReports,
	ForSecurityRules,
	ForSessions,
	ForTraffic
};
use FernleafSystems\Wordpress\Services\Services;

class AssetsCustomizer {

	use ExecOnce;
	use PluginControllerConsumer;

	private string $hook = '';

	private array $handles = [];

	protected function canRun() :bool {
		return !Services::WpGeneral()->isAjax();
	}

	protected function run() {
		add_filter( 'shield/custom_localisations', function ( $locals, $hook = '', $handles = [] ) {
			return $this->buildCustomLocalisations( $locals, $hook, $handles );
		}, 10, 3 );
	}

	private function buildCustomLocalisations( $locals, $hook = '', $handles = [] ) :array {
		$this->hook = \is_string( $hook ) ? $hook : '';
		$this->handles = $this->normalizeStringList( $handles );
		return \array_merge( $this->normalizeLocalisations( $locals ), $this->buildForComponents() );
	}

	private function buildForComponents() :array {
		$data = [];

		$all = $this->components();
		foreach ( $this->handles as $handle ) {
			$components = \array_filter( $all,
				fn( array $c ) => \in_array( $handle, $c[ 'handles' ] ) && ( !isset( $c[ 'required' ] ) || $c[ 'required' ] )
			);

			if ( !empty( $components ) && empty( $data[ $handle ] ) ) {
				$data[ $handle ] = [
					$handle,
					'shield_vars_'.$handle,
					[
						'strings' => [
							'are_you_sure'         => __( 'Are you sure?', 'wp-simple-firewall' ),
							'absolutely_sure'      => __( 'Are you absolutely sure?', 'wp-simple-firewall' ),
							'back'                 => __( 'Back', 'wp-simple-firewall' ),
							'cancel'               => __( 'Cancel', 'wp-simple-firewall' ),
							'close'                => __( 'Close', 'wp-simple-firewall' ),
							'confirm'              => __( 'Confirm', 'wp-simple-firewall' ),
							'dialog_alert_title'   => __( 'Notice', 'wp-simple-firewall' ),
							'dialog_confirm_title' => __( 'Confirm Action', 'wp-simple-firewall' ),
							'dialog_prompt_title'  => __( 'Information Required', 'wp-simple-firewall' ),
							'request_failed'       => __( 'Request Failed', 'wp-simple-firewall' ),
							'table_loading'        => __( 'Loading table data.', 'wp-simple-firewall' ),
							'scan_repair_limit_exceeded' => __( "Sorry, this tool isn't designed for such large repairs. We recommend completely removing and reinstalling the item.", 'wp-simple-firewall' ),
						],
						'comps'   => $this->buildComponentData( $components ),
					]
				];
			}
		}

		return $data;
	}

	private function components() :array {
		$con = self::con();
		// Disposable-site prototype. A configured site must never fall back to loading Help Scout.
		$useLocalBeacon = \defined( 'SHIELD_BEACON_DOCS_ORIGIN' );
		$components = apply_filters( 'shield/custom_localisations/components', [
			'badge'            => [
				'key'     => 'badge',
				'handles' => [
					'badge',
				],
				'data'    => fn() => [
					'ajax' => [
						'plugin_badge_close' => ActionData::Build( Actions\PluginBadgeClose::class ),
					],
				],
			],
			'blockdown'        => [
				'key'     => 'blockdown',
				'handles' => [
					'main',
				],
				'data'    => fn() => [
					'ajax' => [
						Actions\BlockdownFormSubmit::SLUG        => ActionData::Build( Actions\BlockdownFormSubmit::class ),
						Actions\BlockdownDisableFormSubmit::SLUG => ActionData::Build( Actions\BlockdownDisableFormSubmit::class ),
					],
				],
			],
			'reports_trends'   => [
				'key'      => 'reports_trends',
				'handles' => [
					'main',
				],
				'data'    => fn() => [
					'ajax'    => [
						'render_chart' => ActionData::Build( Actions\ReportingChartTrends::class ),
					],
					'strings' => Components\Reports\ChartsTrends::clientStrings(),
				],
			],
			'dashboard_live_monitor' => [
				'key'      => 'dashboard_live_monitor',
				'required' => PluginNavs::IsNavs( PluginNavs::NAV_DASHBOARD, PluginNavs::SUBNAV_DASHBOARD_OVERVIEW ),
				'handles'  => [
					'main',
				],
				'data'     => [
					'ajax' => [
						'batch_requests' => ActionData::Build( Actions\AjaxBatchRequests::class ),
						'set_state'      => ActionData::Build( Actions\DashboardLiveMonitorSetState::class ),
						'render_ticker'  => ActionData::BuildAjaxRender( Components\Widgets\DashboardLiveMonitorTicker::class, [ 'limit' => 12 ] ),
						'render_traffic' => ActionData::BuildAjaxRender( Components\Traffic\TrafficLiveLogs::class, [ 'limit' => 12 ] ),
					],
					'vars' => [
						'poll_interval_ms' => 5000,
						'max_polls'        => 17280,
					],
				],
			],
			'dashboard_widget' => [
				'key'     => 'dashboard_widget',
				'handles' => [
					'wpadmin',
				],
				'data'    => [
					'ajax'    => [
						'render' => ActionData::BuildAjaxRender( Components\Widgets\WpDashboardSummary::class ),
					],
					'strings' => [
						'load_failed' => __( 'There was a problem loading the content.', 'wp-simple-firewall' ),
					],
				],
			],
			'central_link'     => [
				'key'      => 'central_link',
				'required' => PluginNavs::IsNavs( PluginNavs::NAV_TOOLS, PluginNavs::SUBNAV_TOOLS_CENTRAL ),
				'handles'  => [
					'main',
				],
				'data'     => fn() => [
					'ajax' => [
						Actions\ShieldCentralCreatePairingToken::SLUG => ActionData::Build( Actions\ShieldCentralCreatePairingToken::class ),
					],
				],
			],
			'debug_tools'      => [
				'key'     => 'debug_tools',
				'handles' => [
					'main',
				],
				'data'    => fn() => [
					'ajax' => [
						Actions\ToolPurgeProviderIPs::SLUG => ActionData::Build( Actions\ToolPurgeProviderIPs::class ),
					],
				],
			],
			'email_delivery_verify' => [
				'key'      => 'email_delivery_verify',
				'required' => ( new EmailDeliveryVerificationDialog() )->isRequired(),
				'handles'  => [
					'main',
				],
				'data'     => fn() => ( new EmailDeliveryVerificationDialog() )->build(),
			],
			'email_delivery_verified' => [
				'key'      => 'email_delivery_verified',
				'required' => ( new EmailDeliveryVerifiedDialog() )->isRequired(),
				'handles'  => [
					'main',
				],
				'data'     => fn() => ( new EmailDeliveryVerifiedDialog() )->build(),
			],
			'file_locker'      => [
				'key'     => 'file_locker',
				'handles' => [
					'main',
				],
				'data'    => fn() => [
					'ajax' => [
						'file_action' => ActionData::Build( Actions\ScansFileLockerAction::class ),
					],
				],
			],
			'helpscout'        => [
				'key'      => 'helpscout',
				'required' => !$useLocalBeacon,
				'handles'  => [
					'main',
				],
				'data'     => [
					'beacon_id' => $con->isPremiumActive() ? 'db2ff886-2329-4029-9452-44587df92c8c' : 'aded6929-af83-452d-993f-a60c03b46568',
					'visible'   => $con->isPluginAdminPageRequest()
				],
			],
			'markdesk'         => [
				'key'      => 'markdesk',
				'handles'  => [ 'main' ],
				'required' => $useLocalBeacon && $con->isPluginAdminPageRequest() && !$con->labels->is_whitelabelled,
				'data'     => fn() => [
					'origin'  => \constant( 'SHIELD_BEACON_DOCS_ORIGIN' ),
					'suggestions' => $this->beaconSuggestions(),
					'ajax'    => $con->isPremiumActive() && $con->getMeetsBasePermissions()
						? ActionData::Build( Actions\BeaconContact::class ) : null,
					'contact' => $con->isPremiumActive() ? 'https://getshieldsecurity.com/support/' : 'https://wordpress.org/support/plugin/wp-simple-firewall/',
					'strings' => [
						'title'       => __( 'Shield Security Help', 'wp-simple-firewall' ),
						'help'        => __( 'Help', 'wp-simple-firewall' ),
						'question'    => __( 'How can we help?', 'wp-simple-firewall' ),
						'clear'       => __( 'Clear search', 'wp-simple-firewall' ),
						'results'     => __( 'Search results', 'wp-simple-firewall' ),
						'open_docs'   => __( 'Open in docs', 'wp-simple-firewall' ),
						'enlarge'     => __( 'Enlarge', 'wp-simple-firewall' ),
						'fit'         => __( 'Fit image', 'wp-simple-firewall' ),
						'close_image' => __( 'Close image', 'wp-simple-firewall' ),
						'contact'     => $con->isPremiumActive() ? __( 'Contact ShieldPRO', 'wp-simple-firewall' ) : __( 'WordPress support forum', 'wp-simple-firewall' ),
						'back_article' => __( 'Back to article', 'wp-simple-firewall' ),
						'back_answers' => __( 'Back to answers', 'wp-simple-firewall' ),
						'describe'    => __( 'Describe what you expected, what happened and how to reproduce it.', 'wp-simple-firewall' ),
						'subject_hint' => __( 'What do you need help with?', 'wp-simple-firewall' ),
						'message_hint' => __( 'Include the steps you tried.', 'wp-simple-firewall' ),
						'email'       => __( 'Registered ShieldPRO email', 'wp-simple-firewall' ),
						'subject'     => __( 'Subject', 'wp-simple-firewall' ),
						'message'     => __( 'Message', 'wp-simple-firewall' ),
						'send'        => __( 'Send message', 'wp-simple-firewall' ),
						'sending'     => __( 'Sending…', 'wp-simple-firewall' ),
						'sent'        => __( 'Your site’s mailer accepted your message. Delivery to support is still unconfirmed.', 'wp-simple-firewall' ),
						'another'     => __( 'Send another message', 'wp-simple-firewall' ),
						'send_error'  => __( 'We couldn’t confirm sending. Check your details and try again, or contact support on our website.', 'wp-simple-firewall' ),
						'session_error' => __( 'Your WordPress session changed or expired. Your message wasn’t sent. Copy it before reloading the page and signing in again.', 'wp-simple-firewall' ),
						'support'     => __( 'Open ShieldPRO support', 'wp-simple-firewall' ),
						'search'      => __( 'Search Shield docs', 'wp-simple-firewall' ),
						'loading'     => __( 'Loading...', 'wp-simple-firewall' ),
						'no_results'  => __( 'No matching articles. Try fewer words.', 'wp-simple-firewall' ),
						'unavailable' => __( 'Help is temporarily unavailable. Please try again.', 'wp-simple-firewall' ),
						'unmapped'    => __( 'No article is linked to this setting. Search for answers instead.', 'wp-simple-firewall' ),
						'retry'       => __( 'Try again', 'wp-simple-firewall' ),
					],
				],
			],
			'import'           => [
				'key'     => 'import',
				'handles' => [
					'main',
				],
				'data'    => fn() => [
					'ajax' => [
						'disconnect_master'     => ActionData::Build( Actions\PluginImportExport_DisconnectMaster::class ),
						'import_from_site'       => ActionData::Build( Actions\PluginImportFromSite::class ),
						'network_invite_accept'  => ActionData::Build( Actions\ImportExportNetworkInviteAccept::class ),
						'network_invite_reject'  => ActionData::Build( Actions\ImportExportNetworkInviteReject::class ),
						'profile_copy_from_master' => ActionData::Build( Actions\ImportExportProfileCopyFromMaster::class ),
						'authorise_urls_submit'  => ActionData::Build( Actions\ImportExportSitesAuthoriseUrlsSubmit::class ),
						'render_sync_profile'     => ActionData::BuildAjaxRender( Components\OffCanvas\ImportExportSettings::class ),
						'render_sync_exclusions'  => ActionData::BuildAjaxRender( Components\OffCanvas\ImportExportSettings::class, [ 'editor' => 'exclusions' ] ),
						'render_authorise_urls_offcanvas' => ActionData::BuildAjaxRender( Components\OffCanvas\ImportExportSitesAuthoriseUrls::class ),
						'set_enabled'            => ActionData::Build( Actions\PluginImportExport_SetEnabled::class ),
					],
				],
			],
			'investigate_landing' => [
				'key'      => 'investigate_landing',
				'required' => $this->isInvestigateLanding(),
				'handles'  => [
					'main',
				],
				'data'     => fn() => [
					'ajax' => [
						'batch_requests' => ActionData::Build( Actions\AjaxBatchRequests::class ),
					],
				],
			],
			'actions_queue_landing' => [
				'key'      => 'actions_queue_landing',
				'required' => PluginNavs::IsNavs( PluginNavs::NAV_SCANS, PluginNavs::SUBNAV_SCANS_OVERVIEW ),
				'handles'  => [
					'main',
				],
				'data'     => fn() => [
					'ajax' => [
						'batch_requests' => ActionData::Build( Actions\AjaxBatchRequests::class ),
					],
				],
			],
			'ip_analyse'       => [
				'key'     => 'ip_analyse',
				'handles' => [
					'main',
				],
				'data'    => fn() => [
					'ajax' => [
						'action'           => ActionData::Build( Actions\IpAnalyseAction::class ),
						'render_offcanvas' => ActionData::BuildAjaxRender( Components\OffCanvas\IpAnalysis::class ),
					],
				],
			],
			'ip_detect'        => [
				'key'      => 'ip_detect',
				'required' => $con->getMeetsBasePermissions(),
				'handles'  => [
					'main',
					'wpadmin',
				],
				'data'    => fn() => [
					'url'     => 'https://ip-detect.workers.aptoweb.com',
					'ajax'    => ActionData::Build( Actions\PluginIpDetect::class ),
					'flags'   => $this->ipDetectFlags(),
					'strings' => [
						'failed' => Actions\PluginIpDetect::FailureMessage(),
					],
				],
			],
			'firewall_rules'   => [
				'key'     => 'firewall_rules',
				'handles' => [
					'main',
				],
				// Also where the activity log is shown, as its firewall rows open the fix drawer.
				'data'    => fn() => [
					'ajax'    => [
						'change'      => ActionData::Build( Actions\FirewallRuleChange::class ),
						'render_rule' => ActionData::BuildAjaxRender( Components\OffCanvas\FirewallRuleDetails::class ),
						'render_fix'  => ActionData::BuildAjaxRender( Components\OffCanvas\FirewallFixDetails::class ),
					],
					'strings' => [
						'badges' => FixButton::badges(),
					],
					'vars'    => [
						'open_rule' => PluginNavs::IsNavs( PluginNavs::NAV_RULES, PluginNavs::SUBNAV_RULES_FIREWALL )
							? (int)Services::Request()->query( 'fw_rule', 0 ) : 0,
					],
				],
			],
			'ip_rules'         => [
				'key'     => 'ip_rules',
				'handles' => [
					'main',
				],
				'data'    => fn() => [
					'ajax' => [
						'add_form_submit'  => ActionData::Build( Actions\IpRuleAddSubmit::class ),
						'render_offcanvas' => ActionData::BuildAjaxRender( Components\OffCanvas\IpRuleAddForm::class ),
					],
				],
			],
			'license'          => [
				'key'      => 'license',
				'required' => PluginNavs::IsNavs( PluginNavs::NAV_LICENSE, PluginNavs::SUBNAV_LICENSE_CHECK ),
				'handles'  => [
					'main',
				],
				'data'     => fn() => [
					'ajax' => [
						'lookup' => ActionData::Build( Actions\LicenseLookup::class ),
						'clear'  => ActionData::Build( Actions\LicenseClear::class ),
						'debug'  => ActionData::Build( Actions\LicenseCheckDebug::class )
					],
				],
			],
			'misc_hooks'       => [
				'key'      => 'misc_hooks',
				'required' => true,
				'handles'  => [
					'main',
				],
				'data'     => [],
			],
			'mod_options'      => [
				'key'     => 'mod_options',
				'handles' => [
					'main',
				],
				'data'    => fn() => [
					'ajax' => [
						'form_save'                         => ActionData::Build( Actions\ModuleOptionsSave::class ),
						'local_exclusions'                  => ActionData::Build( Actions\ImportExportLocalExclusions::class ),
						'profile_form_save'                 => ActionData::Build( Actions\ImportExportProfileOptionsSave::class ),
						'profile_xfer_include_toggle'       => ActionData::Build( Actions\ImportExportProfileOptionIncludeToggle::class ),
						'profile_xfer_group_include_toggle' => ActionData::Build( Actions\ImportExportProfileOptionsIncludeToggle::class ),
					]
				],
			],
			'navi'             => [
				'key'     => 'navi',
				'handles' => [
					'main',
				],
				'data'    => [],
			],
			'notices'          => [
				'key'     => 'notices',
				'handles' => [
					'main',
					'wpadmin',
				],
				'data'    => fn() => [
					'ajax' => [
						Actions\DismissAdminNotice::SLUG       => ActionData::Build( Actions\DismissAdminNotice::class ),
						Actions\PluginSetTracking::SLUG         => ActionData::Build( Actions\PluginSetTracking::class ),
						Actions\PluginAutoDbRepair::SLUG        => ActionData::Build( Actions\PluginAutoDbRepair::class ),
						Actions\PluginDeleteForceOff::SLUG      => ActionData::Build( Actions\PluginDeleteForceOff::class ),
						Actions\TranslationsForceDownload::SLUG => ActionData::Build( Actions\TranslationsForceDownload::class ),
					]
				],
			],
			'rule_builder'     => [
				'key'     => 'rule_builder',
				'handles' => [
					'main',
				],
				'data'    => [
					'ajax' => [
						'render_rule_builder' => ActionData::BuildAjaxRender( Components\Rules\RuleBuilder::class ),
						'rule_builder_action' => ActionData::Build( Actions\RuleBuilderAction::class ),
					],
				],
			],
			'rules_manager'    => [
				'key'     => 'rules_manager',
				'handles' => [
					'main',
				],
				'data'    => [
					'ajax' => [
						'render_rules_manager' => ActionData::BuildAjaxRender( Components\Rules\RulesManager::class ),
						'rules_manager_action' => ActionData::Build( Actions\RulesManagerTableAction::class ),
					],
				],
			],
			'reports'          => [
				'key'      => 'reports',
				'required' => PluginNavs::IsNavs( PluginNavs::NAV_REPORTS, PluginNavs::SUBNAV_REPORTS_OVERVIEW ),
				'handles'  => [
					'main',
				],
				'data'     => fn() => self::con()->comps->reports->getCreateReportFormVars(),
			],
			'scans'            => [
				'key'      => 'scans',
				'required' => PluginNavs::GetNav() === PluginNavs::NAV_SCANS,
				'handles'  => [
					'main',
				],
				'data'     => fn() => [
					'ajax'  => [
						'check'   => ActionData::Build( Actions\ScansCheck::class ),
						'recover' => ActionData::Build( Actions\ScansAttemptRecovery::class ),
						'start'   => ActionData::Build( Actions\ScansStart::class ),
					],
					'flags' => [
						'initial_check' => $con->comps->scans_queue->hasRunningScans(),
					],
					'hrefs' => [
						'actions_queue_scans' => $con->plugin_urls->actionsQueueScans(),
						'scan_run'            => $con->plugin_urls->scansRun(),
					],
					'strings' => [
						'indicator_running' => __( 'Scans running', 'wp-simple-firewall' ),
						'indicator_done'    => __( 'Scans finished. Refreshing...', 'wp-simple-firewall' ),
						'indicator_failed'  => __( 'A scan failed', 'wp-simple-firewall' ),
						'indicator_stale'   => __( "Progress couldn't be updated", 'wp-simple-firewall' ),
						'indicator_view'    => __( 'View scan progress', 'wp-simple-firewall' ),
					],
				],
			],
			'super_search'     => [
				'key'     => 'super_search',
				'handles' => [
					'main',
				],
				'data'    => fn() => [
					'ajax'    => [
						'render_search_results' => ActionData::BuildAjaxRender( Components\SuperSearchResults::class ),
					],
					'strings' => [
						'loading' => __( 'Searching...', 'wp-simple-firewall' ),
						'error'   => __( 'The search could not be completed. Please try again.', 'wp-simple-firewall' ),
					],
				],
			],
			'tables'           => [
				'key'     => 'tables',
				'handles' => [
					'main',
				],
				'data'    => function () {
					$data = [];
					if ( $this->isInvestigateLanding() ) {
						// Investigate holds the logs in its tabs, and starts each table when its tab first opens.
						$data[ 'investigate_logs' ] = [
							'activity' => $this->activityLogTableData(),
							'requests' => $this->trafficLogTableData(),
							'ip_rules' => $this->ipRulesTableData(),
							'sessions' => $this->sessionsTableData(),
						];
					}
					elseif ( PluginNavs::IsNavs( PluginNavs::NAV_TOOLS, PluginNavs::SUBNAV_TOOLS_IMPORT ) ) {
						$data[ 'import_export_sites' ] = [
							'ajax' => [
								'table_action' => ActionData::Build( Actions\ImportExportSitesTableAction::class ),
							],
							'strings' => [
								'remove_site_confirm'          => __( 'Remove this site from managed client sites? This affects this master site\'s authorization and record only; it does not change the remote client configuration.', 'wp-simple-firewall' ),
								'remove_selected_sites_confirm' => __( 'Remove selected sites from managed client sites? This affects this master site\'s authorization and records only; it does not change remote client configuration.', 'wp-simple-firewall' ),
								'repair_site_confirm'          => __( 'Reset the stored Import ID and request a new sync? Only do this if you still trust the site at this address.', 'wp-simple-firewall' ),
								'queue_label'                  => __( 'Request sync', 'wp-simple-firewall' ),
								'remove_label'                 => __( 'Remove selected', 'wp-simple-firewall' ),
								'retry_invitation_label'       => __( 'Retry invitation', 'wp-simple-firewall' ),
								'select_all_label'             => __( 'Select all', 'wp-simple-firewall' ),
								'deselect_all_label'           => __( 'Deselect all', 'wp-simple-firewall' ),
								'filter_all'                   => __( 'All', 'wp-simple-firewall' ),
								'filter_sync_label'            => __( 'Current Sync', 'wp-simple-firewall' ),
								'filter_queue_label'           => __( 'Sync stage', 'wp-simple-firewall' ),
								'filter_queue_any'             => __( 'All stages', 'wp-simple-firewall' ),
							],
							'vars' => [
								'datatables_init' => ( new ForImportExportSites() )->buildRaw(),
							]
						];
					}
					elseif ( PluginNavs::IsNavs( PluginNavs::NAV_RULES, PluginNavs::SUBNAV_RULES_MANAGE ) ) {
						$data[ 'security_rules' ] = [
							'ajax'    => [
								'table_action' => ActionData::Build( Actions\RulesManagerTableAction::class ),
							],
							'hrefs'   => [
								'create_new' => self::con()->plugin_urls->rulesBuild(),
							],
							'strings' => [
								'no_rules_yet' => sprintf( '%s. %s', __( 'There are no custom security rules', 'wp-simple-firewall' ),
									__( 'Use the link above to create a new one.', 'wp-simple-firewall' ) ),
							],
							'vars'    => [
								'datatables_init' => ( new ForSecurityRules() )->buildRaw(),
							]
						];
					}
					elseif ( PluginNavs::IsNavs( PluginNavs::NAV_RULES, PluginNavs::SUBNAV_RULES_FIREWALL ) ) {
						$tab = PageFirewallRules::currentTab();
						$builds = [
							'rules'   => ForRules::class,
							'blocked' => ForBlocked::class,
							'allows'  => ForAllows::class,
						];
						$data[ 'firewall_rules' ] = [
							'ajax'    => [
								'table_action' => ActionData::Build( Actions\FirewallRulesTableAction::class ),
							],
							'strings' => [
								'search' => $tab === 'rules' ? __( 'Search rules', 'wp-simple-firewall' ) : __( 'Search', 'wp-simple-firewall' ),
							],
							'vars'    => [
								'sub_action'      => $tab,
								'datatables_init' => ( new $builds[ $tab ]() )->buildRaw(),
							],
						];
					}
					elseif ( PluginNavs::IsNavs( PluginNavs::NAV_REPORTS, PluginNavs::SUBNAV_REPORTS_OVERVIEW ) ) {
						$data[ 'reports' ] = [
							'ajax' => [
								'table_action' => ActionData::Build( Actions\ReportTableAction::class ),
							],
							'vars' => [
								'datatables_init' => ( new ForReports() )->buildRaw(),
							]
						];
					}
					return $data;
				}
			],
			'testrest'         => [
				'key'     => 'testrest',
				'handles' => [
					'main',
					'wpadmin',
				],
				'data'    => function () {
					$con = self::con();
					/**
					 * This is temporary and only to be used to determine (via telemetry) whether clients can
					 * actually use this method of requests.
					 * @deprecated 18.5
					 */
					$data = $con->opts->optGet( Actions\TestRestFetchRequests::OPT_KEY );
					if ( empty( $data ) || \array_key_exists( 'test_at', $data ) ) {
						$data = [];
					}

					$data = \array_merge( [
						Actions\TestRestFetchRequests::DATA_MAYBE_TEST_AT   => 0,
						Actions\TestRestFetchRequests::DATA_SUCCESS_TEST_AT => 0,
					], $data );

					$now = Services::Request()->ts();

					$run = ( $now - (int)$data[ Actions\TestRestFetchRequests::DATA_MAYBE_TEST_AT ] ) > \DAY_IN_SECONDS;
					if ( $run ) {
						$data[ Actions\TestRestFetchRequests::DATA_MAYBE_TEST_AT ] = $now;
						$con->opts->optSet( Actions\TestRestFetchRequests::OPT_KEY, $data )
								  ->store();
					}

					return [
						'ajax'  => [
							'test_rest' => ActionData::Build( Actions\TestRestFetchRequests::class ),
						],
						'flags' => [
							'can_run' => $run,
						],
					];
				},
			],
			'traffic'          => [
				'key'     => 'traffic',
				'handles' => [
					'main',
				],
				'data'    => [
					'ajax' => [
						'render_live'           => ActionData::BuildAjaxRender( Components\Traffic\TrafficLiveLogs::class ),
						'set_live_log_enabled'  => ActionData::Build( Actions\TrafficLiveLog_SetEnabled::class ),
					],
				],
			],
			'zones_manager'    => [
				'key'     => 'zones_manager',
				'handles' => [
					'main',
				],
				'data'    => [
					'ajax' => [
						'batch_requests' => ActionData::Build( Actions\AjaxBatchRequests::class ),
						Components\OffCanvas\ZoneComponentConfig::SLUG => ActionData::BuildAjaxRender( Components\OffCanvas\ZoneComponentConfig::class ),
					],
				],
			],
		], $this->hook, $this->handles );

		return $this->normalizeComponents( $components );
	}

	// Local shortcuts keep opening Help independent of the full-text index.
	private function beaconSuggestions() :array {
		if ( self::con()->this_req->is_security_admin && PluginNavs::IsNavs( PluginNavs::NAV_TOOLS, PluginNavs::SUBNAV_TOOLS_IMPORT ) ) {
			return [
				'heading' => __( 'Help with Import/Export', 'wp-simple-firewall' ),
				'links'   => [
					[
						'href'    => '/guides/import-export/back-up-settings/',
						'label'   => __( 'Back up settings to a file', 'wp-simple-firewall' ),
						'excerpt' => __( 'Download a copy of your ShieldPRO configuration and restore it from the Import/Export File tab.', 'wp-simple-firewall' ),
					],
					[
						'href'    => '/guides/import-export/staging-to-live/',
						'label'   => __( 'Copy settings from staging to live', 'wp-simple-firewall' ),
						'excerpt' => __( 'Apply a tested ShieldPRO configuration to your live WordPress site with a one-time file transfer.', 'wp-simple-firewall' ),
					],
					[
						'href'    => '/guides/import-export/network-sync/',
						'label'   => __( 'Set up automatic network sync', 'wp-simple-firewall' ),
						'excerpt' => __( 'Share a sync profile with connected sites. The profile has its own values.', 'wp-simple-firewall' ),
					],
				],
			];
		}
		return [
			'heading' => __( 'Suggested guides', 'wp-simple-firewall' ),
			'links'   => [
				[
					'href'    => '/guides/regain-access/recover-a-forgotten-security-admin-pin/',
					'label'   => __( 'Recover a forgotten Security Admin PIN', 'wp-simple-firewall' ),
					'excerpt' => __( 'Regain access to your Shield settings if you have forgotten your PIN.', 'wp-simple-firewall' ),
				],
				[
					'href'    => '/start-here/basics/find-your-way-around-the-dashboard/',
					'label'   => __( 'Find your way around the dashboard', 'wp-simple-firewall' ),
					'excerpt' => __( 'Review your site’s security and find the settings you need.', 'wp-simple-firewall' ),
				],
				[
					'href'    => '/components/2fa/',
					'label'   => __( 'Two-factor authentication', 'wp-simple-firewall' ),
					'excerpt' => __( 'Choose how users confirm their identity when signing in.', 'wp-simple-firewall' ),
				],
			],
		];
	}

	private function buildComponentData( array $components ) :array {
		$data = [];
		foreach ( $components as $key => $component ) {
			$value = \is_callable( $component[ 'data' ] ) ? \call_user_func( $component[ 'data' ] ) : $component[ 'data' ];
			if ( \is_array( $value ) ) {
				$data[ $key ] = $value;
			}
		}
		return $data;
	}

	private function normalizeComponents( $components ) :array {
		$normalized = [];
		if ( !\is_array( $components ) ) {
			return $normalized;
		}
		foreach ( $components as $mapKey => $component ) {
			$key = \is_string( $mapKey ) ? \trim( $mapKey ) : '';
			if ( $key === '' || !\is_array( $component ) ) {
				continue;
			}
			$handles = $this->normalizeStringList( $component[ 'handles' ] ?? null );
			$data = $component[ 'data' ] ?? null;
			if ( $handles === [] || !( \is_array( $data ) || \is_callable( $data ) ) ) {
				continue;
			}
			if ( \array_key_exists( 'required', $component ) && !\is_bool( $component[ 'required' ] ) ) {
				continue;
			}
			$component[ 'key' ] = $key;
			$component[ 'handles' ] = $handles;
			$normalized[ $key ] = $component;
		}
		return $normalized;
	}

	private function normalizeLocalisations( $locals ) :array {
		$normalized = [];
		if ( !\is_array( $locals ) ) {
			return $normalized;
		}
		foreach ( $locals as $local ) {
			$handle = \is_array( $local ) ? $this->normalizeString( $local[ 0 ] ?? null ) : null;
			$objectName = \is_array( $local ) ? $this->normalizeString( $local[ 1 ] ?? null ) : null;
			$data = \is_array( $local ) ? ( $local[ 2 ] ?? null ) : null;
			if ( \count( \is_array( $local ) ? $local : [] ) === 3
				 && $handle !== null && $objectName !== null && \is_array( $data ) ) {
				$normalized[] = [ $handle, $objectName, $data ];
			}
		}
		return $normalized;
	}

	private function normalizeStringList( $values ) :array {
		$normalized = [];
		if ( \is_array( $values ) ) {
			foreach ( $values as $value ) {
				$value = $this->normalizeString( $value );
				if ( $value !== null && !\in_array( $value, $normalized, true ) ) {
					$normalized[] = $value;
				}
			}
		}
		return $normalized;
	}

	private function normalizeString( $value ) :?string {
		if ( !\is_string( $value ) ) {
			return null;
		}
		$value = \trim( $value );
		return $value === '' ? null : $value;
	}

	/** @return array{is_check_required:bool,quiet:bool} */
	private function ipDetectFlags() :array {
		$req = Services::Request();
		$manual = !empty( $req->query( 'shield_check_ip_source' ) ) && Services::WpUsers()->isUserAdmin();
		$now = $req->ts();
		$last = self::con()->opts->optGet( 'ipdetect_at' );
		// Positive timestamps are confirmed checks. A negative timestamp reserves a one-day retry
		// before the browser starts, even if the Worker or AJAX request never reaches us.
		$due = $manual || $now - \abs( $last ) >= ( $last < 0 ? \DAY_IN_SECONDS : \MONTH_IN_SECONDS );
		if ( $due ) {
			self::con()->opts->optSet( 'ipdetect_at', -$now );
		}
		return [
			'is_check_required' => $due,
			'quiet'             => !$manual,
		];
	}

	/**
	 * Investigate's own route, its subjects' routes, and each of its tabs' routes all show Investigate.
	 */
	private function isInvestigateLanding() :bool {
		$nav = PluginNavs::GetNav();
		$subNav = PluginNavs::GetSubNav();
		return InvestigateTabs::forRoute( $nav, $subNav ) !== ''
			   || ( $nav === PluginNavs::NAV_ACTIVITY && PluginNavs::investigateSubjectKeyForSubNav( $subNav ) !== '' );
	}

	private function activityLogTableData() :array {
		return [
			'ajax' => [
				'table_action'     => ActionData::Build( Actions\ActivityLogTableAction::class ),
				'render_offcanvas' => ActionData::BuildAjaxRender( Components\OffCanvas\SearchHelp::class ),
			],
			'vars' => [
				'datatables_init' => ( new ForActivityLog() )->buildRaw(),
			]
		];
	}

	private function trafficLogTableData() :array {
		return [
			'ajax' => [
				'table_action'     => ActionData::Build( Actions\TrafficLogTableAction::class ),
				'render_offcanvas' => ActionData::BuildAjaxRender( Components\OffCanvas\SearchHelp::class ),
			],
			'vars' => [
				'datatables_init' => ( new ForTraffic() )->buildRaw(),
				'downloads'       => [
					$this->tableDownload( __( 'Download Request Logs', 'wp-simple-firewall' ), 'traffic' ),
				],
			]
		];
	}

	/**
	 * A download a table offers among its own buttons.
	 * @return array{label:string,href:string}
	 */
	private function tableDownload( string $label, string $category ) :array {
		return [
			'label' => $label,
			'href'  => self::con()->plugin_urls->fileDownloadAsStream( $category ),
		];
	}

	private function ipRulesTableData() :array {
		return [
			'ajax'    => [
				'rule_delete'  => ActionData::Build( Actions\IpRuleDelete::class ),
				'table_action' => ActionData::Build( Actions\IpRulesTableAction::class ),
			],
			'strings' => [
				'are_you_sure' => __( 'Are you sure you want to delete this IP Rule?', 'wp-simple-firewall' ),
			],
			'vars'    => [
				'datatables_init' => ( new ForIpRules() )->buildRaw(),
				'downloads'       => [
					$this->tableDownload( __( 'Download IP Rules as CSV', 'wp-simple-firewall' ), 'ip_rules' ),
				],
			]
		];
	}

	private function sessionsTableData() :array {
		return [
			'ajax' => [
				'table_action' => ActionData::Build( Actions\SessionsTableAction::class ),
			],
			'vars' => [
				'datatables_init' => ( new ForSessions() )->buildRaw(),
			]
		];
	}
}
