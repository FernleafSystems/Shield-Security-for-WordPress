#!/usr/bin/env node
/**
 * Builds the firewall evaluation corpus from the downloaded sources.
 *
 * Each line of the output is one HTTP request, labelled attack or benign:
 *   { id, source, label, category, method, path, query, body, contentType, meta }
 * The request is kept raw (query string and form body), so each engine parses
 * it the way it would in production: PHP's parse_str for Shield, ModSecurity
 * for CRS.
 *
 * Usage: node tools/firewall-eval/build-corpus.cjs [corpusDir] [outFile]
 * Needs js-yaml (from the repo's node_modules, or NODE_PATH).
 */
'use strict';

const fs = require( 'fs' );
const path = require( 'path' );
const yaml = require( 'js-yaml' );

const root = path.resolve( __dirname, '..', '..' );
const corpusDir = path.resolve( process.argv[ 2 ] || path.join( root, 'tmp', 'firewall-corpus' ) );
const outFile = path.resolve( process.argv[ 3 ] || path.join( root, 'tmp', 'firewall-eval', 'corpus.jsonl' ) );

const samples = [];
const skipped = {};
const skip = ( source, reason ) => {
	const key = source + ': ' + reason;
	skipped[ key ] = ( skipped[ key ] || 0 ) + 1;
};

/** One request carrying a single form value, for payload-list sources. */
const valueRequest = ( id, source, label, category, value, meta = {} ) => ( {
	id,
	source,
	label,
	category,
	method: 'POST',
	path: '/',
	query: '',
	body: 'q=' + encodeURIComponent( value ),
	contentType: 'application/x-www-form-urlencoded',
	meta,
} );

const readLines = ( file ) => fs.readFileSync( file, 'utf8' )
								.split( /\r?\n/ )
								.filter( ( line ) => line.trim() !== '' );

/* ---------------------------------------------------------------- CRS tests */

const CRS_CATEGORIES = {
	930: 'lfi',
	931: 'rfi',
	932: 'rce',
	933: 'php',
	934: 'generic',
	941: 'xss',
	942: 'sqli',
	943: 'session',
	944: 'java',
};

/** Headers that carry no payload in CRS tests. A test using any other header puts its payload there. */
const NEUTRAL_HEADERS = new Set( [
	'host', 'user-agent', 'accept', 'accept-encoding', 'accept-language', 'accept-charset',
	'content-type', 'content-length', 'connection', 'keep-alive', 'proxy-connection',
	'cache-control', 'pragma',
] );

const crsRuleParanoia = ( rulesDir ) => {
	const levels = {};
	for ( const file of fs.readdirSync( rulesDir ) ) {
		if ( !file.endsWith( '.conf' ) ) {
			continue;
		}
		const text = fs.readFileSync( path.join( rulesDir, file ), 'utf8' );
		for ( const block of text.split( /\n(?=SecRule|SecAction)/ ) ) {
			const id = block.match( /id:(\d+)/ );
			const pl = block.match( /paranoia-level\/(\d)/ );
			if ( id && pl ) {
				levels[ id[ 1 ] ] = Number( pl[ 1 ] );
			}
		}
	}
	return levels;
};

