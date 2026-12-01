import { BaseAutoExecComponent } from "../BaseAutoExecComponent";
import { Forms } from "../../util/Forms";
import { ConfigureZoneTools } from "../mode/ConfigureZoneTools";
import { OptionsFormSubmit } from "./OptionsFormSubmit";
import { sendEncodedOptionsSave } from "./OptionsSaveRequest";
import { ShieldOverlay } from "../ui/ShieldOverlay";

/**
 * One save bar for a Configure zone page. Every open component form on the page saves in a
 * single request, so related changes in different components never need separate saves.
 *
 * The same option can appear in more than one component (e.g. a shared on/off switch), so an
 * edit is mirrored into every copy on the page before the forms are merged for saving.
 */
export class ConfigureSaveBar extends BaseAutoExecComponent {

	static ROOT_SELECTOR = '[data-configure-diagnosis="1"]';

	run() {
		document.addEventListener( 'shield:options-dirty-change', ( evt ) => this.refreshFor( evt.target ) );
		document.addEventListener( 'change', ( evt ) => this.mirrorDuplicates( evt.target ) );
		document.addEventListener( 'input', ( evt ) => this.mirrorDuplicates( evt.target ) );

		// Capture phase, so a zone form's own submit (e.g. Enter in a text field) never saves just one component.
		document.addEventListener( 'submit', ( evt ) => {
			const root = this.rootFor( evt.target );
			if ( root !== null ) {
				evt.preventDefault();
				evt.stopImmediatePropagation();
				this.save( root );
			}
		}, true );

		shieldEventsHandler_Main.add_Click( '[data-configure-savebar-save="1"]', ( button ) => {
			const root = this.rootFor( button );
			root !== null && this.save( root );
		} );
		shieldEventsHandler_Main.add_Click( '[data-configure-savebar-discard="1"]', ( button ) => {
			const root = this.rootFor( button );
			root !== null && this.discard( root );
		} );

		// The bar keeps clear of the page head, which moves as the page scrolls (capture catches any scrolling
		// container) and changes height as its notices are dismissed.
		const alignVisibleBars = () => document.querySelectorAll( '[data-configure-savebar="1"]:not([hidden])' ).forEach( ( bar ) => {
			const root = bar.closest( ConfigureSaveBar.ROOT_SELECTOR );
			root instanceof HTMLElement && this.alignToRoot( root, bar );
		} );
		window.addEventListener( 'resize', alignVisibleBars );
		document.addEventListener( 'scroll', alignVisibleBars, { capture: true, passive: true } );
		const pageHead = document.getElementById( 'PageHead-Apto' );
		pageHead !== null && new ResizeObserver( alignVisibleBars ).observe( pageHead );

		window.addEventListener( 'beforeunload', ( evt ) => {
			if ( document.querySelector( `${ConfigureSaveBar.ROOT_SELECTOR} .shield-option-item.is-dirty` ) !== null ) {
				evt.preventDefault();
				evt.returnValue = '';
			}
		} );
	}

	/**
	 * @param {EventTarget|null} target
	 * @return {HTMLElement|null}
	 */
	rootFor( target ) {
		const root = target instanceof Element ? target.closest( ConfigureSaveBar.ROOT_SELECTOR ) : null;
		return root instanceof HTMLElement && root.querySelector( '[data-configure-savebar="1"]' ) !== null ? root : null;
	}

	/**
	 * @param {HTMLElement} root
	 * @return {HTMLFormElement[]}
	 */
	dirtyForms( root ) {
		return [ ...root.querySelectorAll( 'form.options_form_for' ) ].filter(
			( form ) => form instanceof HTMLFormElement && form.querySelector( '.shield-option-item.is-dirty' ) !== null
		);
	}

	refreshFor( target ) {
		const root = this.rootFor( target );
		if ( root === null ) {
			return;
		}
		const bar = root.querySelector( '[data-configure-savebar="1"]' );
		const dirtyKeys = new Set(
			[ ...root.querySelectorAll( '.shield-option-item.is-dirty' ) ].map( ( item ) => item.dataset.optionKey || '' )
		);
		const count = dirtyKeys.size;
		bar.hidden = count === 0;
		if ( count === 0 ) {
			document.documentElement.style.removeProperty( '--shield-actionbar-bottom' );
			return;
		}

		const template = count === 1 ? bar.dataset.countOne : bar.dataset.countMany;
		bar.querySelector( '[data-configure-savebar-count="1"]' ).textContent = String( template || '%s' ).replace( '%s', String( count ) );
		bar.querySelector( '[data-configure-savebar-where="1"]' ).textContent = [ ...new Set( this.dirtyForms( root ).map(
			( form ) => form.closest( '.shield-detail-item--configure' )?.querySelector( '.shield-detail-row__title' )?.textContent?.trim() || ''
		) ) ].filter( ( title ) => title.length > 0 ).join( ', ' );
		// Placed once its text is in, as the bar's width decides how far it can sit from the viewport's edges.
		this.alignToRoot( root, bar );
	}

