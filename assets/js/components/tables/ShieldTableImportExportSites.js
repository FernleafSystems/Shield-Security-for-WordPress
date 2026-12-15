import { ShieldTableBase } from "./ShieldTableBase";
import { Popover } from "bootstrap";
import { Html } from "../../util/Html";

export class ShieldTableImportExportSites extends ShieldTableBase {

	getTableSelector() {
		return '#ShieldTable-ImportExportSites';
	}

	run() {
		super.run();
		this.bindSyncDetailsPopovers();
		this.bindFilters();
		this.startAutoRefresh();
	}

	/**
	 * The filters this table sends with each load: one sync state and one queue status at most. The server reads
	 * them from the same field the standard filter panes use.
	 */
	selectedFilters() {
		this.filters = this.filters || { sync_state: '', queue_status_key: '' };
		return this.filters;
	}

	datatablesAjaxRequest( data, callback, settings ) {
		data.searchPanes = {};
		Object.entries( this.selectedFilters() ).forEach( ( [ filter, value ] ) => {
			if ( value !== '' ) {
				data.searchPanes[ filter ] = [ value ];
			}
		} );

		// Loads can overlap, such as a filter chosen while a refresh is under way, and their replies can arrive
		// out of order. Only the newest load's reply is shown, so the rows always match the filters.
		const load = this.latestLoad = ( this.latestLoad || 0 ) + 1;
		return super.datatablesAjaxRequest( data, ( json ) => {
			if ( load === this.latestLoad ) {
				callback( json );
			}
		}, settings );
	}

	/**
	 * Every load brings the statuses sites currently have and how many have each, and the filters are drawn from
	 * that: the sync states as a row of tabs, the queue statuses as a dropdown.
	 */
	bindFilters() {
		const container = this.resolveTableContainer();
		if ( container === null ) {
			return;
		}

		this.$table.on( 'xhr.dt.shieldFilters', ( e, settings, json ) => this.drawFilters( json ) );
		this.drawFilters( this.$table.ajax.json() );

		container.addEventListener( 'click', ( event ) => {
			const tab = event.target instanceof Element ? event.target.closest( '[data-import-export-sync-state]' ) : null;
			if ( tab instanceof HTMLElement && container.contains( tab ) ) {
				this.selectFilter( 'sync_state', tab.dataset.importExportSyncState );
			}
		} );
		container.addEventListener( 'change', ( event ) => {
			if ( event.target instanceof HTMLSelectElement && event.target.matches( '[data-import-export-queue-filter]' ) ) {
				this.selectFilter( 'queue_status_key', event.target.value );
			}
		} );
	}

	selectFilter( filter, value ) {
		if ( this.selectedFilters()[ filter ] !== value ) {
			this.selectedFilters()[ filter ] = value;
			this.drawFilters( this.$table.ajax.json() );
			this.tableReload();
		}
	}

	drawFilters( json ) {
		const container = this.resolveTableContainer();
		// Nothing has loaded yet when this is first called.
		const filters = json?.searchPanes;
		if ( container === null || !filters ) {
			return;
		}

		const selected = this.selectedFilters();
		const strings = this._base_data.strings;
		const states = [ {
			label: strings.filter_all,
			value: '',
			count: filters.total,
			count_label: filters.total_label,
		} ].concat( filters.options.sync_state );
		const queues = filters.options.queue_status_key;

		// Drawn again only when something changed, so a routine reload doesn't disturb a filter that's in use.
		const drawn = JSON.stringify( [ states, queues, selected ] );
		if ( drawn === this.filtersDrawn ) {
			return;
		}
		this.filtersDrawn = drawn;

		const statesEl = container.querySelector( '.import-export-sites-states' );
		if ( statesEl instanceof HTMLElement ) {
			// Redrawing replaces the tabs, so the one that had the keyboard focus is given it back.
			const focused = statesEl.contains( document.activeElement ) ? document.activeElement.dataset.importExportSyncState : null;
			const list = document.createElement( 'div' );
			list.className = 'shield-tabs__list';
			states.forEach( ( state ) => {
				const tab = document.createElement( 'button' );
				tab.type = 'button';
				tab.className = 'shield-tabs__tab' + ( state.value === selected.sync_state ? ' is-current' : '' );
				tab.dataset.importExportSyncState = state.value;
				tab.setAttribute( 'aria-pressed', state.value === selected.sync_state ? 'true' : 'false' );
				// The number is shown on its own; a screen reader is given it in words in its place.
				const count = document.createElement( 'span' );
				count.className = 'import-export-sites-states__count';
				count.setAttribute( 'aria-hidden', 'true' );
				count.textContent = String( state.count );
				const spokenCount = document.createElement( 'span' );
				spokenCount.className = 'visually-hidden';
				spokenCount.textContent = state.count_label;
				tab.append( state.label, count, ' ', spokenCount );
				list.append( tab );
			} );
			statesEl.setAttribute( 'role', 'group' );
			statesEl.setAttribute( 'aria-label', strings.filter_sync_label );
			statesEl.replaceChildren( list );
			if ( focused !== null ) {
				Array.from( list.children ).find( ( tab ) => tab.dataset.importExportSyncState === focused )?.focus();
			}
		}

		const queueEl = container.querySelector( '.import-export-sites-queue' );
		if ( queueEl instanceof HTMLElement ) {
			const hadFocus = queueEl.contains( document.activeElement );
			const select = document.createElement( 'select' );
			select.className = 'form-select form-select-sm';
			select.dataset.importExportQueueFilter = '1';
			select.setAttribute( 'aria-label', strings.filter_queue_label );
			[ { label: strings.filter_queue_any, value: '' } ].concat( queues ).forEach( ( queue ) => {
				const option = document.createElement( 'option' );
				option.value = queue.value;
				option.textContent = queue.value === '' ? queue.label : `${queue.label} (${queue.count})`;
				option.selected = queue.value === selected.queue_status_key;
				select.append( option );
			} );
			// With one queue status across every site there's nothing to choose between.
			queueEl.hidden = queues.length < 2 && selected.queue_status_key === '';
			queueEl.replaceChildren( select );
			if ( hadFocus ) {
				select.focus();
			}
		}
	}

