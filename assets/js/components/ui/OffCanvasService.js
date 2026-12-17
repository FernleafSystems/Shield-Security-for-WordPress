import { Offcanvas } from "bootstrap";
import { BaseComponent } from "../BaseComponent";
import { ObjectOps } from "../../util/ObjectOps";
import { AjaxService } from "../services/AjaxService";
import { UiContentActivator } from "./UiContentActivator";
import { BootstrapTooltips } from "./BootstrapTooltips";
import { focusElement } from "./ShieldA11y";

export class OffCanvasService extends BaseComponent {

	static bsCanvas;
	static canvasTracker;
	static closingAll = false;
	static offCanvasEl;
	static rootOpenerEl;
	/**
	 * Which render is the current one: a response for any other arrived too late, as the drawer has moved on.
	 */
	static renderToken = 0;
	/**
	 * How each drawer looked when another was opened from it, by its place in canvasTracker, to show beneath that one.
	 * @type {Array<{html:string, width:number, scrollTop:number}>}
	 */
	static beneath = [];
	/**
	 * How much of the drawer beneath shows, at most.
	 */
	static BENEATH_SHOWN = 120;
	static HISTORY_MODE_PUSH = 'push';
	static HISTORY_MODE_REPLACE = 'replace';

	init() {
		OffCanvasService.canvasTracker = [];
		OffCanvasService.offCanvasEl = document.getElementById( 'AptoOffcanvas' ) || false;
		OffCanvasService.rootOpenerEl = null;
		this.exec();
	}

	canRun() {
		return OffCanvasService.offCanvasEl;
	}

	run() {
		OffCanvasService.bsCanvas = new Offcanvas( OffCanvasService.offCanvasEl );

		OffCanvasService.offCanvasEl.addEventListener( 'shown.bs.offcanvas', () => {
			UiContentActivator.activateBootstrapTabsWithin( OffCanvasService.offCanvasEl );
			UiContentActivator.activateCurrentSubtree( OffCanvasService.offCanvasEl );
		} );

		// The close button leaves the drawers altogether. Bootstrap hides the drawer from a capturing listener on the
		// document, so this listens on the window, which captures first.
		window.addEventListener( 'click', ( evt ) => {
			if ( evt.target instanceof Element
				 && OffCanvasService.offCanvasEl.contains( evt.target )
				 && evt.target.closest( '[data-bs-dismiss="offcanvas"]' ) ) {
				OffCanvasService.closingAll = true;
			}
		}, true );

		// Clicking outside a drawer opened from another, or Escape, closes only that one, back to the one beneath.
		// Otherwise closing leaves the drawers altogether. It's settled as the drawer starts to close, so a drawer
		// opened while it closes is the one that counts.
		OffCanvasService.offCanvasEl.addEventListener( 'hide.bs.offcanvas', ( evt ) => {
			const back = OffCanvasService.ShouldGoBack();
			OffCanvasService.closingAll = false;
			if ( evt.defaultPrevented ) {
				return;
			}
			if ( back ) {
				evt.preventDefault();
				OffCanvasService.Back().finally();
				return;
			}
			OffCanvasService.canvasTracker = [];
			OffCanvasService.renderToken++;
			OffCanvasService.drawBeneath( false );
		} );

		OffCanvasService.offCanvasEl.addEventListener( 'hidden.bs.offcanvas', () => {
			OffCanvasService.closingAll = false;
			UiContentActivator.disposeBootstrapTabsWithin( OffCanvasService.offCanvasEl );

			const openerEl = OffCanvasService.rootOpenerEl;
			OffCanvasService.rootOpenerEl = null;
			if ( !focusElement( openerEl ) && openerEl instanceof HTMLElement ) {
				// A contextual menu closes when its action opens the offcanvas.
				focusElement( openerEl.closest( '.dropdown-menu' )?.parentElement?.querySelector( '[data-bs-toggle="dropdown"]' ) );
			}
		} );
	}

;

