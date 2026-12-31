// Adapted from Markdesk BeaconSearch (MIT, see Beacon.js).
import { h } from 'preact';
import { useMemo, useRef, useState } from 'preact/hooks';
import { icon } from './BeaconIcon';
import { loadSearch, articleTopic } from './Docs';
import { searchPages } from './SearchPages';
import { useDocs } from './useDocs';

export function BeaconSearch( { origin, strings, suggestions, onViewArticle, input, hidden } ) {
	const [ query, setQuery ] = useState( '' );
	const list = useRef();
	const term = query.trim();
	const { data, status } = useDocs( strings, signal => loadSearch( origin, signal ), !!term );
	const results = useMemo( () => {
		if ( !term ) {
			return suggestions.links;
		}
		try {
			return data ? searchPages( data, term ).hits : [];
		}
		catch {
			return null;
		}
	}, [ data, term, suggestions ] );

	function update( value ) {
		list.current.scrollTop = 0;
		setQuery( value );
	}

	return h( 'div', { class: 'mdb-answers', hidden },
		h( 'div', { class: 'mdb-search-top' },
			h( 'h2', null, strings.question ),
			h( 'div', { class: 'mdb-field' },
				icon( 'search', 18 ),
				h( 'input', {
					ref: input, type: 'text', class: 'mdb-search-input', autoComplete: 'off', maxLength: 250,
					placeholder: strings.search, 'aria-label': strings.search, value: query,
					onInput: event => update( event.target.value ),
					onKeyDown: event => {
						if ( event.key === 'Enter' && !event.isComposing ) {
							event.preventDefault();
							list.current.scrollTop = 0;
							list.current.querySelector( '.mdb-result-link' )?.click();
						}
					}
				} ),
				query && h( 'button', {
					type: 'button', class: 'mdb-icon', 'aria-label': strings.clear,
					onClick: () => {
						update( '' );
						input.current.focus();
					}
				}, icon( 'close', 16 ) )
			)
		),
		h( 'div', { class: 'mdb-content mdb-results', ref: list, 'aria-live': 'polite' },
			h( 'div', { class: 'mdb-eyebrow' }, term ? strings.results : suggestions.heading ),
			term && ( status || !results?.length && h( 'div', { class: 'mdb-empty' }, results ? strings.no_results : strings.unavailable ) ),
			results?.map( ( { href, label, excerpt, kind } ) => {
				const topic = articleTopic( href, data );
				return h( 'button', {
					key: href, type: 'button', class: 'mdb-result-link',
					onClick: event => onViewArticle( { href, topic }, event.currentTarget )
				},
				icon( 'file' ),
				h( 'span', null,
					h( 'span', { class: 'mdb-kind' }, kind || topic.name || topic.section ),
					h( 'strong', null, label ),
					excerpt && h( 'small', null, excerpt )
				),
				icon( 'right', 15 ) );
			} )
		)
	);
}
