#!/usr/bin/env node
/**
 * Replays the evaluation corpus against a running OWASP CRS container (owasp/modsecurity-crs:nginx)
 * and records which requests it blocks. Rule IDs come from the container's JSON audit log.
 *
 * Usage:
 *   node tools/firewall-eval/run-crs.cjs --name=crs-pl1 --port=18081 [--container=NAME] [--corpus=FILE]
 *
 * The container must run with MODSEC_AUDIT_LOG=/tmp/audit.log so the audit log can be copied out.
 */
'use strict';

const fs = require( 'fs' );
const path = require( 'path' );
const http = require( 'http' );
const readline = require( 'readline' );
const { execFileSync } = require( 'child_process' );

const args = Object.fromEntries( process.argv.slice( 2 ).map( ( a ) => {
	const m = a.match( /^--([^=]+)=(.*)$/ );
	return m ? [ m[ 1 ], m[ 2 ] ] : [ a.replace( /^--/, '' ), true ];
} ) );

const root = path.resolve( __dirname, '..', '..' );
const corpusFile = args.corpus || path.join( root, 'tmp', 'firewall-eval', 'corpus.jsonl' );
const name = args.name || 'crs';
const port = Number( args.port || 18081 );
const container = args.container || name;
const concurrency = Number( args.concurrency || 24 );
const outDir = path.join( root, 'tmp', 'firewall-eval', 'results' );

/** Node's http client rejects some raw characters in the request target; encode only those. */
const safeTarget = ( target ) => target.replace( /[\u0000- \u007f-￿]/g, ( c ) => encodeURIComponent( c ) );

const send = ( sample ) => new Promise( ( resolve ) => {
	const target = safeTarget( sample.path + ( sample.query ? '?' + sample.query : '' ) );
	const body = Buffer.from( sample.body || '', 'utf8' );
	const headers = {
		Host: 'example.com',
		'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36',
		Accept: 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
		'Accept-Language': 'en-GB,en;q=0.9',
		'X-Eval-Id': sample.id,
	};
	if ( body.length > 0 ) {
		headers[ 'Content-Type' ] = sample.contentType || 'application/x-www-form-urlencoded';
		headers[ 'Content-Length' ] = body.length;
	}
	const req = http.request( {
		host: '127.0.0.1',
		port,
		method: sample.method === 'GET' && body.length === 0 ? 'GET' : 'POST',
		path: target,
		headers,
		agent: keepAlive,
	}, ( res ) => {
		res.resume();
		res.on( 'end', () => resolve( { id: sample.id, status: res.statusCode } ) );
	} );
	req.on( 'error', ( e ) => resolve( { id: sample.id, status: 0, error: e.message } ) );
	req.setTimeout( 30000, () => req.destroy( new Error( 'timeout' ) ) );
	req.end( body );
} );

const keepAlive = new http.Agent( { keepAlive: true, maxSockets: concurrency } );

const main = async () => {
	const samples = fs.readFileSync( corpusFile, 'utf8' ).split( '\n' ).filter( Boolean ).map( ( l ) => JSON.parse( l ) );
	const results = new Array( samples.length );
	let next = 0;
	let done = 0;
	const started = Date.now();
	const worker = async () => {
		while ( next < samples.length ) {
			const i = next++;
			results[ i ] = await send( samples[ i ] );
			if ( ++done % 5000 === 0 ) {
				console.log( `${name}: ${done}/${samples.length} (${Math.round( ( Date.now() - started ) / 1000 )}s)` );
			}
		}
	};
	await Promise.all( Array.from( { length: concurrency }, worker ) );
	keepAlive.destroy();

	// Rule IDs per request, from the audit log.
	const auditCopy = path.join( outDir, `${name}.audit.log` );
	execFileSync( 'docker', [ 'cp', `${container}:/tmp/audit.log`, auditCopy ] );
	const rulesById = {};
	const hitsById = {};
	// Read line by line: over a large corpus the log outgrows the longest string Node can hold.
	const auditLines = readline.createInterface( { input: fs.createReadStream( auditCopy, 'utf8' ), crlfDelay: Infinity } );
	for await ( const line of auditLines ) {
		if ( !line.startsWith( '{' ) ) {
			continue;
		}
		let rec;
		try {
			rec = JSON.parse( line );
		}
		catch ( e ) {
			continue;
		}
		const tx = rec.transaction || {};
		const reqHeaders = ( tx.request || {} ).headers || {};
		const evalId = reqHeaders[ 'X-Eval-Id' ] || reqHeaders[ 'x-eval-id' ];
		if ( !evalId ) {
			continue;
		}
		const hits = ( tx.messages || [] )
			.map( ( m ) => m.details || {} )
			.filter( ( d ) => d.ruleId && !/^949|^980/.test( d.ruleId ) );
		rulesById[ evalId ] = hits.map( ( d ) => d.ruleId );
		// Severity (syslog level: 2 critical .. 5 notice) and the variable matched, so tuning can be
		// simulated by re-scoring without re-running.
		hitsById[ evalId ] = hits.map( ( d ) => ( {
			id: d.ruleId,
			sev: Number( d.severity ),
			var: ( /against variable `([^']*)'/.exec( d.match || '' ) || [] )[ 1 ] || '',
		} ) );
	}

	const statusTally = {};
	const out = fs.createWriteStream( path.join( outDir, `${name}.jsonl` ) );
	for ( const r of results ) {
		statusTally[ r.status ] = ( statusTally[ r.status ] || 0 ) + 1;
		const blocked = r.status === 403;
		out.write( JSON.stringify( {
			id: r.id,
			blocked,
			status: r.status,
			rules: rulesById[ r.id ] || [],
			hits: hitsById[ r.id ] || [],
			...( r.error ? { error: r.error } : {} ),
		} ) + '\n' );
	}
	out.end();
	console.log( `${name}: done in ${Math.round( ( Date.now() - started ) / 1000 )}s. Status codes:`, statusTally );
};

main().catch( ( e ) => {
	console.error( e );
	process.exit( 1 );
} );
