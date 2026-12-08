<?php declare( strict_types=1 );

/**
 * Times kanopi/crs-engine: building the engine (loading rules), and evaluating requests.
 *
 * Usage (PHP 8.1+):
 *   php tools/firewall-eval/bench-kanopi.php --mode=build
 *   php tools/firewall-eval/bench-kanopi.php --mode=eval [--safe=FILE] [--legit=3000] [--attacks=1000]
 * --safe=FILE keeps only the detection rules listed in FILE (one ID per line), disabling the others.
 */

$root = dirname( __DIR__, 2 );
$opts = getopt( '', [ 'engine:', 'mode:', 'safe:', 'legit:', 'attacks:', 'corpus:' ] );
$engineDir = $opts[ 'engine' ] ?? $root.'/tmp/php-engines/kanopi-crs-engine';
$mode = $opts[ 'mode' ] ?? 'eval';
$corpusFile = $opts[ 'corpus' ] ?? $root.'/tmp/firewall-eval/corpus.jsonl';

spl_autoload_register( function ( string $class ) use ( $engineDir ) {
	if ( str_starts_with( $class, 'Kanopi\\Crs\\' ) ) {
		$file = $engineDir.'/src/'.str_replace( '\\', '/', substr( $class, strlen( 'Kanopi\\Crs\\' ) ) ).'.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
} );

/** Detection rules not in the safe list. Flow-control rules (xxx0xx) and the blocking evaluation stay. */
$disabled = [];
if ( !empty( $opts[ 'safe' ] ) ) {
	$safe = array_flip( array_filter( array_map( 'trim', file( $opts[ 'safe' ] ) ) ) );
	$compiled = require $engineDir.'/rules/compiled.php';
	foreach ( $compiled[ 'rules' ] as $rule ) {
		$id = (int)$rule[ 'id' ];
		$family = intdiv( $id, 1000 );
		if ( $family >= 913 && $family <= 944 && $id % 1000 >= 100 && !isset( $safe[ (string)$id ] ) ) {
			$disabled[] = $id;
		}
	}
}
$config = new Kanopi\Crs\CrsConfig( paranoia: 1, mode: Kanopi\Crs\CrsConfig::MODE_BLOCK, disabledRules: $disabled );

if ( $mode === 'build' ) {
	$t = hrtime( true );
	$engine = new Kanopi\Crs\CrsEngine( $config );
	printf( "Engine built in %.1f ms (%d rules, opcache %s)\n", ( hrtime( true ) - $t ) / 1e6, $engine->ruleCount(),
		function_exists( 'opcache_get_status' ) && ( opcache_get_status( false )[ 'opcache_enabled' ] ?? false ) ? 'on' : 'off' );
	exit;
}

$engine = new Kanopi\Crs\CrsEngine( $config );

// An even spread of legitimate (open-appsec) and attack requests from the corpus.
$wantLegit = (int)( $opts[ 'legit' ] ?? 3000 );
$wantAttacks = (int)( $opts[ 'attacks' ] ?? 1000 );
$legit = [];
$attacks = [];
$fh = fopen( $corpusFile, 'r' );
$n = 0;
while ( ( $line = fgets( $fh ) ) !== false ) {
	$n++;
	$s = json_decode( $line, true );
	if ( $s[ 'source' ] === 'openappsec' && $n % 140 === 0 && count( $legit ) < $wantLegit ) {
		$legit[] = $s;
	}
	elseif ( $s[ 'label' ] === 'attack' && $n % 39 === 0 && count( $attacks ) < $wantAttacks ) {
		$attacks[] = $s;
	}
}
fclose( $fh );

$requestOf = function ( array $s ) :Kanopi\Crs\Request\RequestData {
	parse_str( $s[ 'query' ], $query );
	$post = [];
	if ( $s[ 'body' ] !== '' ) {
		parse_str( $s[ 'body' ], $post );
	}
	$headers = [
		'Host'            => 'example.com',
		'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36',
		'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
		'Accept-Language' => 'en-GB,en;q=0.9',
		'Referer'         => 'https://example.com/',
	];
	if ( $s[ 'body' ] !== '' ) {
		$headers[ 'Content-Type' ] = 'application/x-www-form-urlencoded';
		$headers[ 'Content-Length' ] = (string)strlen( $s[ 'body' ] );
	}
	$uri = $s[ 'path' ].( $s[ 'query' ] !== '' ? '?'.$s[ 'query' ] : '' );
	return new Kanopi\Crs\Request\RequestData(
		method: $s[ 'body' ] !== '' ? 'POST' : 'GET', uri: $uri, rawUri: $uri, queryString: $s[ 'query' ],
		protocol: 'HTTP/1.1', remoteAddr: '203.0.113.42', queryArgs: $query, postArgs: $post,
		cookies: [], headers: $headers, body: $s[ 'body' ], files: [],
	);
};

$time = function ( array $samples ) use ( $engine, $requestOf ) :array {
	$ms = [];
	foreach ( $samples as $s ) {
		$req = $requestOf( $s );
		$t = hrtime( true );
		$engine->evaluate( $req );
		$ms[] = ( hrtime( true ) - $t ) / 1e6;
	}
	sort( $ms );
	$at = fn( float $p ) => $ms[ min( count( $ms ) - 1, (int)floor( $p * count( $ms ) ) ) ];
	return [ count( $ms ), $at( 0.5 ), $at( 0.95 ), $at( 0.99 ), end( $ms ) ];
};

$time( array_slice( $legit, 0, 50 ) ); // warm up
printf( "%s, %d detection rules disabled\n", empty( $opts[ 'safe' ] ) ? 'All PL1 rules' : 'Safe subset', count( $disabled ) );
foreach ( [ 'legitimate' => $legit, 'attacks' => $attacks ] as $name => $samples ) {
	[ $count, $p50, $p95, $p99, $max ] = $time( $samples );
	printf( "  %-10s %5d requests: median %.2f ms, p95 %.2f ms, p99 %.2f ms, max %.1f ms\n", $name, $count, $p50, $p95, $p99, $max );
}
