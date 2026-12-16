/** Folder counts are for the whole view. Search and file type narrow only the file table. */
export class WpContentFilters {

	constructor( onFilter, onIgnore ) {
		this.onFilter = onFilter;
		this.element = document.createElement( 'div' );
		this.element.className = 'wp-content-filters';
		this.element.hidden = true;
		// All labels from scanned paths are inserted as text below.
		this.element.innerHTML = `
			<div class="scan-results-actions__heading">Folders</div>
			<input type="search" class="form-control form-control-sm" aria-label="Find a folder" placeholder="Find a folder">
			<div class="wp-content-filters__list" role="group" aria-label="Filter by folder"></div>
			<select class="form-select form-select-sm wp-content-filters__compact" aria-label="Filter by folder"></select>
			<select class="form-select form-select-sm" aria-label="Filter by file type"></select>
			<button type="button" class="btn btn-sm btn-outline-secondary"></button>`;
		this.list = this.element.querySelector( '.wp-content-filters__list' );
		this.search = this.element.querySelector( 'input' );
		const selects = this.element.querySelectorAll( 'select' );
		this.folder = selects[ 0 ];
		this.type = selects[ 1 ];
		this.pending = false;
		this.restoreFocus = false;
		this.ignore = this.element.querySelector( 'button' );
		this.search.oninput = () => this.renderFolders();
		this.folder.onchange = () => this.chooseFolder( this.folder.value );
		this.type.onchange = () => this.onFilter();
		this.ignore.onclick = () => onIgnore( this.selected, this.type.value, this.ignore );
		this.refresh = true;
	}

	get selected() {
		return this.groups?.find( group => group.key === this.folder.value );
	}

	request( data ) {
		this.draw = data.draw;
		this.ignore.disabled = true;
		if ( this.refresh ) {
			data.load_folders = 1;
		}
		data.folder = this.folder.value;
		data.extension = this.type.value;
	}

	// Reload the remaining results directly, without first requesting the emptied selection.
	afterIgnore() {
		if ( !this.type.value || Object.keys( this.selected.types ).length === 1 ) {
			this.folder.value = '';
		}
		this.type.value = '';
		this.restoreFocus = true;
	}

	update( data ) {
		this.ignore.disabled = false;
		if ( data.folders ) {
			this.refresh = false;
			this.groups = data.folders;
			const key = this.folder.value;
			const type = this.type.value;
			this.element.hidden = this.groups.length === 1;
			this.search.hidden = this.groups.length <= 9; // All folders plus eight individual choices.
			this.search.value = '';
			this.renderFolders();
			this.renderTypes();
			if ( this.restoreFocus ) {
				this.restoreFocus = false;
				this.focusFolder();
			}
			// A mutation may have emptied the selected folder or file type.
			if ( !this.element.hidden && ( key !== this.folder.value || type !== this.type.value ) ) {
				this.onFilter();
			}
		}
	}

	focusFolder() {
		const active = this.list.querySelector( '[aria-pressed=true]' );
		if ( active instanceof HTMLElement && active.offsetWidth ) {
			active.focus();
		}
		else {
			this.folder.focus();
		}
	}

	chooseFolder( key ) {
		this.folder.value = key;
		this.search.value = '';
		this.renderFolders();
		this.type.value = '';
		this.renderTypes();
		this.onFilter();
	}

	renderFolders() {
		// A folder can disappear on refresh. Fall back to the All folders choice.
		const current = this.selected?.key ?? '';
		const query = this.search.value.trim().toLowerCase();
		this.list.replaceChildren();
		this.folder.replaceChildren();
		for ( const { key, label, count } of this.groups ) {
			if ( key && key !== current && !label.toLowerCase().includes( query ) ) {
				continue;
			}
			const number = count.toLocaleString();
			this.folder.add( new Option( label + ' (' + number + ')', key, false, key === current ) );
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.setAttribute( 'aria-pressed', String( key === current ) );
			const badge = document.createElement( 'span' );
			badge.textContent = number;
			button.append( label, badge );
			button.onclick = () => {
				this.chooseFolder( key );
				this.focusFolder();
			};
			this.list.append( button );
		}
	}

	renderTypes() {
		const current = this.type.value;
		this.type.replaceChildren( new Option( 'All file types', '' ) );
		for ( const [ ext, count ] of Object.entries( this.selected.types ) ) {
			this.type.add( new Option( ext.toUpperCase() + ' (' + count.toLocaleString() + ')', ext, false, ext === current ) );
		}
	}

	syncAction( table ) {
		const count = table.page.info().recordsDisplay;
		this.ignore.hidden = !this.selected?.can_ignore || !count
			|| !!table.search() || table.rows( { selected: true } ).count() > 0;
		const type = this.type.value ? ' ' + this.type.value.toUpperCase() : '';
		this.ignore.textContent = 'Ignore ' + count.toLocaleString() + type + ' in this folder';
	}
}
