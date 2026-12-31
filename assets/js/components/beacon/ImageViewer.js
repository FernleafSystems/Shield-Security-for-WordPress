import { h } from 'preact';
import { useLayoutEffect, useRef, useState } from 'preact/hooks';
import { icon } from './BeaconIcon';

export function ImageViewer( { image, title, strings, onClose } ) {
	const dialog = useRef();
	const pan = useRef();
	const drag = useRef();
	const [ large, setLarge ] = useState( true );

	useLayoutEffect( () => {
		const viewer = dialog.current;
		viewer.showModal();
		return () => {
			viewer.close();
			image.closest( 'button' )?.focus( { preventScroll: true } );
		};
	}, [] );

	function position() {
		pan.current.scrollTo( large ? pan.current.scrollWidth : 0, 0 );
	}
	useLayoutEffect( position, [ large ] );

	function control( name, label, onClick ) {
		return h( 'button', { type: 'button', class: 'mdb-icon', title: label, 'aria-label': label, onClick }, icon( name, 19 ) );
	}

	return h( 'dialog', {
		class: 'mdb-viewer', ref: dialog, 'aria-label': image.alt || title,
		onCancel: event => {
			event.stopPropagation();
			onClose();
		},
		onClick: event => {
			if ( event.target === dialog.current ) {
				onClose();
			}
		}
	},
	h( 'div', { class: 'mdb-tools' },
		h( 'span', null, title ),
		control( 'minus', strings.fit, () => setLarge( false ) ),
		control( 'plus', strings.enlarge, () => setLarge( true ) ),
		control( 'close', strings.close_image, onClose )
	),
	h( 'div', {
		ref: pan, class: large ? 'mdb-pan mdb-large' : 'mdb-pan', tabIndex: 0,
		onPointerDown: event => {
			if ( large && event.pointerType === 'mouse' && event.button === 0 ) {
				const box = pan.current;
				box.setPointerCapture( event.pointerId );
				drag.current = { left: event.clientX + box.scrollLeft, top: event.clientY + box.scrollTop };
			}
		},
		onPointerMove: event => {
			if ( drag.current ) {
				pan.current.scrollTo( drag.current.left - event.clientX, drag.current.top - event.clientY );
			}
		},
		onLostPointerCapture: () => { drag.current = null; }
	}, h( 'img', {
		alt: image.alt, crossOrigin: 'anonymous', referrerPolicy: 'no-referrer', src: image.src,
		onDragStart: event => event.preventDefault(),
		onLoad: event => {
			const photo = event.currentTarget;
			photo.style.setProperty( '--zoom-limit', photo.naturalWidth * 1.5 + 'px' );
			position();
		}
	} ) )
	);
}
