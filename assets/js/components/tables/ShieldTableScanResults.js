import $ from 'jquery';
import { ObjectOps } from "../../util/ObjectOps";
import { AjaxService } from "../services/AjaxService";
import { ShieldTableBase } from "./ShieldTableBase";
import { WpContentFilters } from "./WpContentFilters";
import {
	bindScanResultsRowActions,
	buildScanResultsActionButtons,
	buildScanResultsToolbarButtons,
	syncScanResultsDisplayButtons,
	syncScanResultsSelectionButtons
} from "./ScanResultsTableBehavior";

/**
 * A scan's results. Above the table are its own controls (select all, what to display, reload); beside it, in a
 * column that stays in view, is everything that changes results: for the selected results, which wakes up once
 * something is selected, then for all results, then the scan's own tools.
 */
export class ShieldTableScanResults extends ShieldTableBase {

	get resultsDisplayOptions() {
		return this._base_data.ajax.table_action.results_display_options;
	}

	getTableSelector() {
		return this._base_data.vars.table_selector;
	}

	buildDatatableConfig() {
		if ( this._base_data.ajax.table_action.type === 'wpcontent' ) {
			this.folders = new WpContentFilters(
				() => {
					this.$table.rows().deselect();
					this.$table.draw();
				},
				( group, extension, launcher ) => this.ignoreFolder( group, extension, launcher )
			);
		}
		let cfg = super.buildDatatableConfig();
		// The table's controls above it with the search, then the table, then the count and pages once, below.
		cfg.dom = '<"scan-results-toolbar"Bf>rtip';
		cfg.language = {
			...( cfg.language || {} ),
			...this.getFilterAwareLanguage(),
		};
		return cfg;
	}

	bindEvents() {
		super.bindEvents();
		bindScanResultsRowActions( {
			$tableElement: this.$el,
			datatable: this.$table,
			scanResultsAction: this._base_data.ajax.table_action,
			renderItemAnalysis: this._base_data.ajax.render_item_analysis,
			onAction: ( action, rids = [], launcher = null ) => this.bulkTableAction.call( this, action, rids, launcher ),
			namespace: 'shieldScanResults',
		} );
		const toggle = this.predictionNotice()?.querySelector( 'button' );
		if ( toggle ) {
			toggle.onclick = () => this.toggleResultsDisplayOption( 'include_predicted_clean' );
		}
		this.syncDynamicUi();
	}

	predictionNotice() {
		return this.el.closest( '.investigate-table-panel, .shield-card' )?.querySelector( '[data-predicted-clean]' );
	}

	getButtons() {
		const otherButtons = /** @type {any[]} */ ( super.getButtons() ).filter( ( button ) => button.name !== 'table-reload' );
		return buildScanResultsToolbarButtons( {
			onReload: () => this.tableReload(),
			displayFilters: {
				predictedCleanLabel: this.predictionNotice()?.querySelector( 'button' )?.dataset.show,
				onToggle: ( optionKey ) => this.toggleResultsDisplayOption( optionKey ),
			},
		} ).concat( otherButtons );
	}

	addButtons() {
		super.addButtons();
		this.addActionsColumn();
	}