const buildCrs = () => {
	const base = path.join( corpusDir, 'coreruleset' );
	const testsDir = path.join( base, 'tests', 'regression', 'tests' );
	const paranoia = crsRuleParanoia( path.join( base, 'rules' ) );

	for ( const dir of fs.readdirSync( testsDir ) ) {
		const fileGroup = Number( ( dir.match( /^REQUEST-(\d{3})/ ) || [] )[ 1 ] );
		const category = CRS_CATEGORIES[ fileGroup ];
		if ( !category ) {
			continue;
		}
		for ( const file of fs.readdirSync( path.join( testsDir, dir ) ) ) {
			const doc = yaml.load( fs.readFileSync( path.join( testsDir, dir, file ), 'utf8' ) );
			const ruleId = String( doc.rule_id );
			for ( const test of doc.tests || [] ) {
				( test.stages || [] ).forEach( ( stage, stageIndex ) => {
					const input = stage.input || {};
					const expected = ( ( stage.output || {} ).log || {} ).expect_ids || [];
					if ( !expected.map( String ).includes( ruleId ) ) {
						skip( 'crs', 'not a test that expects its own rule to match' );
						return;
					}
					if ( input.encoded_request ) {
						skip( 'crs', 'raw encoded request' );
						return;
					}
					const headers = input.headers || {};
					const headerNames = Object.keys( headers ).map( ( h ) => h.toLowerCase() );
					const ua = Object.entries( headers ).find( ( [ h ] ) => h.toLowerCase() === 'user-agent' );
					if ( headerNames.some( ( h ) => !NEUTRAL_HEADERS.has( h ) )
						 || ( ua && ua[ 1 ] !== 'OWASP CRS test agent' ) ) {
						skip( 'crs', 'payload in a header or cookie' );
						return;
					}
					const uri = String( input.uri || '/' );
					const qPos = uri.indexOf( '?' );
					const reqPath = qPos === -1 ? uri : uri.slice( 0, qPos );
					const query = qPos === -1 ? '' : uri.slice( qPos + 1 );
					if ( !/^[\/A-Za-z0-9._-]*$/.test( reqPath ) ) {
						skip( 'crs', 'payload in the URL path' );
						return;
					}
					const ctHeader = Object.entries( headers ).find( ( [ h ] ) => h.toLowerCase() === 'content-type' );
					const contentType = ctHeader ? String( ctHeader[ 1 ] ) : '';
					const body = input.data === undefined ? '' : String( input.data );
					if ( body !== '' && contentType !== '' && !/^application\/x-www-form-urlencoded/i.test( contentType ) ) {
						skip( 'crs', 'non-form body (JSON, XML, multipart)' );
						return;
					}
					if ( query === '' && body === '' ) {
						skip( 'crs', 'no parameters' );
						return;
					}
					samples.push( {
						id: `crs:${ruleId}:${test.test_id}:${stageIndex}`,
						source: 'crs-regression',
						label: 'attack',
						category,
						method: String( input.method || 'GET' ).toUpperCase(),
						path: reqPath || '/',
						query,
						body,
						contentType: body === '' ? '' : 'application/x-www-form-urlencoded',
						meta: { rule: ruleId, rulePl: paranoia[ ruleId ] || null },
					} );
				} );
			}
		}
	}
};

/* ---------------------------------------------------------------- MGM */

const buildMgm = () => {
	const dir = path.join( corpusDir, 'WAF-Payload-Collection', 'nuclei', 'payloads' );
	for ( const category of fs.readdirSync( dir ) ) {
		for ( const [ file, label ] of [ [ 'true-positives.txt', 'attack' ], [ 'false-positives.txt', 'benign' ] ] ) {
			const full = path.join( dir, category, file );
			if ( !fs.existsSync( full ) ) {
				continue;
			}
			readLines( full ).forEach( ( line, i ) => {
				samples.push( valueRequest( `mgm:${category}:${label}:${i}`, 'mgm', label, category, line ) );
			} );
		}
	}
};

/* ---------------------------------------------------------------- GoTestWAF */