	static RenderCanvas( canvasProperties = {}, options = {} ) {
		const request = ObjectOps.ObjClone( canvasProperties );
		const isOpen = OffCanvasService.canvasTracker.length > 0;
		if ( !isOpen ) {
			OffCanvasService.captureRootOpener( options.launcher );
		}
		const historyMode = OffCanvasService.normalizeHistoryMode( options.historyMode );
		OffCanvasService.updateHistory( request, historyMode );
		// Opening one drawer from another moves forward into it.
		return OffCanvasService.renderRequest(
			request,
			isOpen && historyMode === OffCanvasService.HISTORY_MODE_PUSH ? 'forward' : ''
		);
	};

	/**
	 * Whether the drawer shown was opened from another, which Back returns to.
	 */
	static HasPrevious() {
		return OffCanvasService.canvasTracker.length > 1;
	}

	// A cancelled close must leave the previous drawer available.
	static ShouldGoBack() {
		return !OffCanvasService.closingAll && OffCanvasService.HasPrevious();
	}

	static onBackClick( event ) {
		if ( !event.defaultPrevented ) {
			OffCanvasService.Back().finally();
		}
	}

	/**
	 * Returns to the drawer this one was opened from, drawn afresh.
	 */
	static Back() {
		if ( OffCanvasService.HasPrevious() ) {
			OffCanvasService.canvasTracker.pop();
			return OffCanvasService.renderRequest(
				OffCanvasService.canvasTracker[ OffCanvasService.canvasTracker.length - 1 ],
				'back'
			);
		}
		return Promise.resolve( false );
	}

	static captureRootOpener( launcher = null ) {
		if ( OffCanvasService.isValidRootOpener( launcher ) ) {
			OffCanvasService.rootOpenerEl = launcher;
			return;
		}

		const activeEl = OffCanvasService.offCanvasEl instanceof HTMLElement
			? OffCanvasService.offCanvasEl.ownerDocument.activeElement
			: document.activeElement;
		OffCanvasService.rootOpenerEl = OffCanvasService.isValidRootOpener( activeEl ) ? activeEl : null;
	}

	static isValidRootOpener( element ) {
		return element instanceof HTMLElement
			&& OffCanvasService.offCanvasEl instanceof HTMLElement
			&& element.isConnected
			&& element !== element.ownerDocument.body
			&& element !== element.ownerDocument.documentElement
			&& !OffCanvasService.offCanvasEl.contains( element );
	}

	static normalizeHistoryMode( historyMode = '' ) {
		return historyMode === OffCanvasService.HISTORY_MODE_REPLACE
			? OffCanvasService.HISTORY_MODE_REPLACE
			: OffCanvasService.HISTORY_MODE_PUSH;
	}

	static updateHistory( request, historyMode ) {
		if (
			historyMode === OffCanvasService.HISTORY_MODE_REPLACE
			&& OffCanvasService.canvasTracker.length > 0
		) {
			OffCanvasService.canvasTracker[ OffCanvasService.canvasTracker.length - 1 ] = request;
		}
		else {
			OffCanvasService.canvasTracker.push( request );
		}
	}

