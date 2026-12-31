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
import mark from '../../../images/shield/shield-mark.svg';
import { icon } from './BeaconIcon';
import { focusElement } from '../ui/ShieldA11y';
import { BeaconSearch } from './BeaconSearch';
import { BeaconArticle } from './BeaconArticle';
import { BeaconContact } from './BeaconContact';
import { docsOrigin } from './Docs';

function BeaconPanel( { origin, strings, suggestions, contact, ajax, initialArticle, onClose } ) {
	const [ trail, setTrail ] = useState( initialArticle ? [ initialArticle ] : [] );
	const [ contacting, setContacting ] = useState( false );
	const dialog = useRef();
	const input = useRef();
	const support = useRef();
	const restore = useRef();
	const close = shieldStrings.string( 'close' );

	useLayoutEffect( () => {
		const panel = dialog.current;
		panel.showModal();
		return () => panel.close();
	}, [] );

	useLayoutEffect( () => {
		if ( !contacting ) {
			if ( restore.current?.isConnected ) {
				restore.current.focus( { preventScroll: true } );
			}
			else {
				focusElement( trail.length ? dialog.current.querySelector( '.mdb-reader:not([hidden]) .mdb-article-back' ) : input.current );
			}
			restore.current = null;
		}
	}, [ trail, contacting ] );

	function viewArticle( route, opener ) {
		setTrail( [ ...trail, { ...route, opener } ] );
	}

	function back() {
		restore.current = trail.at( -1 ).opener;
		setTrail( trail.slice( 0, -1 ) );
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
			h( 'img', { src: mark, alt: '' } ),
			h( 'span', null, 'Shield', h( 'em', null, 'Security' ) ),
			h( 'small', null, strings.help ),
			h( 'button', { type: 'button', class: 'mdb-icon mdb-close', onClick: onClose, 'aria-label': close }, icon( 'close', 19 ) )
		),
		// Each visited reader stays mounted until Back so its scroll and link focus survive navigation.
		h( BeaconSearch, { origin, strings, suggestions, input, hidden: contacting || !!trail.length, onViewArticle: viewArticle } ),
		trail.map( ( route, index ) => h( BeaconArticle, {
			key: index, origin, strings, route, hidden: contacting || index !== trail.length - 1,
			onBack: back, onViewArticle: viewArticle
		} ) ),
		ajax && h( BeaconContact, {
			strings, ajax, contact, hidden: !contacting, reading: !!trail.length,
			onBack: () => {
				restore.current = support.current;
				setContacting( false );
			}
		} ),
		h( 'div', { class: 'mdb-dock', hidden: contacting },
			ajax ? h( 'button', { type: 'button', ref: support, onClick: () => setContacting( true ) },
				icon( 'mail', 18 ), strings.contact, icon( 'arrow', 16 )
			) : h( 'a', { href: contact, target: '_blank', rel: 'noopener noreferrer' },
				icon( 'chat', 18 ), strings.contact, icon( 'out', 16 )
			)
		)
	) );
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
	render( h( 'button', {
		type: 'button', class: 'mdb-button', 'aria-haspopup': 'dialog', 'aria-label': config.strings.title,
		onClick: event => open( event.currentTarget )
	}, icon( 'chat', 21 ), config.strings.help ), root );
	root.appendChild( panel );
	shieldEventsHandler_Main.add_Click( '.beacon-article[data-beacon_article_id]', button => {
		open( button, { id: button.dataset.beacon_article_id } );
	} );
}