	startAutoRefresh() {
		const container = this.resolveTableContainer();
		if ( container !== null ) {
			const timer = window.setInterval( () => {
				if ( !document.hidden && document.hasFocus()
					 && this.$el.is( ':visible' )
					 && container.getAttribute( 'aria-busy' ) !== 'true' ) {
					this.tableReload( null, { resetPaging: false } );
				}
			}, 60000 );
			this.$table.one( 'destroy.dt.shieldAutoRefresh', () => window.clearInterval( timer ) );
		}
	}

	getButtons() {
		let buttons = super.getButtons();
		buttons.push( {
			// As on the scan results: selects the rows on show, or deselects them once they're all selected.
			// Buttons print their text as HTML.
			text: Html.Escape( this._base_data.strings.select_all_label ),
			name: 'all-select',
			className: 'action select-all btn-outline-secondary mb-2',
			action: ( e, dt ) => {
				if ( this.isEverythingSelected() ) {
					dt.rows().deselect();
				}
				else {
					dt.rows().select();
				}
			}
		}, {
			text: Html.Escape( this._base_data.strings.queue_label ),
			name: 'queue-sync',
			className: 'action selected-action queue-sync btn-outline-primary mb-2',
			action: () => this.bulkTableAction( 'queue_sync' )
		}, {
			// Buttons print their text as HTML.
			text: Html.Escape( this._base_data.strings.retry_invitation_label ),
			name: 'retry-invitation',
			className: 'action selected-action retry-invitation btn-outline-primary mb-2',
			action: () => this.bulkTableAction( 'retry_invitation' )
		}, {
			text: Html.Escape( this._base_data.strings.remove_label ),
			name: 'bulk-remove',
			className: 'action selected-action bulk-remove btn-outline-warning mb-2',
			action: async ( e, dt, node ) => this.bulkRemoveManagedSites( this.resolveButtonLauncher( node ) )
		} );
		return buttons;
	}

	bindEvents() {
		super.bindEvents();
		shieldEventsHandler_Main.add_Click( '[data-import-export-site-action]', ( targetEl ) => {
			const button = targetEl.closest( '[data-import-export-site-action]' );
			this.bulkTableAction( button.dataset.importExportSiteAction, [ button.dataset.rid ], { launcher: button } );
		} );
		shieldEventsHandler_Main.add_Click( '[data-import-export-site-delete]', async ( targetEl ) => {
			await this.deleteManagedSite( targetEl );
		} );
		shieldEventsHandler_Main.add_Click( '[data-import-export-site-repair]', async ( targetEl ) => {
			await this.repairManagedSite( targetEl );
		} );
		shieldEventsHandler_Main.addHandler(
			'hidden.bs.offcanvas',
			'.offcanvas.offcanvas_import_export_sites_authorise_urls',
			() => this.tableReload()
		);
	}

	buildDatatableConfig() {
		let cfg = super.buildDatatableConfig();
		// The sync-state tabs; then the search, the queue filter and the pages on one line; then the buttons and the table.
		cfg.dom = '<"import-export-sites-states shield-tabs shield-tabs--configure">r<"shield-dt-nav"f<"import-export-sites-queue">p><"shield-dt-buttons"B>tip';
		cfg.pageLength = 100;
		return cfg;
	}