	/**
	 * @param {Object} request
	 * @param {''|'forward'|'back'} transition which way the drawer moves, when it moves from one to another
	 */
	static renderRequest( request, transition = '' ) {
		if ( transition === 'forward' ) {
			OffCanvasService.beneath[ OffCanvasService.canvasTracker.length - 2 ] = OffCanvasService.snapshot();
		}
		UiContentActivator.disposeBootstrapTabsWithin( OffCanvasService.offCanvasEl );
		BootstrapTooltips.DisposeTooltipsWithin( OffCanvasService.offCanvasEl );
		OffCanvasService.offCanvasEl.replaceChildren( OffCanvasService.buildLoadingContent() );
		OffCanvasService.drawBeneath( transition === 'forward' );
		OffCanvasService.offCanvasEl.classList.forEach( ( cls ) => {
			if ( cls.startsWith( 'offcanvas_' ) ) {
				OffCanvasService.offCanvasEl.classList.remove( cls );
			}
		} );
		OffCanvasService.bsCanvas.show();
		const token = ++OffCanvasService.renderToken;

		return ( new AjaxService() )
		.send( request, false )
		.then( ( resp ) => {
			if ( token !== OffCanvasService.renderToken ) {
				return false;
			}
			if ( resp?.success && typeof resp?.data?.html === 'string' ) {
				OffCanvasService.offCanvasEl.classList.add( request.render_slug );
				UiContentActivator.disposeBootstrapTabsWithin( OffCanvasService.offCanvasEl );
				BootstrapTooltips.DisposeTooltipsWithin( OffCanvasService.offCanvasEl );
				OffCanvasService.offCanvasEl.innerHTML = resp.data.html;
				OffCanvasService.drawBeneath( false );
				if ( !OffCanvasService.validateOffcanvasAccessibility() ) {
					return OffCanvasService.handleRenderFailure(
						'The requested panel could not be displayed.'
					);
				}
				if ( OffCanvasService.HasPrevious() ) {
					OffCanvasService.addBackButton();
				}
				if ( transition === 'back' ) {
					OffCanvasService.offCanvasEl.dispatchEvent( new CustomEvent( 'shield:offcanvas-return' ) );
				}
				if ( transition !== '' ) {
					OffCanvasService.offCanvasEl.querySelector( ':scope > .offcanvas-body' )
						?.classList.add( transition === 'back' ? 'offcanvas-body--back' : 'offcanvas-body--forward' );
					// Keyboard focus moves with the drawer: to the way back, or on returning, to the drawer itself.
					focusElement( transition === 'forward'
						? OffCanvasService.offCanvasEl.querySelector( ':scope > .offcanvas-header .offcanvas-back' )
						: OffCanvasService.offCanvasEl );
				}
				if ( OffCanvasService.offCanvasEl.classList.contains( 'show' ) ) {
					UiContentActivator.activateBootstrapTabsWithin( OffCanvasService.offCanvasEl );
					UiContentActivator.activateCurrentSubtree( OffCanvasService.offCanvasEl );
				}
				return true;
			}
			console.log( resp );
			return OffCanvasService.handleRenderFailure( OffCanvasService.extractErrorMessage( resp ) );
		} )
		.catch( ( error ) => {
			if ( token !== OffCanvasService.renderToken ) {
				return false;
			}
			console.log( error );
			return OffCanvasService.handleRenderFailure(
				'There was a problem displaying the page.'
			);
		} );
	}

	/**
	 * The drawer as it looks now, kept to show beneath the one opened from it. It's a picture of the drawer, not the
	 * drawer: without IDs or data attributes, no script acts on it, and a chart is kept as an image, as a canvas copies
	 * blank. A canvas drawn with another site's image can't be read, so it stays blank.
	 */
	static snapshot() {
		const el = OffCanvasService.offCanvasEl;
		const copy = document.createElement( 'div' );
		el.querySelectorAll( ':scope > :not(.offcanvas-beneath)' ).forEach( ( node ) => copy.appendChild( node.cloneNode( true ) ) );
		const charts = el.querySelectorAll( ':scope > :not(.offcanvas-beneath) canvas' );
		copy.querySelectorAll( 'canvas' ).forEach( ( canvas, i ) => {
			const img = document.createElement( 'img' );
			img.alt = '';
			try {
				img.src = charts[ i ].toDataURL();
			}
			catch ( e ) {
			}
			img.style.width = `${charts[ i ].offsetWidth}px`;
			img.style.height = `${charts[ i ].offsetHeight}px`;
			canvas.replaceWith( img );
		} );
		copy.querySelectorAll( '*' ).forEach( ( node ) => {
			Array.from( node.attributes )
				 .filter( ( attr ) => attr.name === 'id' || attr.name.startsWith( 'data-' ) )
				 .forEach( ( attr ) => node.removeAttribute( attr.name ) );
		} );
		// Out of the tab order too: Bootstrap's focus trap looks past inert for the drawer's first and last controls.
		copy.querySelectorAll( 'a, button, input, textarea, select, details, [tabindex], [contenteditable]' )
			.forEach( ( node ) => node.setAttribute( 'tabindex', '-1' ) );
		return {
			html: copy.innerHTML,
			width: el.offsetWidth,
			scrollTop: el.querySelector( ':scope > .offcanvas-body' )?.scrollTop || 0,
		};
	}

