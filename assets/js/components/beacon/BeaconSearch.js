// Adapted from Markdesk BeaconSearch (MIT, see Beacon.js).
import { h } from 'preact';
import { useMemo, useState } from 'preact/hooks';
import { Search } from 'lucide-preact';
import { loadSearch } from './Docs';
import { searchPages } from './SearchPages';
import { useDocs } from './useDocs';

export function BeaconSearch( { origin, strings, onViewArticle, input, hidden } ) {
	const [ query, setQuery ] = useState( '' );
	const term = query.trim();
	const { data, status } = useDocs( strings, signal => loadSearch( origin, signal ), !!term );
	const results = useMemo( () => {
		if ( !term || !data ) {
			return [];
		}
		try {
			return searchPages( data, term ).hits;
		}
		catch {
			return null;
		}
	}, [ data, term ] );

	return h( 'div', { class: 'mdb-content', hidden },
		h( 'div', { class: 'mdb-search-wrap' },
			h( 'span', { class: 'mdb-search-icon' }, h( Search, { size: 14 } ) ),
			h( 'input', {
				ref: input, type: 'text', class: 'mdb-search-input', autoComplete: 'off', maxLength: 250,
				placeholder: strings.search, 'aria-label': strings.search, value: query,
				onInput: event => setQuery( event.target.value )
			} )
		),
		!term && h( 'button', {
			type: 'button', class: 'mdb-result-link', onClick: event => onViewArticle( { id: '385' }, event.currentTarget )
		}, strings.pin ),
		term && ( status || ( !results || !results.length ) && h( 'div', { class: 'mdb-empty', role: 'status' },
			results ? strings.no_results : strings.unavailable
		) ),
		!!results?.length && h( 'ul', { class: 'mdb-search-results' },
			results.map( ( { href, label, excerpt, kind } ) =>
				h( 'li', { key: href, class: 'mdb-result-item' },
					h( 'button', {
						type: 'button', class: 'mdb-result-link',
						onClick: event => onViewArticle( { href }, event.currentTarget )
					},
					h( 'span', { class: 'mdb-result-title' }, kind ? kind + ' · ' + label : label ),
					excerpt && h( 'span', { class: 'mdb-result-desc' }, excerpt ) )
				)
			)
		)
	);
}