	/**
	 * The buttons that change results go in their own DataTables button group, in a column beside the table.
	 */
	addActionsColumn() {
		const buttons = buildScanResultsActionButtons( {
			onBulkAction: ( action ) => this.bulkTableAction.call( this, action ),
			onIgnoreAll: this.folders ? null : ( launcher ) => this.ignoreAllResults( launcher ),
			malwareRefresh: this._base_data.vars.malware_refresh === null ? null : {
				...this._base_data.vars.malware_refresh,
				onRefresh: ( launcher ) => this.refreshMalwareAssessments( launcher ),
			},
			assetActions: this._base_data.vars.asset_actions === null ? null : {
				...this._base_data.vars.asset_actions,
				onAction: ( assetAction, launcher ) => this.runAssetAction( assetAction, launcher ),
			},
		} );
		const wrapper = this.$table.table().container();
		if ( buttons.length === 0 || !( wrapper instanceof HTMLElement ) || wrapper.parentElement === null ) {
			return;
		}

		new $.fn.dataTable.Buttons( this.$table, {
			name: 'results-actions',
			buttons: this.folders ? buttons.filter( button => button.name !== 'selected-repair' ) : buttons,
			dom: {
				container: {
					className: 'scan-results-actions__buttons',
				},
				button: {
					className: 'btn btn-sm',
				},
			},
		} );

		// The layout measures its own width, so the column sits beside the table only when there's room for both.
		const layout = document.createElement( 'div' );
		layout.className = 'scan-results-layout';
		const grid = document.createElement( 'div' );
		grid.className = 'scan-results-layout__grid';
		layout.append( grid );
		wrapper.parentElement.insertBefore( layout, wrapper );
		grid.append( wrapper );

		const column = document.createElement( 'div' );
		column.className = 'scan-results-actions';
		column.setAttribute( 'role', 'group' );
		column.setAttribute( 'aria-label', 'Actions for these results' );

		// How many are selected, said politely as it changes, since the actions depend on it.
		this.selectionStatusEl = document.createElement( 'p' );
		this.selectionStatusEl.className = 'scan-results-actions__status';
		this.selectionStatusEl.setAttribute( 'role', 'status' );
		this.selectionStatusEl.setAttribute( 'aria-live', 'polite' );

		const container = this.$table.buttons( 'results-actions', null ).container().get( 0 );
		if ( this.folders ) {
			column.append( this.folders.element );
		}
		column.append( this.selectionStatusEl, container );
		grid.append( column );
		this.addActionHeadings( container );
	}

	/**
	 * A small heading over each group in the column: what acts on the selection, on all results, and the
	 * scan's own tools.
	 * @param {HTMLElement} container
	 */
	addActionHeadings( container ) {
		const headings = {
			selected: 'Selected',
			all: 'All results',
			// The scan's own tools are only there for the malware scan's refresh.
			tools: 'Malware scan',
			asset: this._base_data.vars.asset_actions === null ? '' : this._base_data.vars.asset_actions.heading,
		};
		const starts = [
			[ 'selected', container.querySelector( '.btn' ) ],
			...[ ...container.querySelectorAll( '[data-scan-results-group-start]' ) ].map(
				( button ) => [ button.getAttribute( 'data-scan-results-group-start' ), button ]
			),
		];
		starts.forEach( ( [ key, button ] ) => {
			if ( button instanceof HTMLElement && headings[ key ] ) {
				const heading = document.createElement( 'p' );
				heading.className = 'scan-results-actions__heading';
				heading.textContent = headings[ key ];
				button.before( heading );
			}
		} );
	}

	/**
	 * A link goes straight there; anything else is confirmed first, then sent, and the results reload after.
	 */
	async runAssetAction( assetAction, launcher ) {
		if ( assetAction.kind === 'href' ) {
			window.location.href = assetAction.href;
			return null;
		}

		if ( assetAction.confirm_text !== '' && !( await shieldServices.dialog().confirm( {
			title: shieldStrings.string( 'dialog_confirm_title' ),
			message: assetAction.confirm_text,
			cancelLabel: shieldStrings.string( 'cancel' ),
			danger: true,
			launcher,
		} ) ) ) {
			return null;
		}

		// Reinstalling takes a while and mustn't be interrupted, so it holds the page with what it's doing.
		const processing = assetAction.processing_text !== ''
			? shieldServices.dialog().processing( { message: assetAction.processing_text, launcher } )
			: null;
		return this.sendTableActionRequest( this.$table, JSON.parse( assetAction.ajax_action_json ), 'Communications error with site.', {
			reloadTableOnSuccess: true,
			resetPaging: false,
			launcher,
		} ).finally( () => processing?.close() );
	}

