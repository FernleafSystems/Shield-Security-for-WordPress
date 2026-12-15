import { AjaxService } from "../services/AjaxService";

export class SidebarShortcuts {

	constructor( root ) {
		this.root = root;
		this.list = root.querySelector( '.shortcut-list' );
		this.add = root.querySelector( '.shortcut-add' );
		this.choices = root.querySelector( '#ShieldShortcutChoices' );
		this.action = root.dataset.shortcutAction;
		this.busy = false;
		this.group = root.dataset.shortcutGroup;
		// Configure can report the same tab again as its settings finish loading. Keep an open
		// choice panel in place until the user actually changes tabs.
		const changed = () => {
			if ( this.activeTab() !== this.tab ) {
				this.refresh();
			}
		};
		if ( this.group === 'import' ) {
			document.querySelector( '.import-export-tabs' )?.addEventListener( 'shown.bs.tab', changed );
		}
		else if ( this.group ) {
			this.attribute = 'data-' + this.group + '-current-tab';
			this.landing = document.querySelector( '[' + this.attribute + ']' );
			if ( this.landing ) {
				new MutationObserver( changed ).observe( this.landing, { attributeFilter: [ this.attribute ] } );
			}
		}
		this.render( JSON.parse( root.dataset.shortcutItems ) );
		this.add.addEventListener( 'click', () => this.toggle( this.add, this.choices ) );
		this.choices.addEventListener( 'click', evt => {
			const choice = evt.target.closest( '[data-shortcut-add]' );
			if ( choice && !choice.hidden ) {
				this.update( 'add', choice.dataset.shortcutAdd );
			}
		} );
		root.addEventListener( 'keydown', evt => {
			if ( evt.key === 'Escape' && this.trigger ) {
				evt.preventDefault();
				this.close( true );
			}
		} );
		for ( const event of [ 'click', 'focusin' ] ) {
			document.addEventListener( event, evt => {
				if ( this.trigger && !root.contains( evt.target ) ) {
					this.close();
				}
			} );
		}
	}

	render( items ) {
		this.list.replaceChildren();
		this.ids = new Set( items.map( item => item.id ) );
		for ( const item of items ) {
			const row = this.root.querySelector( 'template' ).content.firstElementChild.cloneNode( true );
			const link = row.querySelector( 'a' );
			link.href = item.href;
			link.dataset.shortcut = item.id;
			link.querySelector( '.shortcut-name' ).textContent = item.label;
			link.querySelector( 'small' ).textContent = item.parent;
			row.querySelector( '.shortcut-synced' ).hidden = !item.synced;
			const remove = row.querySelector( '.shortcut-remove' );
			const confirm = row.querySelector( '.shortcut-confirm' );
			confirm.setAttribute( 'aria-label', confirm.querySelector( 'span' ).textContent + ' ' + item.label );
			remove.hidden = item.synced || !this.action;
			remove.setAttribute( 'aria-label', remove.title + ' ' + item.label );
			remove.addEventListener( 'click', () => this.toggle( remove, confirm ) );
			confirm.querySelector( '.shortcut-cancel' ).addEventListener( 'click', () => this.close( true ) );
			confirm.querySelector( '.shortcut-yes' ).addEventListener( 'click', () => this.update( 'remove', item.id ) );
			this.list.append( row );
		}
		this.refresh();
	}

	activeTab() {
		const key = this.group === 'import'
			? document.querySelector( '[data-import-export-tab].active:not(.is-unavailable)' )?.dataset.importExportTab
			: this.landing?.getAttribute( this.attribute );
		return key ? this.group + ':' + key : '';
	}

	refresh() {
		this.close();
		const page = this.root.dataset.shortcutPage;
		const tab = this.activeTab();
		this.tab = tab;
		for ( const choice of this.choices.querySelectorAll( 'button' ) ) {
			const id = choice.dataset.shortcutAdd;
			choice.hidden = this.ids.has( id ) || ( id !== page && id !== tab );
		}
		this.add.hidden = !this.choices.querySelector( 'button:not([hidden])' );
		this.root.classList.toggle( 'is-empty', this.ids.size === 0 );
		this.root.hidden = this.ids.size === 0 && this.add.hidden;
		for ( const link of this.list.querySelectorAll( 'a' ) ) {
			link.classList.toggle( 'is-current', link.dataset.shortcut === ( this.ids.has( tab ) ? tab : page ) );
		}
	}

	toggle( trigger, panel ) {
		const open = trigger !== this.trigger;
		this.close();
		if ( open && !this.busy ) {
			this.trigger = trigger;
			this.panel = panel;
			trigger.setAttribute( 'aria-expanded', 'true' );
			panel.hidden = false;
			panel.querySelector( 'button:not([hidden])' ).focus();
		}
	}

	close( focus = false ) {
		if ( this.trigger ) {
			this.panel.hidden = true;
			this.trigger.setAttribute( 'aria-expanded', 'false' );
			if ( focus ) {
				this.trigger.focus();
			}
			this.trigger = null;
		}
	}

	async update( op, shortcut ) {
		if ( this.busy ) {
			return;
		}
		this.busy = true;
		this.root.setAttribute( 'aria-busy', 'true' );
		try {
			const response = await ( new AjaxService() ).send( { ...JSON.parse( this.action ), op, shortcut } );
			if ( Array.isArray( response?.data?.items ) ) {
				const focus = this.root.contains( document.activeElement );
				this.render( response.data.items );
				if ( focus ) {
					const saved = this.list.querySelector( '[data-shortcut="' + shortcut + '"]' );
					const target = saved || ( this.add.hidden ? this.list.querySelector( 'a' ) : this.add );
					( target || this.root.parentElement.querySelector( '.sidebar-guidance button' ) )?.focus();
				}
			}
		}
		finally {
			this.busy = false;
			this.root.removeAttribute( 'aria-busy' );
		}
	}
}
