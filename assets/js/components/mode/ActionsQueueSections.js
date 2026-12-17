import { BaseAutoExecComponent } from "../BaseAutoExecComponent";
import { AjaxService } from "../services/AjaxService";
import { ObjectOps } from "../../util/ObjectOps";

/**
 * The Actions Queue landing lists each lane as a collapsible section, or as tabs. The choice of
 * sections or tabs is stored per user; the landing may be re-rendered after actions, so all state
 * lives in the markup and handlers are delegated.
 */
export class ActionsQueueSections extends BaseAutoExecComponent {

	static ROOT_SELECTOR = '[data-actions-queue-sections="1"]';

	run() {
		shieldEventsHandler_Main.add_Click( '[data-actions-queue-section-toggle="1"]', ( head ) => {
			const root = head.closest( ActionsQueueSections.ROOT_SELECTOR );
			if ( root?.dataset.view === 'tabs' ) {
				return;
			}
			const body = document.getElementById( head.getAttribute( 'aria-controls' ) || '' );
			const isOpen = head.getAttribute( 'aria-expanded' ) === 'true';
			head.setAttribute( 'aria-expanded', String( !isOpen ) );
			body && ( body.hidden = isOpen );
		} );

		// A folded box opens and closes from its heading.
		shieldEventsHandler_Main.add_Click( '[data-actions-queue-box-toggle]', ( toggle ) => {
			const body = document.getElementById( toggle.getAttribute( 'aria-controls' ) || '' );
			const isOpen = toggle.getAttribute( 'aria-expanded' ) === 'true';
			toggle.setAttribute( 'aria-expanded', String( !isOpen ) );
			body && ( body.hidden = isOpen );
		} );

		shieldEventsHandler_Main.add_Click( '[data-actions-queue-tab]', ( tab ) => {
			this.selectTab( tab.closest( ActionsQueueSections.ROOT_SELECTOR ), tab.dataset.actionsQueueTab || '' );
		} );

		shieldEventsHandler_Main.add_Keydown( '[data-actions-queue-tab]', ( tab, evt ) => {
			if ( evt.key !== 'ArrowRight' && evt.key !== 'ArrowLeft' ) {
				return;
			}
			const tabs = [ ...tab.parentElement.querySelectorAll( '[data-actions-queue-tab]' ) ];
			const next = tabs[ ( tabs.indexOf( tab ) + ( evt.key === 'ArrowRight' ? 1 : tabs.length - 1 ) ) % tabs.length ];
			this.selectTab( tab.closest( ActionsQueueSections.ROOT_SELECTOR ), next.dataset.actionsQueueTab || '' );
			next.focus();
		}, false );

		shieldEventsHandler_Main.add_Click( '[data-actions-queue-view]', ( button ) => {
			// The choice sits on the breadcrumb line, outside the sections it switches.
			const root = button.closest( ActionsQueueSections.ROOT_SELECTOR ) || document.querySelector( ActionsQueueSections.ROOT_SELECTOR );
			this.setView( root, button.dataset.actionsQueueView || 'sections' );
		} );

		// A link to one kind of problem, such as from the admin bar, names it: it's opened and shown once it's there.
		const params = new URLSearchParams( window.location.search );
		this.focusKind = params.get( 'aq_focus' ) || '';
		this.linkedSection = params.get( 'aq_section' ) || '';

		// The landing is re-rendered after actions, bringing its own choice each time; it always moves up.
		this.initializeSections();
		this.focusLinkedKind();
		new MutationObserver( () => {
			this.initializeSections();
			this.focusLinkedKind();
		} ).observe( document.body, { childList: true, subtree: true } );
	}