	async ignoreFolder( group, extension, launcher ) {
		if ( !group?.can_ignore || this.folders.pending || this.$table.search() || this.$table.rows( { selected: true } ).count() ) {
			return;
		}
		const data = ObjectOps.ObjClone( this._base_data.ajax.table_action );
		Object.assign( data, { sub_action: 'preview_folder', folder: group.key, extension } );
		const draw = this.folders.draw;
		this.folders.pending = true;
		try {
			const response = await new AjaxService().send( data, true, true );
			if ( !response?.success ) {
				this.showErrorMessage( this.extractResponseMessage( response, 'Unable to check folder results.' ), launcher );
				return;
			}
			const { count, token } = this.extractResponseData( response );
			if ( draw !== this.folders.draw || this.$table.rows( { selected: true } ).count() ) {
				return;
			}
			if ( !count || count !== this.$table.page.info().recordsDisplay ) {
				this.tableReload();
				this.showErrorMessage( 'Results changed. Review the refreshed list and try again.', launcher );
				return;
			}
			const type = extension ? ' ' + extension.toUpperCase() : '';
			const scope = group.direct ? 'Direct files only.' : 'Includes subfolders.';
			const confirmed = await shieldServices.dialog().confirm( {
				title: 'Ignore ' + count.toLocaleString() + type + ' results?',
				message: group.label + ' — ' + scope + ' Applies across all pages. Future files will still be scanned. You can restore these results from Ignored.',
				cancelLabel: shieldStrings.string( 'cancel' ),
				launcher,
			} );
			if ( confirmed && draw === this.folders.draw ) {
				data.sub_action = 'ignore_folder';
				data.token = token;
				const result = await this.sendTableActionRequest( this.$table, data, 'Unable to ignore results.', {
					launcher,
					ignoredFolderDraw: draw,
				} );
				if ( result?.success === false && this.extractResponseData( result ).table_reload ) {
					this.tableReload();
				}
			}
		}
		finally {
			this.folders.pending = false;
		}
	}

	ignoreAllResults( launcher ) {
		const data = ObjectOps.ObjClone( this._base_data.ajax.table_action );
		data.sub_action = 'ignore_all';
		return this.sendTableActionRequest( this.$table, data, 'Communications error with site.', {
			resetPaging: false,
			launcher,
		} );
	}

	rowSelectionChanged() {
		syncScanResultsSelectionButtons( this.$table );
		this.syncSelectionStatus();
		this.syncDynamicUi();
	}

	syncSelectionStatus() {
		if ( !( this.selectionStatusEl instanceof HTMLElement ) ) {
			return;
		}
		const count = this.$table.rows( { selected: true } ).count();
		this.folders?.syncAction( this.$table );
		const text = count === 0 ? 'Select results to act on them' : ( count === 1 ? '1 selected' : `${count} selected` );
		if ( this.selectionStatusEl.textContent !== text ) {
			this.selectionStatusEl.textContent = text;
		}
		const allIgnore = this.$table.button( 'all-ignore:name' );
		if ( allIgnore.node()?.length > 0 ) {
			allIgnore.enable( ( this.$table.page.info()?.recordsDisplay || 0 ) > 0 );
		}
	}

	refreshMalwareAssessments( launcher ) {
		if ( this.malwareRefreshPending ) {
			return;
		}

		this.malwareRefreshPending = true;
		const button = this.$table.button( 'refresh-malware-assessments:name' );
		button.disable();
		const data = ObjectOps.ObjClone( this._base_data.ajax.table_action );
		data.sub_action = 'refresh_malware_assessments';

		return this.sendTableActionRequest( this.$table, data, 'Communications error with site.', {
			resetPaging: false,
			launcher,
		} ).then( ( resp ) => {
			if ( resp?.success === false && this.extractResponseData( resp ).table_reload === true ) {
				this.tableReload( this.$table, { resetPaging: false } );
				this.el.dispatchEvent( new CustomEvent( 'shield:scan-results-changed', { bubbles: true } ) );
			}
		} ).catch( () => null ).finally( () => {
			this.malwareRefreshPending = false;
			button.enable();
		} );
	}

	tableReload( datatableOrSettings = null, options = {} ) {
		if ( this.folders ) {
			this.folders.refresh = true;
			if ( options.ignoredFolderDraw === this.folders.draw ) {
				this.folders.afterIgnore();
			}
		}
		super.tableReload( datatableOrSettings, options );
	}

	datatablesAjaxRequest( data, callback, settings ) {
		this.folders?.request( data );
		const reqData = ObjectOps.ObjClone( this._base_data.ajax.table_action );
		reqData.sub_action = 'retrieve_table_data';
		reqData.table_data = data;

		return ( new AjaxService() )
			.send( reqData, false, true )
			.then( ( resp ) => {
				if ( this.folders && data.draw !== this.folders.draw ) {
					return;
				}
				if ( this.handleDatatableAjaxResponse( resp, callback, settings ) ) {
					if ( this.folders ) {
						this.folders.update( this.extractResponseData( resp ).datatable_data );
						this.folders.syncAction( this.$table );
					}
					this.updateDisplayNoticeFromResponse( resp );
					this.dispatchScanResultsChangedIfNeeded( resp );
				}
			} );
	}

