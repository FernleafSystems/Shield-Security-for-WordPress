import { h } from 'preact';
import { useEffect, useState } from 'preact/hooks';

// Each article has its own keyed reader. Cancel pending requests on navigation or close.
export function useDocs( strings, load, enabled = true ) {
	const [ data, setData ] = useState();
	const [ failed, setFailed ] = useState( false );
	useEffect( () => {
		if ( !enabled || data !== undefined || failed ) {
			return;
		}
		const controller = new AbortController();
		const timer = setTimeout( () => controller.abort(), 15000 );
		let active = true;
		load( controller.signal )
		.then( result => active && setData( result ) )
		.catch( () => active && setFailed( true ) )
		.finally( () => clearTimeout( timer ) );
		return () => {
			active = false;
			clearTimeout( timer );
			controller.abort();
		};
	}, [ enabled, failed, data ] );

	let status;
	if ( failed ) {
		status = h( 'div', { class: 'mdb-empty', role: 'alert' }, strings.unavailable,
			h( 'button', { type: 'button', class: 'mdb-retry', onClick: () => setFailed( false ) }, strings.retry )
		);
	}
	else if ( data === undefined ) {
		status = h( 'div', { class: 'mdb-empty', role: 'status' }, strings.loading );
	}
	else if ( data === null ) {
		status = h( 'div', { class: 'mdb-empty', role: 'status' }, strings.unmapped );
	}
	return { data, status };
}
