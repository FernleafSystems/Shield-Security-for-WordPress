import { ShieldTableBase } from "./ShieldTableBase";
import { ObjectOps } from "../../util/ObjectOps";
import { AjaxService } from "../services/AjaxService";

/**
 * The Firewall Rules page's table: the rules, the blocked requests or the allows, whichever tab the page shows. Its
 * rows keep the order the server gives them, and its controls are handled by FirewallRules.
 */
export class ShieldTableFirewallRules extends ShieldTableBase {

	getTableSelector() {
		return '#ShieldTable-FirewallRules';
	}

	buildDatatableConfig() {
		const cfg = super.buildDatatableConfig();
		const hasFilters = cfg.columns.some( ( col ) => col.searchPanes?.show );
		// Filters, then search and pages, then the table, which scrolls sideways in its own box on a narrow screen.
		cfg.dom = `${hasFilters ? 'P' : ''}r<"shield-dt-nav"fp><"table-responsive"t>ip`;
		cfg.select = false;
		cfg.ordering = false;
		cfg.language.search = this._base_data.strings.search;
		return cfg;
	}

	getButtons() {
		return [];
	}

	datatablesAjaxRequest( data, callback, settings ) {
		const reqData = ObjectOps.ObjClone( this._base_data.ajax.table_action );
		reqData.sub_action = this._base_data.vars.sub_action;
		reqData.table_data = data;
		return ( new AjaxService() )
		.send( reqData, false, true )
		.then( ( resp ) => this.handleDatatableAjaxResponse( resp, callback, settings ) );
	}
}
