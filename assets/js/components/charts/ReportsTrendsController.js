import { BaseAutoExecComponent } from "../BaseAutoExecComponent";
import { AjaxService } from "../services/AjaxService";
import { Forms } from "../../util/Forms";
import { LineChartRenderer } from "./LineChartRenderer";
import { ObjectOps } from "../../util/ObjectOps";

export class ReportsTrendsController extends BaseAutoExecComponent {

	canRun() {
		return !!this._base_data?.ajax?.render_chart;
	}

	run() {
		const selector = '[data-reports-trends-form="1"]';
		shieldEventsHandler_Main.add_Change( selector, ( form ) => this.updateChart( form ) );
		document.querySelectorAll( selector ).forEach( ( form ) => this.updateChart( form ) );
	}

	async updateChart( form ) {
		const controls = form.querySelector( 'fieldset' );
		if ( controls.disabled || form.querySelector( '#ShieldReportsTrendsPause' ).checked ) {
			return;
		}

		// FormData skips disabled controls, so capture the selection before locking the fieldset.
		const params = Forms.Serialize( form );
		const empty = form.querySelector( '[data-reports-chart-empty="1"]' );
		const error = form.querySelector( '[data-reports-chart-error="1"]' );
		const results = form.querySelector( '[data-reports-chart-results="1"]' );
		error.classList.add( 'd-none' );
		empty.classList.toggle( 'd-none', !!params.event_keys );
		if ( !params.event_keys ) {
			results.classList.add( 'd-none' );
			return;
		}

		const focused = document.activeElement;
		controls.disabled = true;
		results.setAttribute( 'aria-busy', 'true' );
		try {
			const response = await ( new AjaxService() ).bg(
				ObjectOps.Merge( this._base_data.ajax.render_chart, { form_params: params } )
			);
			if ( !response?.success ) {
				results.classList.add( 'd-none' );
				error.textContent = response?.data?.message || this._base_data.strings.chart_error;
				error.classList.remove( 'd-none' );
				return;
			}

			const chart = response.data.chart;
			results.classList.remove( 'd-none' );
			results.querySelector( '[data-reports-chart-period="1"]' ).textContent = chart.period_label;
			const output = results.querySelector( '[data-reports-chart-output="1"]' );
			if ( this.renderer?.outputEl !== output ) {
				this.renderer = new LineChartRenderer( output, results.querySelector( '[data-reports-chart-legend="1"]' ) );
			}
			this.renderer.render( chart );
		}
		finally {
			results.removeAttribute( 'aria-busy' );
			controls.disabled = false;
			// Disabling the fieldset drops keyboard focus. Restore it unless the user moved elsewhere.
			if ( controls.contains( focused ) && document.activeElement === document.body ) {
				focused.focus( { preventScroll: true } );
			}
		}
	}
}
