<?php declare( strict_types=1 );

/**
 * Times each rule's first evaluation in a fresh process, to find where one-off start-up cost goes.
 *
 * Usage: php tools/firewall-eval/bench-rule-first-use.php --engine=DIR --json=FILE
 * FILE is a rules export from bench-subset-load.php.
 */

$opts = getopt( '', [ 'engine:', 'json:' ] );
$engineDir = $opts[ 'engine' ];
spl_autoload_register( function ( string $class ) use ( $engineDir ) {
	if ( str_starts_with( $class, 'Kanopi\\Crs\\' ) ) {
		$file = $engineDir.'/src/'.str_replace( '\\', '/', substr( $class, strlen( 'Kanopi\\Crs\\' ) ) ).'.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
} );

$data = json_decode( file_get_contents( $opts[ 'json' ] ), true );
$query = 'utm_source=newsletter&utm_medium=email&s=garden+furniture&paged=2';
parse_str( $query, $args );
$request = new Kanopi\Crs\Request\RequestData(
	method: 'GET', uri: '/?'.$query, rawUri: '/?'.$query, queryString: $query, protocol: 'HTTP/1.1',
	remoteAddr: '203.0.113.42', queryArgs: $args,
	headers: [ 'Host' => 'example.com', 'User-Agent' => 'Mozilla/5.0', 'Accept' => 'text/html', 'Referer' => 'https://example.com/' ],
);

// Warm the engine's own code with an empty rule set, so only per-rule cost is left.
( new Kanopi\Crs\CrsEngine( new Kanopi\Crs\CrsConfig( paranoia: 1 ), Kanopi\Crs\Runtime\RuleSet::fromCompiledArray( [ 'rules' => [] ] ) ) )->evaluate( $request );

$times = [];
foreach ( $data[ 'rules' ] as $rule ) {
	$engine = new Kanopi\Crs\CrsEngine( new Kanopi\Crs\CrsConfig( paranoia: 1 ), Kanopi\Crs\Runtime\RuleSet::fromCompiledArray( [ 'rules' => [ $rule ] ] ) );
	$t = hrtime( true );
	$engine->evaluate( $request );
	$times[ $rule[ 'id' ].' '.( $rule[ 'operator' ] ?? '' ).' '.strlen( (string)( $rule[ 'operator_arg' ] ?? '' ) ).'B' ] = ( hrtime( true ) - $t ) / 1e6;
}
arsort( $times );
printf( "Sum of first-use times: %.1f ms over %d rules\n", array_sum( $times ), count( $times ) );
foreach ( array_slice( $times, 0, 12, true ) as $k => $ms ) {
	printf( "  %-28s %7.2f ms\n", $k, $ms );
}
