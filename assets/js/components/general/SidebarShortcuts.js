import { Tooltip } from 'bootstrap';
import { BootstrapTooltips } from "../ui/BootstrapTooltips";
import { AjaxService } from "../services/AjaxService";

export class SidebarShortcuts {

	constructor( root ) {
		this.root = root;
		this.list = root.querySelector( '.shortcut-list' );
		this.add = root.querySelector( '.shortcut-add' );
		// Keep Bootstrap's aria-describedby on the wrapper, separate from the button's sharing reminder.
		this.tooltip = new Tooltip( this.add.parentElement, {
			title: () => this.tooltipText,
			placement: 'right',
			animation: false,
		} );
		this.choices = root.querySelector( '#ShieldShortcutChoices' );
		this.action = root.dataset.shortcutAction;
		this.hint = root.querySelector( '#ShieldShortcutSharing' );
		this.sharing = !this.hint.hidden;
		document.addEventListener( 'shield:import-export-profile-saved', evt => {
			this.sharing = evt.detail.shareShortcuts;
			this.refreshSharing();
		} );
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
		this.add.addEventListener( 'click', () => {
			if ( this.add.getAttribute( 'aria-disabled' ) === 'true' ) {
				return;
			}
			if ( this.directChoice ) {
				this.update( 'add', this.directChoice.dataset.shortcutAdd );
			}
			else {
				this.tooltip.hide();
				this.toggle( this.add, this.choices );
			}
		} );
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
		BootstrapTooltips.DisposeTooltipsWithin( this.list );
		this.list.replaceChildren();
		this.ids = new Set( items.map( item => item.id ) );
		for ( const item of items ) {
			const row = this.root.querySelector( 'template' ).content.firstElementChild.cloneNode( true );
			const link = row.querySelector( 'a' );
			link.href = item.href;
			link.querySelector( '.shortcut-icon' ).classList.add( item.icon );
			link.dataset.shortcut = item.id;
			link.querySelector( '.shortcut-name' ).textContent = item.label;
			link.querySelector( 'small' ).textContent = item.parent;
			row.querySelector( '.shortcut-synced' ).hidden = !item.synced;
			const remove = row.querySelector( '.shortcut-remove' );
			const confirm = row.querySelector( '.shortcut-confirm' );
			confirm.setAttribute( 'aria-label', confirm.querySelector( 'span' ).textContent + ' ' + item.label );
			remove.hidden = item.synced || !this.action;
			remove.setAttribute( 'aria-label', remove.dataset.bsTitle + ' ' + item.label );
			remove.addEventListener( 'click', () => {
				Tooltip.getInstance( remove )?.hide();
				this.toggle( remove, confirm );
			} );
			confirm.querySelector( '.shortcut-cancel' ).addEventListener( 'click', () => this.close( true ) );
			confirm.querySelector( '.shortcut-yes' ).addEventListener( 'click', () => this.update( 'remove', item.id ) );
			this.list.append( row );
		}
		BootstrapTooltips.RegisterNewTooltipsWithin( this.list );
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
		const available = this.choices.querySelectorAll( 'button:not([hidden])' );
		this.directChoice = available.length === 1 ? available[ 0 ] : null;
		this.add.setAttribute( 'aria-disabled', String( available.length === 0 ) );
		if ( available.length === 0 ) {
			const saved = this.action && ( this.ids.has( page ) || this.ids.has( tab ) );
			this.tooltipText = saved ? this.add.dataset.saved : this.add.dataset.disabled;
			this.add.setAttribute( 'aria-label', this.add.querySelector( 'span' ).textContent + '. ' + this.tooltipText );
		}
		else {
			// With two choices the whole page comes first, then its current tab.
			this.tooltipText = this.directChoice ? this.directChoice.dataset.addLabel : available[ 1 ].dataset.chooseLabel;
			this.add.setAttribute( 'aria-label', this.tooltipText );
		}
		this.tooltip.setContent( { '.tooltip-inner': this.tooltipText } );
		if ( available.length > 1 ) {
			this.add.setAttribute( 'aria-controls', this.choices.id );
			this.add.setAttribute( 'aria-expanded', 'false' );
		}
		else {
			this.add.removeAttribute( 'aria-controls' );
			this.add.removeAttribute( 'aria-expanded' );
		}
		this.refreshSharing();
		for ( const link of this.list.querySelectorAll( 'a' ) ) {
			link.classList.toggle( 'is-current', link.dataset.shortcut === ( this.ids.has( tab ) ? tab : page ) );
		}
	}

	refreshSharing() {
		const removing = this.trigger && this.trigger !== this.add;
		const target = removing ? this.panel : this.add;
		this.hint.hidden = !this.sharing;
		if ( removing ) {
			this.panel.querySelector( 'span' ).after( this.hint );
		}
		else {
			this.choices.before( this.hint );
		}
		if ( this.sharing ) {
			target.setAttribute( 'aria-describedby', this.hint.id );
		}
		else {
			target.removeAttribute( 'aria-describedby' );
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
			this.refreshSharing();
			panel.querySelector( 'button:not([hidden])' ).focus();
		}
	}

	close( focus = false ) {
		if ( this.trigger ) {
			this.panel.hidden = true;
			this.trigger.setAttribute( 'aria-expanded', 'false' );
			const trigger = this.trigger;
			this.trigger = null;
			this.refreshSharing();
			if ( focus ) {
				trigger.focus();
			}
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
					const target = saved || this.add;
					target.focus();
				}
			}
		}
		finally {
			this.busy = false;
			this.root.removeAttribute( 'aria-busy' );
		}
	}
}
