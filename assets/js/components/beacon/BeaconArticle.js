// Adapted from Markdesk BeaconArticle (MIT, see Beacon.js).
import { h } from 'preact';
import { useLayoutEffect, useRef } from 'preact/hooks';
import { ArrowLeft } from 'lucide-preact';
import { loadArticle } from './Docs';
import { useDocs } from './useDocs';

function scrollToFragment( body, hash, focus = false ) {
	const reader = body.parentElement;
	reader.scrollTop = 0;
	if ( hash ) {
		// DOMPurify namespaces incoming IDs to keep them separate from the settings page.
		let id;
		try {
			id = 'user-content-' + decodeURIComponent( hash.slice( 1 ) );
		}
		catch {
			return;
		}
		const heading = body.querySelector( '#' + CSS.escape( id ) );
		if ( heading ) {
			reader.scrollTop = heading.getBoundingClientRect().top - reader.getBoundingClientRect().top;
			if ( focus ) {
				heading.tabIndex = -1;
				heading.focus( { preventScroll: true } );
			}
		}
	}
}

export function BeaconArticle( { origin, strings, route, onBack, onViewArticle, back, hidden } ) {
	const body = useRef();
	const { data, status } = useDocs( strings, signal => loadArticle( origin, route, signal ) );

	useLayoutEffect( () => {
		if ( data ) {
			body.current.replaceChildren( data.body );
			scrollToFragment( body.current, data.url.hash );
		}
	}, [ data ] );

	function followLink( event ) {
		const link = event.target.closest( 'a[href]' );
		if ( !link || link.target === '_blank' ) {
			return;
		}
		event.preventDefault();
		if ( link.pathname === data.url.pathname ) {
			scrollToFragment( body.current, link.hash, true );
		}
		else {
			onViewArticle( { href: link.pathname + link.hash } );
		}
	}

	return h( 'div', { class: 'mdb-reader', hidden },
		h( 'button', { class: 'mdb-article-back', type: 'button', ref: back, onClick: onBack },
			h( ArrowLeft, { size: 14 } ), shieldStrings.string( 'back' )
		),
		status || h( 'div', { class: 'mdb-content' },
			h( 'h2', { class: 'mdb-article-title' }, data.title ),
			h( 'div', { class: 'mdb-article-body', ref: body, onClick: followLink } )
		)
	);
}
