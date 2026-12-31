import { AppBase } from "./AppBase";
import { Blockdown } from "../components/general/Blockdown";
import { CentralLink } from "../components/general/CentralLink";
import { WhitelabelPreview } from "../components/general/WhitelabelPreview";
import { BootstrapTooltips } from "../components/ui/BootstrapTooltips";
import { ReportsTrendsController } from "../components/charts/ReportsTrendsController";
import { DashboardActivityCharts } from "../components/charts/DashboardActivityCharts";
import { DashboardTaskGuide } from "../components/general/DashboardTaskGuide";
import { ProUpsell } from "../components/general/ProUpsell";
import { ConfigImport } from "../components/options/ConfigImport";
import { DashboardLiveMonitor } from "../components/general/DashboardLiveMonitor";
import { DivPrinter } from "../components/general/DivPrinter";
import { DynamicActionButtons } from "../components/general/DynamicActionButtons";
import { EmailDeliveryVerifiedDialog } from "../components/general/EmailDeliveryVerifiedDialog";
import { EmailDeliveryVerifyDialog } from "../components/general/EmailDeliveryVerifyDialog";
import { FileLocker } from "../components/scans/FileLocker";
import { FirewallRules } from "../components/firewall/FirewallRules";
import { HelpscoutBeacon } from "../components/general/HelpscoutBeacon";
import { IpSourceAutoDetect } from "../components/ips/IpSourceAutoDetect";
import { IpRules } from "../components/ips/IpRules";
import { IpAnalyse } from "../components/ips/IpAnalyse";
import { LicenseHandler } from "../components/general/LicenseHandler";
import { SetupGuideBar } from "../components/general/SetupGuideBar";
import { ProtectionLevelPicker } from "../components/general/ProtectionLevelPicker";
import { ReportEmailStep } from "../components/general/ReportEmailStep";
import { MiscHooks } from "../components/general/MiscHooks";
import { OffCanvasService } from "../components/ui/OffCanvasService";
import { OptionsHandler } from "../components/options/OptionsHandler";
import { Navigation } from "../components/general/Navigation";
import { NoticeHandler } from "../components/notices/NoticeHandler";
import { ReportingHandler } from "../components/reporting/ReportingHandler";
import { RuleBuilder } from "../components/rules/RuleBuilder";
import { RulesManager } from "../components/rules/RulesManager";
import { ScansHandler } from "../components/scans/ScansHandler";
import { ProtectionEnableLaunchers } from "../components/scans/ProtectionEnableDialog";
import { ModePanelStateController } from "../components/mode/ModePanelStateController";
import { DrillDownController } from "../components/mode/DrillDownController";
import { StepTabsController } from "../components/mode/StepTabsController";
import { InvestigateLandingController } from "../components/mode/InvestigateLandingController";
import { InvestigateLookup } from "../components/mode/InvestigateLookup";
import { ConfigureTabs } from "../components/mode/ConfigureTabs";
import { ConfigureLandingController } from "../components/mode/ConfigureLandingController";
import { ActionsQueueLandingController } from "../components/mode/ActionsQueueLandingController";
import { ActionsQueueRowDrawer } from "../components/mode/ActionsQueueRowDrawer";
import { ReportsTabs } from "../components/mode/ReportsTabs";
import { DetailRowExpandController } from "../components/mode/DetailRowExpandController";
import { ConfigureExpandLoader } from "../components/mode/ConfigureExpandLoader";
import { ConfigureZoneTools } from "../components/mode/ConfigureZoneTools";
import { ActionsQueueSections } from "../components/mode/ActionsQueueSections";
import { SecurityAdmin } from "../components/general/SecurityAdmin";
import { ShieldServicesPlugin } from "../services/ShieldServicesPlugin";
import { ShieldTableFirewallRules } from "../components/tables/ShieldTableFirewallRules";
import { ShieldTableImportExportSites } from "../components/tables/ShieldTableImportExportSites";
import { ShieldTableReports } from "../components/tables/ShieldTableReports";
import { ShieldTableSecurityRules } from "../components/tables/ShieldTableSecurityRules";
import { ShieldStrings } from "../services/ShieldStrings";
import { ShieldEventsHandler } from "../services/ShieldEventsHandler";
import { SuperSearchService } from "../components/search/SuperSearchService";
import { TrafficLiveLogs } from "../components/general/TrafficLiveLogs";
import { TestRest } from "../components/general/TestRest";
import { DebugTools } from "../components/debug/DebugTools";
import { ZonesManager } from "../components/zones/ZonesManager";

export class AppMain extends AppBase {

	canRun() {
		return 'shield_vars_main' in window
	}

	initEvents() {
		global.shieldServices = new ShieldServicesPlugin();
		global.shieldStrings = new ShieldStrings( window.shield_vars_main.strings );
		global.shieldEventsHandler_Main = new ShieldEventsHandler( {
			events_container_selector: 'body'
		} );
	}