const buildGoTestWaf = () => {
	const dir = path.join( corpusDir, 'gotestwaf', 'testcases' );
	for ( const set of [ 'owasp', 'community', 'false-pos' ] ) {
		for ( const file of fs.readdirSync( path.join( dir, set ) ) ) {
			const text = fs.readFileSync( path.join( dir, set, file ), 'utf8' );
			let doc;
			try {
				doc = yaml.load( text );
			}
			catch ( e ) {
				// GoTestWAF's own YAML parser accepts \' inside double quotes; js-yaml does not.
				doc = yaml.load( text.replace( /\\'/g, "'" ) );
			}
			const payloads = ( doc && doc.payload ) || [];
			if ( !Array.isArray( payloads ) || payloads.length === 0 ) {
				skip( 'gotestwaf', 'raw-request test case' );
				continue;
			}
			const category = file.replace( /\.ya?ml$/, '' );
			payloads.forEach( ( payload, i ) => {
				samples.push( valueRequest(
					`gotestwaf:${set}:${category}:${i}`,
					'gotestwaf',
					set === 'false-pos' ? 'benign' : 'attack',
					category,
					String( payload ),
				) );
			} );
		}
	}
};

/* ---------------------------------------------------------------- WordPress content */

/**
 * CDATA is taken as it stands: entities inside it are the post's own text, as WordPress stores and sends it (a code
 * block keeps `&lt;?php`). Only text outside CDATA is entity-encoded XML.
 */
const decodeXmlText = ( s ) => /^<!\[CDATA\[[\s\S]*\]\]>$/.test( s )
	? s.slice( 9, -3 )
	: s.replace( /&lt;/g, '<' ).replace( /&gt;/g, '>' ).replace( /&quot;/g, '"' ).replace( /&#039;/g, "'" ).replace( /&amp;/g, '&' );

/**
 * Content from WordPress's theme unit test data: real post titles, block markup, excerpts and comments.
 * Shield already exempts WordPress's own post and comment fields, so these are sent as an ordinary
 * front-end form field instead. That is where rich text reaches the firewall: contact forms, reviews,
 * forums and front-end editors.
 */
const buildWordPressContent = () => {
	const dir = path.join( corpusDir, 'theme-test-data' );
	const fields = [
		[ 'title', 'subject', 'title' ],
		[ 'content:encoded', 'message', 'content' ],
		[ 'excerpt:encoded', 'message', 'excerpt' ],
		[ 'wp:comment_content', 'message', 'comment' ],
	];
	for ( const file of [ 'themeunittestdata.wordpress.xml', '64-block-test-data.xml' ] ) {
		const xml = fs.readFileSync( path.join( dir, file ), 'utf8' );
		const items = xml.split( '<item>' ).slice( 1 );
		items.forEach( ( item, itemIndex ) => {
			for ( const [ tag, param, category ] of fields ) {
				const re = new RegExp( `<${tag}>([\\s\\S]*?)</${tag}>`, 'g' );
				let m;
				let n = 0;
				while ( ( m = re.exec( item ) ) !== null ) {
					const value = decodeXmlText( m[ 1 ].trim() );
					if ( value === '' ) {
						continue;
					}
					samples.push( {
						id: `wp-content:${file}:${itemIndex}:${category}:${n++}`,
						source: 'wp-content',
						label: 'benign',
						category,
						method: 'POST',
						path: '/',
						query: '',
						body: `${param}=${encodeURIComponent( value )}`,
						contentType: 'application/x-www-form-urlencoded',
						meta: {},
					} );
				}
			}
		} );
	}
};

/* ---------------------------------------------------------------- Curated fixtures in the repo */

const buildFixtures = () => {
	const dir = path.join( __dirname, 'fixtures' );
	if ( !fs.existsSync( dir ) ) {
		return;
	}
	for ( const file of fs.readdirSync( dir ).filter( ( f ) => f.endsWith( '.json' ) ) ) {
		const doc = JSON.parse( fs.readFileSync( path.join( dir, file ), 'utf8' ) );
		const source = 'fixture:' + file.replace( /\.json$/, '' );
		doc.requests.forEach( ( req, i ) => {
			const params = new URLSearchParams();
			for ( const [ k, v ] of Object.entries( req.post || {} ) ) {
				params.append( k, v );
			}
			const query = new URLSearchParams();
			for ( const [ k, v ] of Object.entries( req.get || {} ) ) {
				query.append( k, v );
			}
			samples.push( {
				id: `${source}:${i}`,
				source,
				label: doc.label,
				category: req.category || doc.category || 'wordpress',
				method: req.post ? 'POST' : 'GET',
				path: req.path || '/',
				query: query.toString(),
				body: params.toString(),
				contentType: req.post ? 'application/x-www-form-urlencoded' : '',
				meta: { desc: req.desc || '' },
			} );
		} );
	}
};

/* ---------------------------------------------------------------- open-appsec legitimate traffic */

/**
 * Real browsing sessions recorded by open-appsec for its WAF comparison (about 1M requests over 692
 * sites). Only requests with a query string or a form body are kept, since those are what the engines
 * are compared on, and repeats of the same method, URL and body are dropped.
 */
const buildOpenAppsec = () => {
	const dir = path.join( corpusDir, 'openappsec', 'Legitimate' );
	if ( !fs.existsSync( dir ) ) {
		return;
	}
	const seen = new Set();
	for ( const file of fs.readdirSync( dir ).filter( ( f ) => f.endsWith( '.json' ) ).sort() ) {
		let requests;
		try {
			requests = JSON.parse( fs.readFileSync( path.join( dir, file ), 'utf8' ) );
		}
		catch ( e ) {
			skip( 'openappsec', 'file is not valid JSON' );
			continue;
		}
		// Keep "2024_" in: the dataset has both browsing_agoda.json and browsing_2024_agoda.json.
		const site = file.replace( /^browsing_/, '' ).replace( /\.json$/, '' );
		requests.forEach( ( req, i ) => {
			const url = String( req.url || '' );
			if ( !url.startsWith( '/' ) ) {
				skip( 'openappsec', 'URL is not origin-form' );
				return;
			}
			const qi = url.indexOf( '?' );
			const urlPath = qi >= 0 ? url.slice( 0, qi ) : url;
			const query = qi >= 0 ? url.slice( qi + 1 ).replace( /#.*$/, '' ) : '';
			let contentType = '';
			let host = '';
			for ( const [ k, v ] of Object.entries( req.headers || {} ) ) {
				if ( k.toLowerCase() === 'content-type' ) {
					contentType = String( v ).split( ';' )[ 0 ].trim().toLowerCase();
				}
				else if ( k.toLowerCase() === 'host' ) {
					host = String( v ).toLowerCase();
				}
			}
			const data = typeof req.data === 'string' ? req.data : '';
			const body = contentType === 'application/x-www-form-urlencoded' && data.trim() !== '' ? data : '';
			if ( query === '' && body === '' ) {
				skip( 'openappsec', 'no query or form parameters' );
				return;
			}
			const method = String( req.method || 'GET' ).toUpperCase();
			const key = `${method} ${urlPath}?${query} ${body}`;
			if ( seen.has( key ) ) {
				skip( 'openappsec', 'duplicate' );
				return;
			}
			seen.add( key );
			samples.push( {
				id: `openappsec:${site}:${i}`,
				source: 'openappsec',
				label: 'benign',
				category: 'browsing',
				method: body !== '' ? 'POST' : 'GET',
				path: urlPath,
				query,
				body,
				contentType: body !== '' ? 'application/x-www-form-urlencoded' : '',
				// The recordings cover every host the browser called (analytics, ads, CDNs), not just the site's own.
				meta: { site, host },
			} );
		} );
	}
};

buildCrs();
buildMgm();
buildGoTestWaf();
buildWordPressContent();
buildFixtures();
buildOpenAppsec();

fs.mkdirSync( path.dirname( outFile ), { recursive: true } );
const fd = fs.openSync( outFile, 'w' );
for ( const s of samples ) {
	fs.writeSync( fd, JSON.stringify( s ) + '\n' );
}
fs.closeSync( fd );

const tally = {};
for ( const s of samples ) {
	const key = `${s.source} ${s.label}`;
	tally[ key ] = ( tally[ key ] || 0 ) + 1;
}
console.log( `Wrote ${samples.length} requests to ${outFile}` );
console.table( tally );
console.log( 'Skipped:' );
console.table( skipped );
