// Adapted from Markdesk BeaconArticle (MIT, see Beacon.js).
import { h, render } from 'preact';
import { useLayoutEffect, useRef, useState } from 'preact/hooks';
import { icon } from './BeaconIcon';
import { ImageViewer } from './ImageViewer';
import { articleTopic, loadArticle } from './Docs';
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

function addZoomButtons( body, label ) {
	const sizes = new ResizeObserver( entries => {
		for ( const { target, contentRect } of entries ) {
			if ( contentRect.height ) {
				target.parentElement.classList.toggle( 'mdb-compact', target.naturalWidth < 480 || contentRect.height < 130 );
			}
		}
	} );
	for ( const image of body.querySelectorAll( 'img' ) ) {
		const link = image.closest( 'a' );
		if ( link && ( link.textContent.trim() || link.children.length !== 1 ) ) {
			continue;
		}
		const button = document.createElement( 'button' );
		button.className = 'mdb-shot';
		button.type = 'button';
		button.setAttribute( 'aria-haspopup', 'dialog' );
		( link || image ).replaceWith( button );
		render( h( 'span', null, icon( 'expand', 14 ), label ), button );
		button.prepend( image );
		sizes.observe( image );
	}
	return () => sizes.disconnect();
}

export function BeaconArticle( { origin, strings, route, onBack, onViewArticle, hidden } ) {
	const body = useRef();
	const [ image, setImage ] = useState();
	const { data, status } = useDocs( strings, signal => loadArticle( origin, route, signal ) );
	const topic = data && ( route.topic || articleTopic( data.url.pathname ) );

	useLayoutEffect( () => {
		if ( data ) {
			const stopObserving = addZoomButtons( data.body, strings.enlarge );
			body.current.replaceChildren( data.body );
			scrollToFragment( body.current, data.url.hash );
			return stopObserving;
		}
	}, [ data ] );

	function followLink( event ) {
		const shot = event.target.closest( '.mdb-shot' );
		if ( shot ) {
			setImage( shot.querySelector( 'img' ) );
			return;
		}
		const link = event.target.closest( 'a[href]' );
		if ( !link || link.target === '_blank' ) {
			return;
		}
		event.preventDefault();
		if ( link.pathname === data.url.pathname ) {
			scrollToFragment( body.current, link.hash, true );
		}
		else {
			onViewArticle( { href: link.pathname + link.hash }, link );
		}
	}

	return h( 'div', { class: 'mdb-reader', hidden },
		h( 'div', { class: 'mdb-backrow' },
			h( 'button', { class: 'mdb-article-back', type: 'button', onClick: onBack },
				icon( 'back', 16 ), shieldStrings.string( 'back' )
			),
			data && h( 'a', { href: data.url.href, target: '_blank', rel: 'noopener noreferrer' }, strings.open_docs, icon( 'out', 15 ) )
		),
		status || h( 'article', { class: 'mdb-content', tabIndex: 0, 'aria-label': data.title },
			h( 'div', { class: 'mdb-crumb' }, topic.section,
				topic.name && icon( 'right', 12 ),
				topic.name && h( 'button', { type: 'button', onClick: event => onViewArticle( { href: topic.path }, event.currentTarget ) }, topic.name ),
				topic.pro && h( 'span', null, 'ShieldPRO' )
			),
			h( 'h1', { class: 'mdb-article-title' }, data.title ),
			h( 'div', { class: 'mdb-article-body', ref: body, onClick: followLink } )
		),
		image && h( ImageViewer, { image, title: data.title, strings, onClose: () => setImage( null ) } )
	);
}