	initComponents() {
		super.initComponents();

		const comps = window.shield_vars_main.comps;

		this.components.offcanvas = new OffCanvasService();
		this.components.bootstrap_tooltips = new BootstrapTooltips();

		this.components.blockdown = ( 'blockdown' in comps ) ? new Blockdown( comps.blockdown ) : null;
		this.components.central_link = ( 'central_link' in comps ) ? new CentralLink( comps.central_link ) : null;
		this.components.debug_tools = ( 'debug_tools' in comps ) ? new DebugTools( comps.debug_tools ) : null;
		this.components.reports_trends = ( 'reports_trends' in comps ) ? new ReportsTrendsController( comps.reports_trends ) : null;
		this.components.import = ( 'import' in comps ) ? new ConfigImport( comps.import ) : null;
		this.components.dashboard_live_monitor = ( 'dashboard_live_monitor' in comps ) ? new DashboardLiveMonitor( comps.dashboard_live_monitor ) : null;
		this.components.dashboard_activity_charts = new DashboardActivityCharts();
		this.components.dashboard_task_guide = new DashboardTaskGuide();
		this.components.whitelabel_preview = new WhitelabelPreview();
		this.components.pro_upsell = new ProUpsell();
		this.components.div_printer = new DivPrinter();
		this.components.dynamic_buttons = new DynamicActionButtons();
		this.components.email_delivery_verified = ( 'email_delivery_verified' in comps ) ? new EmailDeliveryVerifiedDialog( comps.email_delivery_verified ) : null;
		this.components.email_delivery_verify = ( 'email_delivery_verify' in comps ) ? new EmailDeliveryVerifyDialog( comps.email_delivery_verify ) : null;
		this.components.file_locker = ( 'file_locker' in comps ) ? new FileLocker( comps.file_locker ) : null;
		this.components.firewall_rules = ( 'firewall_rules' in comps ) ? new FirewallRules( comps.firewall_rules ) : null;
		this.components.helpscout = ( 'helpscout' in comps ) ? new HelpscoutBeacon( comps.helpscout ) : null;
		if ( 'markdesk' in comps ) {
			import( /* webpackChunkName: "shield-beacon" */ '../components/beacon/Beacon' )
			.then( ( { mountBeacon } ) => mountBeacon( comps.markdesk ) )
			.catch( () => shieldEventsHandler_Main.add_Click( '.beacon-article', launcher => {
				shieldServices.dialog().message( { launcher, message: comps.markdesk.strings.unavailable } );
			} ) );
		}
		this.components.ip_analyse = ( 'ip_analyse' in comps ) ? new IpAnalyse( comps.ip_analyse ) : null;
		this.components.ip_detect = ( 'ip_detect' in comps ) ? new IpSourceAutoDetect( comps.ip_detect ) : null;
		this.components.ip_rules = ( 'ip_rules' in comps ) ? new IpRules( comps.ip_rules ) : null;
		this.components.license = ( 'license' in comps ) ? new LicenseHandler( comps.license ) : null;
		this.components.setup_guide_bar = new SetupGuideBar();
		this.components.protection_level_picker = new ProtectionLevelPicker();
		this.components.report_email_step = new ReportEmailStep();
		this.components.misc_hooks = ( 'misc_hooks' in comps ) ? new MiscHooks( comps.misc_hooks ) : null;
		this.components.mod_options = ( 'mod_options' in comps ) ? new OptionsHandler( comps.mod_options ) : null;
		this.components.mode_panel_state = new ModePanelStateController();
		this.components.drill_down = new DrillDownController();
		this.components.step_tabs = new StepTabsController();
		this.components.investigate_landing = new InvestigateLandingController(
			'investigate_landing' in comps ? comps.investigate_landing : {}
		);
		this.components.investigate_lookup = new InvestigateLookup( comps.tables.investigate_logs || {} );
		this.components.configure_landing = new ConfigureLandingController(
			'zones_manager' in comps ? comps.zones_manager : {}
		);
		this.components.configure_tabs = new ConfigureTabs();
		this.components.protection_enable = new ProtectionEnableLaunchers();
		this.components.actions_queue_landing = new ActionsQueueLandingController();
		this.components.actions_queue_row_drawer = new ActionsQueueRowDrawer();
		this.components.actions_queue_sections = new ActionsQueueSections();
		this.components.detail_row_expand = new DetailRowExpandController();
		this.components.configure_expand_loader = ( 'zones_manager' in comps ) ? new ConfigureExpandLoader( comps.zones_manager ) : null;
		this.components.configure_zone_tools = ( 'zones_manager' in comps ) ? new ConfigureZoneTools( comps.zones_manager ) : null;
		this.components.reports_tabs = new ReportsTabs();
		this.components.notices = ( 'notices' in comps ) ? new NoticeHandler( comps.notices ) : null;
		this.components.reports = ( 'reports' in comps ) ? new ReportingHandler( comps.reports ) : null;
		this.components.rule_builder = ( 'rule_builder' in comps ) ? new RuleBuilder( comps.rule_builder ) : null;
		this.components.rules_manager = ( 'rules_manager' in comps ) ? new RulesManager( comps.rules_manager ) : null;
		this.components.super_search = ( 'super_search' in comps ) ? new SuperSearchService( comps.super_search ) : null;
		this.components.scans = ( 'scans' in comps ) ? new ScansHandler( comps.scans ) : null;
		this.components.sec_admin = ( 'sec_admin' in comps ) ? new SecurityAdmin( comps.sec_admin ) : null;
		this.components.testrest = ( 'testrest' in comps ) ? new TestRest( comps.testrest ) : null;
		this.components.traffic = ( 'traffic' in comps ) ? new TrafficLiveLogs( comps.traffic ) : null;

		this.components.tables_firewall_rules = ( 'firewall_rules' in comps.tables ) ? new ShieldTableFirewallRules( comps.tables.firewall_rules ) : null;
		this.components.tables_import_export_sites = ( 'import_export_sites' in comps.tables ) ? new ShieldTableImportExportSites( comps.tables.import_export_sites ) : null;
		this.components.tables_reports = ( 'reports' in comps.tables ) ? new ShieldTableReports( comps.tables.reports ) : null;
		this.components.tables_security_rules = ( 'security_rules' in comps.tables ) ? new ShieldTableSecurityRules( comps.tables.security_rules ) : null;
		this.components.navi = ( 'navi' in comps ) ? new Navigation( comps.navi ) : null;

		this.components.zones_manager = ( 'zones_manager' in comps ) ? new ZonesManager( comps.zones_manager ) : null;
	}
}
