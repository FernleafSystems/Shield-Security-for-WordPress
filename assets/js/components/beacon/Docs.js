import DOMPurify from 'dompurify';
import MiniSearch from 'minisearch';
import { options } from './SearchPages';

const canonical = /^\/(?:[a-z0-9-]+\/)*$/;

// Direct article links do not need to download the search index for a breadcrumb.
export function articleTopic( href, index ) {
	const [ , group, slug, article ] = href.split( '#' )[ 0 ].split( '/' );
	const section = { components: 'Components', guides: 'Guides', 'start-here': 'Start Here' }[ group ] || 'Docs';
	const path = '/' + group + '/' + slug + '/';
	const pro = path === '/guides/import-export/';
	const names = { 'import-export': 'Import/Export', '2fa': 'Two-factor authentication', 'security-admin': 'Security Admin',
		shieldbackups: 'ShieldBACKUPS', shieldpro: 'ShieldPRO', 'http-headers': 'HTTP headers', 'ip-blocking': 'IP blocking', 'wordpress-apis': 'APIs and WordPress settings' };
	const name = article && ( index?.getStoredFields( path )?.title || names[ slug ] || ( slug[ 0 ].toUpperCase() + slug.slice( 1 ).replaceAll( '-', ' ' ) ) );
	return { section, path, name, pro };
}

export function docsOrigin( value ) {
	const url = new URL( value );
	if ( ![ 'https:', 'http:' ].includes( url.protocol ) || url.href !== url.origin + '/' ) {
		throw new Error( 'Expected a documentation origin' );
	}
	return url.origin;
}

// The static site sets the index's 24-hour freshness and revalidation policy.
async function getJSON( url, signal ) {
	const response = await fetch( url, {
		credentials: 'omit', referrerPolicy: 'no-referrer', redirect: 'error', signal
	} );
	if ( !response.ok ) {
		throw new Error( 'Documentation unavailable' );
	}
	return response.json();
}

export async function loadSearch( origin, signal ) {
	const { version, index } = await getJSON( origin + '/search/index.v1.json', signal );
	if ( version !== 1 || !Object.values( index.documentIds ).every( path => canonical.test( path ) ) ) {
		throw new Error( 'Incompatible search data' );
	}
	const search = MiniSearch.loadJS( index, options );
	if ( !search.documentCount ) {
		throw new Error( 'Empty search index' );
	}
	return search;
}

export async function loadArticle( origin, { id, href }, signal ) {
	if ( id !== undefined ) {
		const paths = await getJSON( origin + '/search/articles.v1.json', signal );
		if ( !/^\d+$/.test( id ) || !Object.hasOwn( paths, id ) ) {
			return null;
		}
		href = paths[ id ];
	}
	if ( typeof href !== 'string' || !canonical.test( href.split( '#' )[ 0 ] ) ) {
		throw new Error( 'Invalid documentation path' );
	}
	const url = new URL( href, origin );
	const { title, content } = await getJSON( origin + '/search/articles' + url.pathname + 'index.json', signal );
	if ( typeof title !== 'string' || !title.trim() || typeof content !== 'string' || !content.trim() ) {
		throw new Error( 'Invalid article' );
	}
	return { title, url, body: articleBody( content, url ) };
}

function articleBody( html, url ) {
	const body = DOMPurify.sanitize( html, {
		RETURN_DOM_FRAGMENT: true,
		SANITIZE_NAMED_PROPS: true,
		ALLOWED_TAGS: 'a img p div span br h1 h2 h3 h4 h5 h6 strong b em i ol ul li code pre blockquote hr table thead tbody tr th td'.split( ' ' ),
		ALLOWED_ATTR: [ 'id', 'href', 'src', 'alt', 'title', 'colspan', 'rowspan' ],
		ALLOW_DATA_ATTR: false,
		ALLOW_ARIA_ATTR: false
	} );
	for ( const link of body.querySelectorAll( 'a[href]' ) ) {
		const dest = resolveURL( link.getAttribute( 'href' ), url );
		if ( !dest ) {
			link.removeAttribute( 'href' );
			continue;
		}
		link.href = dest.href;
		if ( dest.origin !== url.origin || !canonical.test( dest.pathname ) ) {
			link.target = '_blank';
			link.rel = 'noopener noreferrer';
		}
	}
	for ( const image of body.querySelectorAll( 'img' ) ) {
		const src = resolveURL( image.getAttribute( 'src' ), url );
		if ( src?.origin !== url.origin || !/^\/(downloads|_astro)\//.test( src.pathname ) ) {
			image.replaceWith( image.alt );
			continue;
		}
		image.crossOrigin = 'anonymous';
		image.referrerPolicy = 'no-referrer';
		image.loading = 'lazy';
		image.src = src.href;
	}
	return body;
}

function resolveURL( value, base ) {
	try {
		const url = new URL( value, base );
		if ( !url.username && !url.password && [ 'https:', 'http:' ].includes( url.protocol ) ) {
			return url;
		}
	}
	catch {
		// Leave the text of a broken link readable.
	}
	return null;
}