	/**
	 * The bar is fixed to the top of the viewport (an ancestor scroll container defeats position: sticky),
	 * so it is centred over the zone it belongs to, though never closer than the gutter to either edge of the
	 * viewport. It sits in the page body's stacking context, beneath the page head and its notices, so it is kept
	 * below whatever of the page head is still in view.
	 */
	alignToRoot( root, bar ) {
		const rect = root.getBoundingClientRect();
		const gutter = 16;
		const half = bar.offsetWidth / 2;
		const viewportWidth = document.documentElement.clientWidth;
		const centre = Math.min( Math.max( rect.left + ( rect.width / 2 ), half + gutter ), viewportWidth - half - gutter );
		bar.style.left = `${centre}px`;
		const headBottom = document.getElementById( 'PageHead-Apto' )?.getBoundingClientRect().bottom || 0;
		bar.style.setProperty( '--shield-actionbar-clearance', `${Math.max( 0, headBottom )}px` );
		// A message shown while the bar is in view is placed beneath it, wherever the bar ends up and however
		// many lines it takes.
		document.documentElement.style.setProperty( '--shield-actionbar-bottom', `${bar.offsetTop + bar.offsetHeight}px` );
	}

	/**
	 * Copies an edit into the other copies of the same option on this page.
	 * @param {EventTarget|null} control
	 */
	mirrorDuplicates( control ) {
		const root = this.rootFor( control );
		if ( root === null || control.dataset?.configureMirroring === '1'
			 || !( control instanceof HTMLInputElement || control instanceof HTMLSelectElement || control instanceof HTMLTextAreaElement )
			 || !control.name || control.closest( '.shield-option-control-col' ) === null ) {
			return;
		}

		// Radios (panel sliders and choices) are mirrored like checkboxes: the same choice in another form.
		const isCheck = control instanceof HTMLInputElement && ( control.type === 'checkbox' || control.type === 'radio' );
		root.querySelectorAll( `form.options_form_for [name="${CSS.escape( control.name )}"]` ).forEach( ( copy ) => {
			if ( copy === control || ( isCheck && copy.value !== control.value ) || copy.form === control.form
				 || ( copy instanceof HTMLInputElement && copy.type === 'hidden' ) ) {
				return;
			}
			if ( isCheck ) {
				if ( copy.checked === control.checked ) {
					return;
				}
				copy.checked = control.checked;
			}
			else {
				if ( copy.value === control.value ) {
					return;
				}
				copy.value = control.value;
			}
			copy.dataset.configureMirroring = '1';
			copy.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			delete copy.dataset.configureMirroring;
		} );
	}