	/**
	 * A drawer opened from another lies on top of it: the one beneath shows to its left, as it was, darkened, and
	 * clicking it goes back to it. Without room beside the drawer, as on a phone, only the way back shows.
	 * The picture sits in .offcanvas-beneath, inside the drawer, for the drawer's styles: the drawer's own header and
	 * body are its direct children, so look for them there.
	 * @param {boolean} slideIn whether the drawer beneath has just been left, so moves out from under the new one
	 */
	static drawBeneath( slideIn ) {
		const el = OffCanvasService.offCanvasEl;
		const depth = OffCanvasService.canvasTracker.length;
		OffCanvasService.beneath.length = Math.min( OffCanvasService.beneath.length, Math.max( 0, depth - 1 ) );
		el.querySelector( ':scope > .offcanvas-beneath' )?.remove();

		const shot = depth > 1 ? OffCanvasService.beneath[ depth - 2 ] : undefined;
		const shown = Math.min( OffCanvasService.BENEATH_SHOWN, Math.floor( el.getBoundingClientRect().left ) );
		if ( shot === undefined || shown < 24 ) {
			return;
		}

		const layer = document.createElement( 'div' );
		layer.className = 'offcanvas-beneath';
		layer.setAttribute( 'aria-hidden', 'true' );
		layer.style.width = `${shown}px`;
		const drawer = document.createElement( 'div' );
		drawer.className = 'offcanvas-beneath__drawer';
		drawer.inert = true;
		drawer.style.width = `${shot.width}px`;
		drawer.innerHTML = shot.html;
		layer.appendChild( drawer );
		layer.addEventListener( 'click', OffCanvasService.onBackClick );
		if ( slideIn ) {
			layer.classList.add( 'is-entering' );
		}
		el.appendChild( layer );

		const body = drawer.querySelector( ':scope > .offcanvas-body' );
		if ( body ) {
			body.scrollTop = shot.scrollTop;
		}
		if ( slideIn ) {
			requestAnimationFrame( () => requestAnimationFrame( () => layer.classList.remove( 'is-entering' ) ) );
		}
	}

	/**
	 * A drawer opened from another starts its header with a way back, styled as its close button is.
	 */
	static addBackButton() {
		const header = OffCanvasService.offCanvasEl.querySelector( ':scope > .offcanvas-header' );
		if ( header instanceof HTMLElement && header.querySelector( '.offcanvas-back' ) === null ) {
			const label = OffCanvasService.localizedString( 'back', 'Back' );
			const back = document.createElement( 'button' );
			back.type = 'button';
			back.className = 'offcanvas-back';
			back.setAttribute( 'aria-label', label );
			back.title = label;
			back.innerHTML = '<i class="bi bi-arrow-left" aria-hidden="true"></i>';
			back.addEventListener( 'click', OffCanvasService.onBackClick );
			header.prepend( back );
		}
	}