	bulkTableAction( action, RIDs = [], launcher = null ) {
		if ( RIDs.length === 0 ) {
			RIDs = [ 'ignore', 'unignore' ].includes( action )
				? this.getSelectedRIDsForScanResultAction( action )
				: this.getSelectedRIDs();
		}

		if ( RIDs.length > 0 ) {
			const data = ObjectOps.ObjClone( this._base_data.ajax.table_action );
			data.sub_action = action;
			data.rids = RIDs;

			this.sendTableActionRequest(
				this.$table,
				data,
				'Communications error with site.',
				{
					resetPaging: false,
					launcher,
				}
			);
		}
	}

	getSelectedRIDsForScanResultAction( action ) {
		const RIDs = [];
		const targetIgnoredState = action === 'unignore';

		this.$table
			.rows( { selected: true } )
			.every( function () {
				const rowData = this.data() || {};
				if ( Boolean( rowData.is_ignored ) === targetIgnoredState ) {
					RIDs.push( rowData.rid );
				}
			} );

		return RIDs;
	}

	toggleResultsDisplayOption( optionKey ) {
		this.applyResultsDisplayOptions( {
			...this.resultsDisplayOptions,
			[ optionKey ]: !this.resultsDisplayOptions[ optionKey ],
			ignored_only: false,
		} );
		this.tableReload();
	}

	applyResultsDisplayOptions( options ) {
		this._base_data.ajax.table_action.results_display_options = options;

		if ( this.el instanceof HTMLTableElement ) {
			this.el.dataset.resultsDisplayOptions = JSON.stringify( this.resultsDisplayOptions );
		}

		if ( this.$table ) {
			const settings = this.$table.settings?.()[ 0 ] || null;
			if ( settings && settings.oLanguage ) {
				Object.assign( settings.oLanguage, this.getFilterAwareLanguage() );
			}
		}
	}

	syncDynamicUi() {
		if ( this.$table ) {
			syncScanResultsDisplayButtons( this.$table, this.resultsDisplayOptions );
		}
	}

	dispatchScanResultsChangedIfNeeded( resp ) {
		const datatableData = this.extractResponseData( resp ).datatable_data || {};
		if ( datatableData.scan_results_changed !== true || !( this.el instanceof HTMLTableElement ) ) {
			return;
		}

		this.el.dispatchEvent( new CustomEvent( 'shield:scan-results-changed', {
			bubbles: true,
			detail: {
				datatable_data: datatableData,
			}
		} ) );
	}

	updateDisplayNoticeFromResponse( resp ) {
		if ( !( this.el instanceof HTMLTableElement ) ) {
			return;
		}

		const notice = this.extractResponseData( resp ).datatable_data?.display_notice || null;
		const container = this.el
			.closest( '.investigate-table-panel, .shield-card' )
			?.querySelector( '[data-scan-results-display-notice="1"]' );
		if ( !( container instanceof HTMLElement ) || notice === null || typeof notice !== 'object' ) {
			return;
		}

		const predictions = this.predictionNotice();
		if ( predictions ) {
			predictions.classList.toggle( 'd-none', !notice.predicted_clean_text );
			predictions.querySelector( 'span' ).textContent = notice.predicted_clean_text;
			predictions.querySelector( 'button' ).textContent = notice.predicted_clean_toggle;
		}

		container.classList.forEach( ( className ) => {
			if ( className.indexOf( 'alert-' ) === 0 ) {
				container.classList.remove( className );
			}
		} );
		container.classList.add( `alert-${ notice.status }` );
		container.classList.toggle( 'd-none', notice.is_visible !== true );
		container.dataset.scanResultsDisplayNoticeMode = notice.mode;
		container.dataset.scanResultsDisplayNoticeIgnoredCount = String( notice.ignored_count );
		container.textContent = notice.text;
	}

	getFilterAwareLanguage() {
		const message = this.predictionNotice()
			? 'No results match the current display filters.'
			: 'No results match the current display filters. Use Display results to show ignored, repaired, or deleted results.';
		return {
			emptyTable: message,
			zeroRecords: message,
		};
	}
}
