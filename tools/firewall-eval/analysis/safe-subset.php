<?php declare( strict_types=1 );

/**
 * Splits CRS rules into those that never fired on any legitimate request ("safe") and those that did
 * ("watch"), then measures what blocking with the safe rules alone would do.
 *
 * Usage: php tools/firewall-eval/analysis/safe-subset.php [evalDir] [engine=crs-pl1] [--out=FILE]
 * --out writes the safe rule IDs, one per line. --max-legit=N lets a safe rule fire on up to N legitimate requests.
 */

$dir = $argv[ 1 ] ?? dirname( __DIR__, 3 ).'/tmp/firewall-eval';
$engine = $argv[ 2 ] ?? 'crs-pl1';
$outFile = null;
$maxLegit = 0;
foreach ( $argv as $a ) {
	if ( str_starts_with( $a, '--out=' ) ) {
		$outFile = substr( $a, 6 );
	}
	elseif ( str_starts_with( $a, '--max-legit=' ) ) {
		$maxLegit = (int)substr( $a, 12 );
	}
}
const SCORE = [ 2 => 5, 3 => 4, 4 => 3, 5 => 2 ];
// Not runnable in PHP (libinjection) or an artefact of the harness (943120 needs a Referer).
const LEAVE_OUT = [ '941100', '942100', '943120' ];

$label = [];
$source = [];
$fh = fopen( "$dir/corpus.jsonl", 'r' );
while ( ( $l = fgets( $fh ) ) !== false ) {
	$s = json_decode( $l, true );
	$label[ $s[ 'id' ] ] = $s[ 'label' ];
	$source[ $s[ 'id' ] ] = $s[ 'source' ];
}
fclose( $fh );

$hits = [];
$legitHits = [];   // rule => legitimate requests it fired on
$attackHits = [];  // rule => attack requests it fired on
$fh = fopen( "$dir/results/$engine.jsonl", 'r' );
while ( ( $l = fgets( $fh ) ) !== false ) {
	$r = json_decode( $l, true );
	if ( ( $r[ 'status' ] ?? 0 ) === 414 ) {
		continue;
	}
	$list = [];
	foreach ( $r[ 'hits' ] ?? [] as $h ) {
		if ( in_array( $h[ 'id' ], LEAVE_OUT, true ) ) {
			continue;
		}
		$list[ $h[ 'id' ] ] = max( $list[ $h[ 'id' ] ] ?? 0, SCORE[ $h[ 'sev' ] ] ?? 0 );
	}
	$hits[ $r[ 'id' ] ] = $list;
	foreach ( array_keys( $list ) as $rule ) {
		$rule = (string)$rule;
		if ( $label[ $r[ 'id' ] ] === 'benign' ) {
			$legitHits[ $rule ] = ( $legitHits[ $rule ] ?? 0 ) + 1;
		}
		else {
			$attackHits[ $rule ] = ( $attackHits[ $rule ] ?? 0 ) + 1;
		}
	}
}
fclose( $fh );

$seen = array_unique( array_merge( array_map( 'strval', array_keys( $legitHits ) ), array_map( 'strval', array_keys( $attackHits ) ) ) );
$safe = array_values( array_filter( $seen, fn( $r ) => ( $legitHits[ $r ] ?? 0 ) <= $maxLegit ) );
$watch = array_values( array_filter( $seen, fn( $r ) => ( $legitHits[ $r ] ?? 0 ) > $maxLegit ) );
sort( $safe );
printf( "Rules seen firing: %d. Never on legitimate traffic: %d. On legitimate traffic: %d.\n\n", count( $seen ), count( $safe ), count( $watch ) );

$evaluate = function ( callable $keep ) use ( $hits, $label, $source ) :array {
	$t = [];
	foreach ( $hits as $id => $list ) {
		$score = 0;
		foreach ( $list as $rule => $points ) {
			if ( $keep( (string)$rule ) ) {
				$score += $points;
			}
		}
		$g = $label[ $id ] === 'attack'
			? ( $source[ $id ] === 'mgm' ? 'attack MGM' : ( $source[ $id ] === 'fixture:wordpress-attacks' ? 'attack WP exploits' : 'attack other' ) )
			: ( $source[ $id ] === 'openappsec' ? 'legit browsing' : 'legit WordPress + prose' );
		$t[ $g ][ 0 ] = ( $t[ $g ][ 0 ] ?? 0 ) + ( $score >= 5 ? 1 : 0 );
		$t[ $g ][ 1 ] = ( $t[ $g ][ 1 ] ?? 0 ) + 1;
	}
	ksort( $t );
	return $t;
};
foreach ( [
	'All CRS PL1 rules PHP can run' => fn( $r ) => true,
	'Safe rules only'               => fn( $r ) => in_array( $r, $safe, true ),
] as $name => $keep ) {
	echo "$name:\n";
	foreach ( $evaluate( $keep ) as $g => [ $n, $d ] ) {
		printf( "  %-26s %6d of %6d  %6.2f%%\n", $g, $n, $d, 100 * $n / $d );
	}
}

// Watch rules, by legitimate requests they fired on.
uksort( $watch, fn() => 0 );
usort( $watch, fn( $a, $b ) => $legitHits[ $b ] <=> $legitHits[ $a ] );
echo "\nRules that fired on legitimate traffic (legitimate | attack requests):\n";
foreach ( $watch as $r ) {
	printf( "  %s %6d %6d\n", $r, $legitHits[ $r ], $attackHits[ $r ] ?? 0 );
}
if ( $outFile !== null ) {
	file_put_contents( $outFile, implode( "\n", $safe )."\n" );
	echo "\nSafe rule IDs written to $outFile\n";
}
