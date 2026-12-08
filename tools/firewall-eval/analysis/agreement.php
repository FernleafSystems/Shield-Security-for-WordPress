<?php
// Agreement between two engines' verdicts, per source and label, plus the rules behind disagreements.
[ , $dir, $a, $b ] = $argv;
$group = [];
foreach ( new SplFileObject( "$dir/corpus.jsonl" ) as $l ) {
	if ( trim( $l ) === '' ) {
		continue;
	}
	$s = json_decode( $l, true );
	$group[ $s[ 'id' ] ] = $s[ 'source' ].' '.$s[ 'label' ];
}
$load = function ( $name ) use ( $dir ) {
	$r = [];
	foreach ( new SplFileObject( "$dir/results/$name.jsonl" ) as $l ) {
		if ( trim( $l ) !== '' ) {
			$x = json_decode( $l, true );
			$r[ $x[ 'id' ] ] = $x;
		}
	}
	return $r;
};
$ra = $load( $a );
$rb = $load( $b );
$t = [];
$onlyRules = [ 'a' => [], 'b' => [] ];
foreach ( $ra as $id => $x ) {
	if ( !isset( $rb[ $id ], $group[ $id ] ) ) {
		continue;
	}
	$g = $group[ $id ];
	$t[ $g ][ 'n' ] = ( $t[ $g ][ 'n' ] ?? 0 ) + 1;
	$t[ $g ][ 'a' ] = ( $t[ $g ][ 'a' ] ?? 0 ) + ( $x[ 'blocked' ] ? 1 : 0 );
	$t[ $g ][ 'b' ] = ( $t[ $g ][ 'b' ] ?? 0 ) + ( $rb[ $id ][ 'blocked' ] ? 1 : 0 );
	if ( $x[ 'blocked' ] !== $rb[ $id ][ 'blocked' ] ) {
		$t[ $g ][ 'diff' ] = ( $t[ $g ][ 'diff' ] ?? 0 ) + 1;
		$side = $x[ 'blocked' ] ? 'a' : 'b';
		foreach ( ( $side === 'a' ? $x : $rb[ $id ] )[ 'rules' ] as $rule ) {
			$onlyRules[ $side ][ $rule ] = ( $onlyRules[ $side ][ $rule ] ?? 0 ) + 1;
		}
	}
}
ksort( $t );
printf( "%-40s %7s %8s %8s %6s\n", 'group', 'n', $a, $b, 'differ' );
foreach ( $t as $g => $v ) {
	printf( "%-40s %7d %7.1f%% %7.1f%% %6d\n", $g, $v[ 'n' ], 100 * $v[ 'a' ] / $v[ 'n' ], 100 * $v[ 'b' ] / $v[ 'n' ], $v[ 'diff' ] ?? 0 );
}
foreach ( [ 'a' => $a, 'b' => $b ] as $k => $name ) {
	arsort( $onlyRules[ $k ] );
	echo "\nRules in requests only $name blocked: ";
	echo implode( ', ', array_map( fn( $r, $c ) => "{$r} x{$c}", array_keys( array_slice( $onlyRules[ $k ], 0, 15, true ) ), array_slice( $onlyRules[ $k ], 0, 15, true ) ) ), "\n";
}