	async deleteManagedSite( targetEl ) {
		const button = targetEl instanceof Element ? targetEl.closest( '[data-import-export-site-delete]' ) : null;
		if ( !( button instanceof HTMLElement ) ) {
			return;
		}

		const rid = button.dataset.rid;
		if ( typeof rid !== 'string' || rid.length < 1 ) {
			return;
		}

		const dialog = shieldServices.dialog();
		const confirmed = await dialog.confirm( {
			message: this._base_data.strings.remove_site_confirm,
			confirmLabel: dialog.resolveConfirmLabel( button ),
			danger: true,
			launcher: button,
		} );
		if ( !confirmed ) {
			return;
		}

		this.bulkTableAction( 'delete_site', [ rid ], { launcher: button } );
	}

	async repairManagedSite( targetEl ) {
		const button = targetEl instanceof Element ? targetEl.closest( '[data-import-export-site-repair]' ) : null;
		if ( !( button instanceof HTMLElement ) ) {
			return;
		}

		const rid = button.dataset.rid;
		if ( typeof rid !== 'string' || rid.length < 1 ) {
			return;
		}

		const dialog = shieldServices.dialog();
		const confirmed = await dialog.confirm( {
			message: this._base_data.strings.repair_site_confirm,
			confirmLabel: dialog.resolveConfirmLabel( button ),
			launcher: button,
		} );
		if ( !confirmed ) {
			return;
		}

		this.bulkTableAction( 'repair_connection', [ rid ], { launcher: button } );
	}

	async bulkRemoveManagedSites( launcher = null ) {
		const rids = this.getSelectedRIDs();
		if ( rids.length < 1 ) {
			return;
		}

		const dialog = shieldServices.dialog();
		const confirmed = await dialog.confirm( {
			message: this._base_data.strings.remove_selected_sites_confirm,
			confirmLabel: dialog.resolveConfirmLabel( launcher ),
			danger: true,
			launcher,
		} );
		if ( !confirmed ) {
			return;
		}

		this.bulkTableAction( 'delete_site', rids, { launcher } );
	}

	bindSyncDetailsPopovers() {
		const container = this.resolveTableContainer();
		if ( !( container instanceof HTMLElement ) || container.dataset.shieldSyncDetailsPopoverBound === '1' ) {
			return;
		}

		container.dataset.shieldSyncDetailsPopoverBound = '1';
		container.addEventListener( 'click', ( event ) => {
			const target = event.target instanceof Element
				? event.target.closest( '[data-shield-sync-details-trigger="1"]' )
				: null;
			if ( !( target instanceof HTMLElement ) || !container.contains( target ) ) {
				return;
			}

			event.preventDefault();
			this.hideOtherSyncDetailsPopovers( container, target );
			Popover.getOrCreateInstance( target, {
				trigger: 'manual',
				html: true,
				sanitize: false,
				placement: 'left',
				container: document.body,
				customClass: 'import-export-sync-details-popover',
				title: target.dataset.shieldSyncDetailsTitle,
				content: target.dataset.shieldSyncDetails,
			} ).toggle();
		} );
	}

	hideOtherSyncDetailsPopovers( container, currentTarget ) {
		container.querySelectorAll( '[data-shield-sync-details-trigger="1"]' ).forEach( ( target ) => {
			if ( target !== currentTarget ) {
				Popover.getInstance( target )?.hide();
			}
		} );
	}

	addButtons() {
		super.addButtons();
		this.syncSelectedActionButtons();
	}

	rowSelectionChanged() {
		this.syncSelectedActionButtons();
	}

	isEverythingSelected() {
		const total = this.$table.rows().count();
		return total > 0 && this.$table.rows( { selected: true } ).count() >= total;
	}

	syncSelectedActionButtons() {
		// One button selects all, or deselects all once everything is selected; its name says which it will do.
		const strings = this._base_data.strings;
		const toggle = this.$table.button( 'all-select:name' );
		toggle.text( Html.Escape( this.isEverythingSelected() ? strings.deselect_all_label : strings.select_all_label ) );
		toggle.enable( this.$table.rows().count() > 0 );

		const rows = this.$table.rows( { selected: true } ).nodes().toArray();
		const eligible = action => rows.some( row => row.querySelector( '[data-import-export-site-action="' + action + '"]' ) );
		this.$table.button( 'queue-sync:name' ).enable( eligible( 'queue_sync' ) );
		this.$table.button( 'retry-invitation:name' ).enable( eligible( 'retry_invitation' ) );
		this.$table.button( 'bulk-remove:name' ).enable( rows.length > 0 );
	}
}