	static validateOffcanvasAccessibility() {
		const offcanvas = OffCanvasService.offCanvasEl;
		if ( !( offcanvas instanceof HTMLElement ) || !offcanvas.hasAttribute( 'tabindex' ) ) {
			return false;
		}

		const labelId = String( offcanvas.getAttribute( 'aria-labelledby' ) || '' ).trim();
		const labelEl = labelId.length > 0 ? offcanvas.ownerDocument.getElementById( labelId ) : null;
		if ( !( labelEl instanceof HTMLElement ) || String( labelEl.textContent || '' ).trim().length < 1 ) {
			return false;
		}

		return Array.from( offcanvas.querySelectorAll( '[data-bs-dismiss="offcanvas"]' ) )
		.every( ( control ) => OffCanvasService.hasAccessibleControlLabel( control ) );
	}

	static hasAccessibleControlLabel( control ) {
		if ( !( control instanceof HTMLElement ) ) {
			return false;
		}

		return [
			control.getAttribute( 'aria-label' ),
			control.getAttribute( 'title' ),
			control.textContent,
		].some( ( label ) => String( label || '' ).trim().length > 0 );
	}

	static handleRenderFailure( message ) {
		const openMessage = () => shieldServices.dialog().message( {
			title: OffCanvasService.localizedString( 'request_failed', 'Request Failed' ),
			message: message,
			launcher: OffCanvasService.resolveDialogLauncher(),
			showTitle: true,
		} ).then( () => false );

		OffCanvasService.canvasTracker = [];
		if ( !( OffCanvasService.offCanvasEl instanceof HTMLElement )
			|| (
				!OffCanvasService.offCanvasEl.classList.contains( 'show' )
				&& !OffCanvasService.offCanvasEl.classList.contains( 'showing' )
			) ) {
			return openMessage();
		}

		return new Promise( ( resolve ) => {
			OffCanvasService.offCanvasEl.addEventListener( 'hidden.bs.offcanvas', () => {
				resolve( openMessage() );
			}, { once: true } );
			OffCanvasService.CloseCanvas();
		} );
	}

	static resolveDialogLauncher() {
		return document.activeElement instanceof HTMLElement ? document.activeElement : null;
	}

	static extractErrorMessage( resp ) {
		const message = resp?.data?.error || resp?.data?.message;
		return typeof message === 'string' && message.length > 0
			? message
			: 'There was a problem displaying the page.';
	}

	static localizedString( key, fallback ) {
		return typeof shieldStrings !== 'undefined' && typeof shieldStrings.string === 'function'
			? shieldStrings.string( key ) || fallback
			: fallback;
	}

	static buildLoadingContent() {
		const fragment = document.createDocumentFragment();
		const header = document.createElement( 'div' );
		header.className = 'offcanvas-header';
		const title = document.createElement( 'h2' );
		title.className = 'offcanvas-title h5';
		title.id = 'AptoOffcanvasLabel';
		title.textContent = typeof shieldStrings !== 'undefined' && typeof shieldStrings.string === 'function'
			? shieldStrings.string( 'loading' ) || 'Loading'
			: 'Loading';
		header.appendChild( title );
		const closeButton = document.createElement( 'button' );
		closeButton.type = 'button';
		closeButton.className = 'btn-close';
		closeButton.setAttribute( 'data-bs-dismiss', 'offcanvas' );
		closeButton.setAttribute( 'aria-label', typeof shieldStrings !== 'undefined' && typeof shieldStrings.string === 'function'
			? shieldStrings.string( 'close' ) || 'Close'
			: 'Close' );
		header.appendChild( closeButton );

		const body = document.createElement( 'div' );
		body.className = 'offcanvas-body';
		const spinner = document.getElementById( 'ShieldWaitSpinner' )?.cloneNode( true ) || document.createElement( 'div' );
		if ( spinner instanceof HTMLElement ) {
			spinner.id = '';
			spinner.classList.remove( 'd-none' );
			body.appendChild( spinner );
		}

		fragment.appendChild( header );
		fragment.appendChild( body );
		return fragment;
	}

	/**
	 * Closes every drawer, however many were opened one from another.
	 */
	static CloseCanvas() {
		OffCanvasService.closingAll = true;
		OffCanvasService.bsCanvas.hide();
		OffCanvasService.closingAll = false;
	};
}
