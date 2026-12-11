import $ from 'jquery';
import { BaseAutoExecComponent } from "../BaseAutoExecComponent";
import { AjaxService } from "../services/AjaxService";
import { ObjectOps } from "../../util/ObjectOps";
import { OffCanvasService } from "../ui/OffCanvasService";
import { LineChartRenderer } from "../charts/LineChartRenderer";

/**
 * The firewall rules' controls, wherever they're shown: the Firewall Rules page and its table, the rule and fix
 * drawers, and the Fix button on firewall rows of the activity log.
 *
 * Each change is saved as it's made, and what's shown afterwards is read back from the server: the table reloads,
 * and an open drawer is drawn again.
 */
export class FirewallRules extends BaseAutoExecComponent {

	run() {
		this.fixSource = null;
		this.sending = Promise.resolve();
		this.chart = null;
		this.watchForCharts();

		shieldEventsHandler_Main.add_Click( '[data-fwr-rule]', ( el ) => this.openRule( el.dataset.fwrRule, el ) );
		shieldEventsHandler_Main.add_Click( '[data-fwr-fix]', ( el ) => this.openFix( el.dataset.fwrFix, el ) );
		shieldEventsHandler_Main.add_Click( '[data-fwr-use-default]', ( el ) => this.change( {
			change: 'set_action',
			rule_id: el.dataset.fwrUseDefault,
			rule_action: 'default',
		} ) );
		shieldEventsHandler_Main.add_Click( '[data-fwr-remove]', ( el ) => this.change( {
			change: 'remove_allow',
			allow: JSON.parse( el.dataset.fwrRemove ),
		} ) );
		shieldEventsHandler_Main.add_Click( '[data-fwr-undo]', ( el ) => this.change( JSON.parse( el.dataset.fwrUndo ) ) );
		shieldEventsHandler_Main.add_Change( 'select[data-fwr-select]', ( el ) => this.setAction( el ) );
		shieldEventsHandler_Main.add_Change( '[data-fwr-fix-form]', ( form ) => this.updateApply( form ), false );
		shieldEventsHandler_Main.add_Submit( '[data-fwr-fix-form]', ( form ) => this.applyFix( form ) );

		const openRule = Number( this._base_data.vars.open_rule );
		if ( openRule > 0 ) {
			this.openRule( openRule, null );
		}
	}

	openRule( ruleId, launcher ) {
		this.render( ObjectOps.Merge( this._base_data.ajax.render_rule, { rule_id: ruleId } ), launcher );
	}

	openFix( logId, launcher ) {
		// The row it was opened from shows what was done, once it's done.
		this.fixSource = launcher;
		this.render( ObjectOps.Merge( this._base_data.ajax.render_fix, { log_id: logId } ), launcher );
	}

	render( request, launcher, historyMode = 'push' ) {
		return OffCanvasService.RenderCanvas( request, { launcher, historyMode } );
	}

	/**
	 * A rule drawer's chart is drawn whenever the drawer is, however it was opened, including by Back.
	 */
	watchForCharts() {
		const canvas = document.getElementById( 'AptoOffcanvas' );
		if ( !canvas ) {
			return;
		}
		new MutationObserver( () => {
			const holder = canvas.querySelector( '[data-fwr-chart]:not([data-fwr-drawn])' );
			if ( holder ) {
				holder.dataset.fwrDrawn = '1';
				this.chart?.clear();
				this.chart = new LineChartRenderer( holder );
				this.chart.render( JSON.parse( holder.dataset.fwrChart ) );
			}
		} ).observe( canvas, { childList: true } );
	}

	/**
	 * The select keeps showing what's saved: when the change fails, it goes back.
	 */
	setAction( select ) {
		const saved = select.querySelector( 'option[selected]' ).value;
		this.send( {
			change: 'set_action',
			rule_id: select.dataset.fwrSelect,
			rule_action: select.value,
		} ).then( ( ok ) => {
			if ( ok ) {
				// Drawn again, the select marks what's now saved.
				this.reloadTable();
			}
			else {
				select.value = saved;
			}
		} );
	}

	change( data ) {
		this.send( data ).then( ( ok ) => {
			if ( ok ) {
				this.reloadTable();
				this.redrawDrawer();
			}
		} );
	}

	updateApply( form ) {
		const choice = form.querySelector( 'input[name="fwr_fix"]:checked' );
		const report = form.querySelector( 'input[name="fwr_report"]' ).checked;
		form.querySelector( '[data-fwr-apply]' ).disabled = !choice || ( choice.value === 'none' && !report );
	}

	applyFix( form ) {
		const choice = form.querySelector( 'input[name="fwr_fix"]:checked' );
		if ( !choice ) {
			return;
		}
		// The row this drawer was opened from, as another drawer may be open by the time the change is saved.
		const source = this.fixSource;
		const apply = form.querySelector( '[data-fwr-apply]' );
		apply.disabled = true;
		this.send( {
			change: 'fix',
			log_id: form.dataset.fwrFixForm,
			fix: choice.value,
			false_positive: form.querySelector( 'input[name="fwr_report"]' ).checked ? 'Y' : 'N',
		} ).then( ( ok ) => {
			if ( !ok ) {
				this.updateApply( form );
				return;
			}
			this.markSource( source, choice.value );
			this.reloadTable();
			if ( !form.isConnected ) {
				return;
			}
			// Opened from a rule's drawer, it goes back to that drawer, which shows the fix.
			if ( OffCanvasService.HasPrevious() ) {
				OffCanvasService.Back().finally();
			}
			else {
				OffCanvasService.CloseCanvas();
			}
		} );
	}

	/**
	 * Swaps the Fix button the drawer was opened from for what was done, as the row shows it when drawn again.
	 */
	markSource( source, fix ) {
		const state = { allow_param: 'allowed', allow_page: 'allowed', log: 'log', off: 'off' }[ fix ];
		if ( state && source instanceof HTMLElement && source.isConnected ) {
			const badge = document.createElement( 'span' );
			badge.className = 'badge text-bg-success fwr-row-state';
			badge.textContent = this._base_data.strings.badges[ state ];
			source.replaceWith( badge );
		}
	}

	/**
	 * One change at a time: each saves the site's whole set of choices, so changes sent together would undo each other.
	 *
	 * @returns {Promise<boolean>} whether the change was saved. The response's message is shown either way.
	 */
	send( data ) {
		this.sending = this.sending
		.then( () => ( new AjaxService() ).send( ObjectOps.Merge( this._base_data.ajax.change, data ) ) )
		.then( ( resp ) => !!resp?.success )
		.catch( () => false );
		return this.sending;
	}

	reloadTable() {
		const table = document.getElementById( 'ShieldTable-FirewallRules' );
		if ( table && $.fn.dataTable.isDataTable( table ) ) {
			$( table ).DataTable().ajax.reload( null, false );
		}
	}

	/**
	 * An open drawer is drawn again from the server, in its place.
	 */
	redrawDrawer() {
		const tracker = OffCanvasService.canvasTracker || [];
		const canvas = document.getElementById( 'AptoOffcanvas' );
		if ( tracker.length > 0 && canvas?.classList.contains( 'show' ) ) {
			this.render( tracker[ tracker.length - 1 ], null, 'replace' );
		}
	}
}
