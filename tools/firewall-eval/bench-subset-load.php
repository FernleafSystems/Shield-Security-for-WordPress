<?php declare( strict_types=1 );

/**
 * Times the whole per-request cost of a trimmed rule set without OPcache: read the rules from JSON, build
 * the engine, evaluate one request. Run each mode in a fresh process, as PHP does per request.
 *
 * Usage: php tools/firewall-eval/bench-subset-load.php --engine=DIR --safe=FILE --mode=export|run [--json=FILE]
 */

$opts = getopt( '', [ 'engine:', 'safe:', 'mode:', 'json:' ] );
$engineDir = $opts[ 'engine' ];
$json = $opts[ 'json' ] ?? '/tmp/subset.json';

spl_autoload_register( function ( string $class ) use ( $engineDir ) {
	if ( str_starts_with( $class, 'Kanopi\\Crs\\' ) ) {
		$file = $engineDir.'/src/'.str_replace( '\\', '/', substr( $class, strlen( 'Kanopi\\Crs\\' ) ) ).'.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
} );

if ( $opts[ 'mode' ] === 'export' ) {
	$all = require $engineDir.'/rules/compiled.php';
	$safe = array_flip( array_filter( array_map( 'trim', file( $opts[ 'safe' ] ) ) ) );
	// Keep the request detection rules in the safe list, every flow-control rule, and the blocking evaluation.
	$keep = array_values( array_filter( $all[ 'rules' ], function ( $r ) use ( $safe ) {
		$id = (int)$r[ 'id' ];
		$family = intdiv( $id, 1000 );
		return ( $family >= 913 && $family <= 944 && ( $id % 1000 < 100 || isset( $safe[ (string)$id ] ) ) ) || $family === 949;
	} ) );
	file_put_contents( $json, json_encode( [ 'version' => $all[ 'version' ], 'rules' => $keep ] ) );
	printf( "Exported %d rules (%.0f KB)\n", count( $keep ), filesize( $json ) / 1024 );
	exit;
}

$t0 = hrtime( true );
$ruleSet = Kanopi\Crs\Runtime\RuleSet::fromCompiledArray( json_decode( file_get_contents( $json ), true ) );
$engine = new Kanopi\Crs\CrsEngine( new Kanopi\Crs\CrsConfig( paranoia: 1 ), $ruleSet );
$t1 = hrtime( true );
$query = 'utm_source=newsletter&utm_medium=email&s=garden+furniture&paged=2';
parse_str( $query, $args );
$verdict = $engine->evaluate( new Kanopi\Crs\Request\RequestData(
	method: 'GET', uri: '/?'.$query, rawUri: '/?'.$query, queryString: $query, protocol: 'HTTP/1.1',
	remoteAddr: '203.0.113.42', queryArgs: $args,
	headers: [ 'Host' => 'example.com', 'User-Agent' => 'Mozilla/5.0', 'Accept' => 'text/html', 'Referer' => 'https://example.com/' ],
) );
$t2 = hrtime( true );
$engine->evaluate( new Kanopi\Crs\Request\RequestData(
	method: 'GET', uri: '/?'.$query, rawUri: '/?'.$query, queryString: $query, protocol: 'HTTP/1.1',
	remoteAddr: '203.0.113.42', queryArgs: $args,
	headers: [ 'Host' => 'example.com', 'User-Agent' => 'Mozilla/5.0', 'Accept' => 'text/html', 'Referer' => 'https://example.com/' ],
) );
printf( "Second evaluation in the same process: %.2f ms\n", ( hrtime( true ) - $t2 ) / 1e6 );
printf( "Load + build %.2f ms, evaluate %.2f ms, total %.2f ms (%d rules, blocked: %s)\n",
	( $t1 - $t0 ) / 1e6, ( $t2 - $t1 ) / 1e6, ( $t2 - $t0 ) / 1e6, $engine->ruleCount(), $verdict->isBlocked() ? 'yes' : 'no' );