	/**
	 * Opens the section (or tab) and folded box holding the linked kind of problem, scrolls to it and highlights it
	 * briefly. A kind listed in a lane has a box of its own; one that's passing is a single tile, by its group key.
	 * "ignored", from a count of ignored items, links to the first group listing ignored items, with them shown.
	 */
	focusLinkedKind() {
		if ( this.focusKind === '' ) {
			return;
		}
		const isIgnored = this.focusKind === 'ignored';
		const key = CSS.escape( this.focusKind );
		const target = isIgnored
			? document.querySelector( `${ActionsQueueSections.ROOT_SELECTOR} [data-actions-queue-box-toggle^="ignored:"]` )
				?.closest( '[data-actions-queue-group-key]' )
			: document.querySelector( `${ActionsQueueSections.ROOT_SELECTOR} [data-actions-queue-kind="${key}"]` )
				|| document.querySelector( `${ActionsQueueSections.ROOT_SELECTOR} [data-actions-queue-group-key="${key}"]` );
		if ( !( target instanceof HTMLElement ) ) {
			return;
		}
		this.focusKind = '';

		const root = target.closest( ActionsQueueSections.ROOT_SELECTOR );
		const section = target.closest( '[data-actions-queue-section-key]' );
		if ( root.dataset.view === 'tabs' ) {
			this.selectTab( root, section.dataset.actionsQueueSectionKey );
		}
		else {
			const head = section.querySelector( '[data-actions-queue-section-toggle="1"]' );
			head.getAttribute( 'aria-expanded' ) === 'false' && head.click();
		}
		const boxToggle = target.querySelector( isIgnored
			? '[data-actions-queue-box-toggle^="ignored:"][aria-expanded="false"]'
			: '[data-actions-queue-box-toggle]:not([data-actions-queue-box-toggle^="ignored:"])[aria-expanded="false"]'
		);
		boxToggle instanceof HTMLElement && boxToggle.click();

		target.scrollIntoView( { block: 'center', behavior: window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' } );
		target.classList.add( 'is-linked' );
		setTimeout( () => target.classList.remove( 'is-linked' ), 4000 );
	}

	// A refresh replaces the sections and restores the selection before this observer runs.
	initializeSections() {
		const root = document.querySelector( ActionsQueueSections.ROOT_SELECTOR );
		const view = root?.querySelector( '.actions-queue-sections__view' );
		const nav = document.querySelector( '[data-operator-step-tabs="1"]' );
		if ( !view || !nav ) {
			return;
		}
		this.syncCurrentTab( root );
		if ( this.linkedSection ) {
			const section = root.querySelector( '[data-actions-queue-section-key="' + CSS.escape( this.linkedSection ) + '"]' );
			this.linkedSection = '';
			if ( section ) {
				this.selectTab( root, section.dataset.actionsQueueSectionKey );
				if ( root.dataset.view === 'sections' ) {
					section.querySelector( '[data-actions-queue-section-toggle][aria-expanded="false"]' )?.click();
					section.scrollIntoView( { block: 'center' } );
				}
			}
		}

		// Move the layout choice up to the breadcrumb line, replacing any moved there before.
		nav.querySelectorAll( ':scope > .actions-queue-sections__view' ).forEach( ( old ) => old.remove() );
		nav.insertBefore( view, nav.querySelector( ':scope > .operator-step-tabs__actions' ) );
	}

	syncCurrentTab( root ) {
		const landing = root.closest( '[data-actions-landing]' );
		if ( landing ) {
			const selected = root.querySelector( '[data-actions-queue-tab][aria-selected="true"]' );
			landing.dataset.actionsCurrentTab = root.dataset.view === 'tabs' ? selected?.dataset.actionsQueueTab || '' : '';
		}
	}

	/**
	 * @param {HTMLElement|null} root
	 * @param {string} key
	 */
	selectTab( root, key ) {
		if ( !( root instanceof HTMLElement ) ) {
			return;
		}
		root.querySelectorAll( '[data-actions-queue-tab]' ).forEach( ( tab ) => {
			const isSelected = tab.dataset.actionsQueueTab === key;
			tab.setAttribute( 'aria-selected', String( isSelected ) );
			tab.tabIndex = isSelected ? 0 : -1;
		} );
		root.querySelectorAll( '[data-actions-queue-section-key]' ).forEach( ( section ) => {
			section.dataset.tabSelected = section.dataset.actionsQueueSectionKey === key ? '1' : '0';
		} );
		this.syncCurrentTab( root );
	}

	/**
	 * @param {HTMLElement|null} root
	 * @param {string} view
	 */
	setView( root, view ) {
		if ( !( root instanceof HTMLElement ) || ![ 'sections', 'tabs' ].includes( view ) ) {
			return;
		}
		root.dataset.view = view;
		root.classList.toggle( 'actions-queue-sections--tabs', view === 'tabs' );
		root.classList.toggle( 'actions-queue-sections--sections', view === 'sections' );
		document.querySelectorAll( '[data-actions-queue-view]' ).forEach(
			( button ) => button.setAttribute( 'aria-pressed', String( button.dataset.actionsQueueView === view ) )
		);
		// Tabs always show their section in full; sections keep whichever were open or collapsed.
		root.querySelectorAll( '[data-actions-queue-section-toggle="1"]' ).forEach( ( head ) => {
			const body = document.getElementById( head.getAttribute( 'aria-controls' ) || '' );
			body && ( body.hidden = view === 'sections' && head.getAttribute( 'aria-expanded' ) !== 'true' );
		} );
		if ( view === 'tabs' ) {
			const selected = root.querySelector( '[data-actions-queue-tab][aria-selected="true"]' );
			this.selectTab( root, selected?.dataset.actionsQueueTab || '' );
		}
		else {
			this.syncCurrentTab( root );
		}

		try {
			const action = JSON.parse( root.dataset.setViewAction || '{}' );
			if ( !ObjectOps.IsEmpty( action ) ) {
				( new AjaxService() )
				.bg( ObjectOps.Merge( action, { pref_key: 'actions_queue_view', pref_value: view } ) )
				.catch( () => null );
			}
		}
		catch {
			return;
		}
	}
}