	/**
	 * @param {HTMLElement} root
	 */
	save( root ) {
		const bar = root.querySelector( '[data-configure-savebar="1"]' );
		const forms = this.dirtyForms( root );
		if ( forms.length === 0 || bar.dataset.busy === '1' ) {
			return;
		}

		const mismatch = forms.map( ( form ) => OptionsFormSubmit.findPasswordMismatch( form ) ).find( ( field ) => field !== null );
		if ( mismatch ) {
			mismatch.classList.add( 'is-invalid' );
			shieldServices.dialog().message( { message: bar.dataset.pinMismatch, launcher: mismatch } );
			return;
		}

		const actionKey = forms[ 0 ].dataset.optionsSaveAction;
		if ( !actionKey || !( actionKey in this._base_data.ajax ) ) {
			return;
		}

		// Forms list their keys in a hidden field; the merged request must carry the union.
		const keys = new Set();
		const formData = {};
		forms.forEach( ( form ) => {
			const data = Forms.Serialize( form );
			String( data.all_opts_keys || '' ).split( ',' ).filter( ( key ) => key.length > 0 ).forEach( ( key ) => keys.add( key ) );
			Object.assign( formData, data );
		} );
		formData.all_opts_keys = [ ...keys ].join( ',' );

		const saveButton = bar.querySelector( '[data-configure-savebar-save="1"]' );
		const saveLabel = saveButton.textContent;
		bar.dataset.busy = '1';
		saveButton.disabled = true;
		saveButton.textContent = bar.dataset.savingLabel || saveLabel;

		sendEncodedOptionsSave( this._base_data.ajax[ actionKey ], formData )
		.then( ( resp ) => {
			if ( resp?.success !== true ) {
				// Nothing was saved, so the changes stay as they are, still marked unsaved, ready to save again.
				// The site gives its own reason when it refuses a save; a request that never got an answer has none.
				if ( typeof resp?.success !== 'boolean' ) {
					shieldServices.notification().showMessage( bar.dataset.saveFailed, false );
				}
				return;
			}
			if ( resp.data.page_reload ) {
				// The AJAX service reloads the page once its message has been seen. Nothing is unsaved any more,
				// so that reload mustn't raise the browser's unsaved-changes warning. Until then the page is
				// covered: what it shows, such as a PIN still to be set, is from before the save.
				forms.forEach( ( form ) => this.markSaved( form ) );
				this.refreshFor( forms[ 0 ] );
				this.returnHereOnReload( root );
				ShieldOverlay.Show();
				return;
			}
			if ( root.closest( '[data-configure-landing="1"]' ) === null ) {
				// Elsewhere (such as Reports) the forms stay: what was saved is now what each control is compared
				// against, so nothing reads as unsaved.
				forms.forEach( ( form ) => this.markSaved( form ) );
				this.refreshFor( forms[ 0 ] );
			}
			else {
				forms.forEach( ( form ) => form.querySelectorAll( '.shield-option-item.is-dirty' ).forEach( ( item ) => item.classList.remove( 'is-dirty' ) ) );
			}
			// The Configure landing reloads the whole zone after a save, refreshing issues and every form.
			forms[ 0 ].dispatchEvent( new CustomEvent( 'shield:expansion-form-saved', { bubbles: true } ) );
		} )
		.catch( () => null )
		.finally( () => {
			delete bar.dataset.busy;
			saveButton.disabled = false;
			saveButton.textContent = saveLabel;
		} );
	}

	/**
	 * Puts the goal and its open topic into the page's address, so the reload a save asks for comes back to them
	 * rather than to Configure's first page.
	 * @param {HTMLElement} root
	 */
	returnHereOnReload( root ) {
		if ( root.closest( '[data-configure-landing="1"]' ) === null ) {
			return;
		}
		const url = new URL( window.location.href );
		url.searchParams.set( 'zone', root.dataset.configureZone );
		// Whatever topic or setting the address named when the page was opened no longer applies.
		url.searchParams.delete( 'row_key' );
		url.searchParams.delete( 'config_item' );
		const rowKey = ConfigureZoneTools.openRowKey( root );
		if ( rowKey.length > 0 ) {
			url.searchParams.set( 'row_key', rowKey );
		}
		window.history.replaceState( window.history.state, '', url );
	}

	/**
	 * @param {HTMLFormElement} form
	 */
	markSaved( form ) {
		form.querySelectorAll( 'input, select, textarea' ).forEach( ( control ) => {
			if ( control instanceof HTMLInputElement && [ 'checkbox', 'radio' ].includes( control.type ) ) {
				control.defaultChecked = control.checked;
			}
			else if ( control instanceof HTMLSelectElement ) {
				[ ...control.options ].forEach( ( option ) => option.defaultSelected = option.selected );
			}
			else if ( control instanceof HTMLInputElement || control instanceof HTMLTextAreaElement ) {
				control.defaultValue = control.value;
			}
		} );
		form.querySelectorAll( '.shield-option-item.is-dirty' ).forEach( ( item ) => {
			item.classList.remove( 'is-dirty' );
			item.querySelector( '[data-option-unsaved="1"]' )?.setAttribute( 'hidden', '' );
		} );
	}

	/**
	 * @param {HTMLElement} root
	 */
	discard( root ) {
		this.dirtyForms( root ).forEach( ( form ) => {
			form.reset();
			form.querySelectorAll( '.shield-option-control-col [name]' ).forEach( ( control ) => {
				control.dataset.configureMirroring = '1';
				control.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				delete control.dataset.configureMirroring;
			} );
		} );
	}
}
