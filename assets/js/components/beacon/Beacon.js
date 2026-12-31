/*!
 * Adapted from Markdesk's Preact Beacon (BeaconApp, BeaconButton, BeaconPanel,
 * BeaconSearch, BeaconArticle, BeaconContact and beacon.css), github.com/charlieclark/markdesk @ 6ced30f6.
 * MIT License
 * Copyright (c) Charlie Clark and Markdesk contributors
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE.
 */
import '../../../css/shield/markdesk.scss';
import { h, render } from 'preact';
import { useLayoutEffect, useRef, useState } from 'preact/hooks';
import { MessageCircle, X } from 'lucide-preact';
import { focusElement } from '../ui/ShieldA11y';
import { BeaconSearch } from './BeaconSearch';
import { BeaconArticle } from './BeaconArticle';
import { BeaconContact } from './BeaconContact';
import { docsOrigin } from './Docs';

function BeaconButton( { isOpen, label, onClick } ) {
	return h( 'div', { class: isOpen ? 'mdb-button-wrap' : 'mdb-button-wrap mdb-launcher' },
		h( 'button', { type: 'button', class: 'mdb-button', onClick, 'aria-label': label, 'aria-haspopup': isOpen ? undefined : 'dialog' },
			h( isOpen ? X : MessageCircle, { size: 24, color: '#ffffff' } )
		)
	);
}

function BeaconPanel( { origin, strings, contact, ajax, initialArticle, onClose } ) {
	const [ article, setArticle ] = useState( initialArticle );
	const [ contacting, setContacting ] = useState( false );
	const dialog = useRef();
	const input = useRef();
	const back = useRef();
	const result = useRef();
	const close = shieldStrings.string( 'close' );

	useLayoutEffect( () => {
		const panel = dialog.current;
		panel.showModal();
		return () => panel.close();
	}, [] );

	useLayoutEffect( () => {
		if ( contacting ) {
			return;
		}
		if ( article ) {
			focusElement( back.current );
		}
		else if ( !focusElement( result.current ) ) {
			focusElement( input.current );
		}
	}, [ article, contacting ] );

	function viewResult( route, button ) {
		result.current = button;
		setArticle( route );
	}

	return h( 'dialog', {
		ref: dialog, class: 'mdb-dialog', 'aria-label': strings.title, onCancel: onClose,
		onClick: event => {
			if ( !contacting && event.target === dialog.current ) {
				onClose();
			}
		}
	},
	h( 'div', { class: 'mdb-panel' },
		h( 'div', { class: 'mdb-header' },
			h( 'span', { class: 'mdb-header-title' }, strings.title ),
			h( 'button', { type: 'button', class: 'mdb-close', onClick: onClose, 'aria-label': close }, h( X, { size: 18 } ) )
		),
		h( 'div', { class: 'mdb-tabs' },
			h( 'button', { type: 'button', class: 'mdb-tab', 'aria-pressed': !contacting, onClick: () => {
				if ( contacting ) {
					setContacting( false );
					return;
				}
				result.current = null;
				setArticle( null );
				focusElement( input.current );
			} }, strings.answers ),
			ajax ? h( 'button', {
				type: 'button', class: 'mdb-tab', 'aria-pressed': contacting, onClick: () => setContacting( true )
			}, strings.contact ) :
				h( 'a', { class: 'mdb-tab', href: contact, target: '_blank', rel: 'noopener noreferrer' }, strings.contact + ' ↗' )
		),
		// Keep results, reader position and the draft mounted across tab changes.
		h( BeaconSearch, { origin, strings, input, hidden: contacting || !!article, onViewArticle: viewResult } ),
		article && h( BeaconArticle, {
			key: article.href || article.id, origin, strings, route: article, back, hidden: contacting,
			onBack: () => setArticle( null ), onViewArticle: setArticle
		} ),
		ajax && h( BeaconContact, { strings, ajax, contact, hidden: !contacting } )
	),
	h( BeaconButton, { isOpen: true, label: close, onClick: onClose } ) );
}

export function mountBeacon( config ) {
	const origin = docsOrigin( config.origin );
	const root = document.createElement( 'div' );
	root.id = 'markdesk-beacon';
	document.body.appendChild( root );
	// As in AccessibleDialog, keep Bootstrap's drawer focus trap from reclaiming focus.
	root.addEventListener( 'focusin', event => event.stopPropagation() );

	function open( opener, initialArticle = null ) {
		function onClose() {
			render( null, panel );
			focusElement( opener );
		}
		render( h( BeaconPanel, { ...config, origin, initialArticle, onClose } ), panel );
	}

	const panel = document.createElement( 'div' );
	render( h( 'div', null,
		h( 'svg', { width: 0, height: 0, style: { position: 'absolute' }, 'aria-hidden': true },
			h( 'defs', null, h( 'clipPath', { id: 'mdb-squircle', clipPathUnits: 'objectBoundingBox' },
				h( 'path', { d: 'M 0.5 0 C 0.67 0, 0.8 0.03, 0.89 0.11 C 0.97 0.2, 1 0.33, 1 0.5 C 1 0.67, 0.97 0.8, 0.89 0.89 C 0.8 0.97, 0.67 1, 0.5 1 C 0.33 1, 0.2 0.97, 0.11 0.89 C 0.03 0.8, 0 0.67, 0 0.5 C 0 0.33, 0.03 0.2, 0.11 0.11 C 0.2 0.03, 0.33 0, 0.5 0 Z' } )
			) )
		),
		h( BeaconButton, { label: config.strings.title, onClick: event => open( event.currentTarget ) } )
	), root );
	root.appendChild( panel );
	shieldEventsHandler_Main.add_Click( '.beacon-article[data-beacon_article_id]', button => {
		open( button, { id: button.dataset.beacon_article_id } );
	} );
}
