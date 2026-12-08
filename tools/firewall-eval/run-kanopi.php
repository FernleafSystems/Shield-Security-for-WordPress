<?php declare( strict_types=1 );

/**
 * Runs the corpus through kanopi/crs-engine, a pure-PHP CRS evaluator, so it can be compared with
 * the reference CRS container. Needs PHP 8.1+.
 *
 * Usage:
 *   php tools/firewall-eval/run-kanopi.php --engine=DIR [--paranoia=1] [--name=kanopi-pl1]
 */

$root = dirname( __DIR__, 2 );
$opts = getopt( '', [ 'engine:', 'paranoia:', 'name:', 'corpus:' ] );
$engineDir = $opts[ 'engine' ] ?? $root.'/tmp/php-engines/kanopi-crs-engine';
$paranoia = (int)( $opts[ 'paranoia' ] ?? 1 );
$name = $opts[ 'name' ] ?? 'kanopi-pl'.$paranoia;
$corpusFile = $opts[ 'corpus' ] ?? $root.'/tmp/firewall-eval/corpus.jsonl';

spl_autoload_register( function ( string $class ) use ( $engineDir ) {
	if ( str_starts_with( $class, 'Kanopi\\Crs\\' ) ) {
		$file = $engineDir.'/src/'.str_replace( '\\', '/', substr( $class, strlen( 'Kanopi\\Crs\\' ) ) ).'.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
} );

$engine = new Kanopi\Crs\CrsEngine( new Kanopi\Crs\CrsConfig( paranoia: $paranoia, mode: Kanopi\Crs\CrsConfig::MODE_BLOCK ) );

$outDir = $root.'/tmp/firewall-eval/results';
@mkdir( $outDir, 0777, true );
$out = fopen( "$outDir/$name.jsonl", 'w' );
$fh = fopen( $corpusFile, 'r' );
$count = $blocked = 0;
$started = microtime( true );

while ( ( $line = fgets( $fh ) ) !== false ) {
	$s = json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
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
	];
	if ( $s[ 'body' ] !== '' ) {
		$headers[ 'Content-Type' ] = 'application/x-www-form-urlencoded';
		$headers[ 'Content-Length' ] = (string)strlen( $s[ 'body' ] );
	}
	$uri = $s[ 'path' ].( $s[ 'query' ] !== '' ? '?'.$s[ 'query' ] : '' );
	$request = new Kanopi\Crs\Request\RequestData(
		method: $s[ 'body' ] !== '' ? 'POST' : $s[ 'method' ],
		uri: $uri,
		rawUri: $uri,
		queryString: $s[ 'query' ],
		protocol: 'HTTP/1.1',
		remoteAddr: '203.0.113.42',
		queryArgs: $query,
		postArgs: $post,
		cookies: [],
		headers: $headers,
		body: $s[ 'body' ],
		files: [],
	);
	$verdict = $engine->evaluate( $request );
	$rules = array_values( array_filter(
		array_map( fn( $m ) => (string)$m[ 'id' ], $verdict->matchedRules ),
		fn( $id ) => !preg_match( '/^949/', $id )
	) );
	$count++;
	$blocked += $verdict->isBlocked() ? 1 : 0;
	fwrite( $out, json_encode( [ 'id' => $s[ 'id' ], 'blocked' => $verdict->isBlocked(), 'rules' => $rules ] )."\n" );
}

fclose( $out );
printf( "%s: %d requests, %d blocked in %.1fs (%.2f ms/request)\n", $name, $count, $blocked, microtime( true ) - $started, 1000 * ( microtime( true ) - $started ) / max( 1, $count ) );
