// The ordinary option switches are the only saved state. Their rendered values are the comparison baseline.
export function setupAlertPicker( form ) {
	const root = form.querySelector( '[data-alert-picker]' );
	if ( !root ) {
		return;
	}

	const find = selector => root.querySelector( selector );
	const switches = find( '[data-switches]' );
	const preview = find( '[data-preview]' );
	const edit = find( '[data-customise]' );
	const back = find( '[data-restore]' );
	const fields = Array.from( switches.querySelectorAll( 'input[role="switch"]:enabled' ) );
	const choices = Array.from( root.querySelectorAll( '[data-keys]' ) );
	const matches = ( button, property ) => {
		const keys = button.dataset.keys.split( ' ' );
		return fields.every( field => field[ property ] === keys.includes( field.name ) );
	};
	const name = property => choices.find( button => matches( button, property ) )
		?.querySelector( '[data-name]' ).textContent ?? preview.dataset.custom;
	const rows = fields.map( field => {
		const row = find( 'template' ).content.firstElementChild.cloneNode( true );
		row.querySelector( '[data-label]' ).textContent = field.closest( '[data-option-key]' ).querySelector( '.option_label_name' ).textContent;
		return { field, row };
	} );

	function render() {
		const changed = find( '[data-changed]' );
		const enabled = find( '[data-enabled]' );
		const disabled = find( '[data-disabled]' );
		const editing = !switches.hidden;
		let count = 0;
		for ( const { field, row } of rows ) {
			const on = field.checked;
			const different = on !== field.defaultChecked;
			count += Number( on );
			row.firstElementChild.className = on ? 'bi bi-check-circle-fill text-success'
				: different ? 'bi bi-dash-circle-fill text-warning' : 'bi bi-dash-circle text-muted';
			row.querySelector( '.alert-picker__difference' ).hidden = !different;
			row.querySelector( '[data-from]' ).textContent = on ? switches.dataset.off : switches.dataset.on;
			const to = row.querySelector( '[data-to]' );
			to.textContent = on ? switches.dataset.on : switches.dataset.off;
			to.classList.toggle( 'is-stricter', on );
			to.classList.toggle( 'is-looser', !on );
			( different ? changed : on ? enabled : disabled ).append( row );
		}
		const dirty = changed.childElementCount > 0;
		choices.forEach( button => button.setAttribute( 'aria-pressed', String( matches( button, 'checked' ) ) ) );
		find( '[data-current]' ).textContent = name( 'defaultChecked' );
		find( '[data-title]' ).textContent = editing ? name( 'checked' ) : dirty ? preview.dataset.changes : preview.dataset.active;
		find( '[data-count]' ).textContent = count + ' / ' + fields.length;
		find( '[data-off-count]' ).textContent = disabled.childElementCount;
		find( 'details' ).hidden = !disabled.childElementCount;
		find( '[data-staying]' ).hidden = !dirty || !enabled.childElementCount;
		find( '[data-firewall-warning]' ).hidden = !fields.some( field => field.name === 'instant_alert_firewall_block' && field.checked );
		back.hidden = !dirty;
		edit.setAttribute( 'aria-expanded', String( editing ) );
		edit.firstElementChild.hidden = editing;
		edit.lastElementChild.hidden = !editing;
		preview.hidden = editing;
	}

	function apply( button ) {
		switches.hidden = true;
		const keys = button?.dataset.keys.split( ' ' );
		for ( const field of fields ) {
			const on = keys ? keys.includes( field.name ) : field.defaultChecked;
			if ( field.checked !== on ) {
				field.checked = on;
				field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		}
		render();
	}

	choices.forEach( button => button.addEventListener( 'click', () => apply( button ) ) );
	back.addEventListener( 'click', () => apply( null ) );
	edit.addEventListener( 'click', () => {
		switches.hidden = !switches.hidden;
		render();
	} );
	switches.addEventListener( 'change', () => {
		if ( !switches.hidden ) {
			render();
		}
	} );
	form.addEventListener( 'shield:expansion-form-saved', render );
	form.addEventListener( 'reset', () => queueMicrotask( render ) );
	switches.hidden = true;
	find( '[data-picker-controls]' ).hidden = false;
	render();
}
