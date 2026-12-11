<?php
// open-appsec false positives split into first-party (the recorded site's own hosts) and third-party traffic,
// with estimates that leave out rules whose hits are artefacts of the test setup.
[ , $dir ] = $argv;
$engines = array_slice( $argv, 2 );

// Rules discounted per engine: 943120 needs a Referer the runner never sends; kanopi's 920360/920370 are
// argument length limits CRS leaves unset unless a site configures them; 920* alone score too low to block.
$artefacts = [ '943120', '920360', '920370' ];

$brandOf = function ( string $site ) :string {
	$s = preg_replace( '/^2024_/', '', $site );
	$s = preg_replace( '/_(al|hl|ni)$/', '', $s );
	return preg_replace( '/[^a-z0-9]/', '', explode( '_', $s )[ 0 ] );
};
$domainOf = function ( string $host ) :string {
	$host = preg_replace( '/:\d+$/', '', $host );
	$labels = explode( '.', $host );
	return implode( '.', array_slice( $labels, -3 ) );
};

$info = [];   // id => [party, host]
$sitesWithFirst = [];
$counts = [ 'first' => 0, 'third' => 0 ];
$fh = fopen( "$dir/corpus.jsonl", 'r' );
while ( ( $l = fgets( $fh ) ) !== false ) {
	$s = json_decode( $l, true );
	if ( $s[ 'source' ] !== 'openappsec' ) {
		continue;
	}
	$brand = $brandOf( $s[ 'meta' ][ 'site' ] );
	$host = $s[ 'meta' ][ 'host' ] ?? '';
	$compact = preg_replace( '/[^a-z0-9]/', '', $domainOf( $host ) );
	$party = $brand !== '' && strlen( $brand ) >= 3 && str_contains( $compact, $brand ) ? 'first' : 'third';
	if ( $party === 'first' ) {
		$sitesWithFirst[ $s[ 'meta' ][ 'site' ] ] = true;
	}
	$counts[ $party ]++;
	$info[ $s[ 'id' ] ] = [ $party, $host ];
}
fclose( $fh );
printf( "open-appsec requests: %d first-party, %d third-party; sites with first-party traffic found: %d\n\n",
	$counts[ 'first' ], $counts[ 'third' ], count( $sitesWithFirst ) );

printf( "%-24s %12s %12s %22s %22s\n", 'engine', 'first-party', 'third-party', 'first, w/o artefacts', 'third, w/o artefacts' );
$topRules = [];
$topHosts = [];
foreach ( $engines as $e ) {
	$b = [ 'first' => 0, 'third' => 0 ];
	$bClean = [ 'first' => 0, 'third' => 0 ];
	$fh = fopen( "$dir/results/$e.jsonl", 'r' );
	while ( ( $l = fgets( $fh ) ) !== false ) {
		$r = json_decode( $l, true );
		if ( empty( $r[ 'blocked' ] ) || !isset( $info[ $r[ 'id' ] ] ) ) {
			continue;
		}
		[ $party, $host ] = $info[ $r[ 'id' ] ];
		$b[ $party ]++;
		$rules = array_unique( $r[ 'rules' ] ?? [] );
		$isCrs = !str_starts_with( $e, 'shield' );
		$real = $isCrs
			? array_filter( $rules, fn( $id ) => !in_array( (string)$id, $artefacts, true ) && !str_starts_with( (string)$id, '920' ) || in_array( (string)$id, [ '920440', '920230' ], true ) )
			: $rules;
		if ( !empty( $real ) ) {
			$bClean[ $party ]++;
			if ( $party === 'first' ) {
				foreach ( $real as $rule ) {
					$topRules[ $e ][ $rule ] = ( $topRules[ $e ][ $rule ] ?? 0 ) + 1;
				}
			}
			$topHosts[ $e ][ $party ][ $host ] = ( $topHosts[ $e ][ $party ][ $host ] ?? 0 ) + 1;
		}
	}
	fclose( $fh );
	printf( "%-24s %11.2f%% %11.2f%% %21.2f%% %21.2f%%\n", $e,
		100 * $b[ 'first' ] / $counts[ 'first' ], 100 * $b[ 'third' ] / $counts[ 'third' ],
		100 * $bClean[ 'first' ] / $counts[ 'first' ], 100 * $bClean[ 'third' ] / $counts[ 'third' ] );
}
foreach ( $engines as $e ) {
	if ( empty( $topRules[ $e ] ) ) {
		continue;
	}
	arsort( $topRules[ $e ] );
	echo "\n$e first-party rules: ";
	foreach ( array_slice( $topRules[ $e ], 0, 12, true ) as $rule => $n ) {
		echo "{$rule} x{$n}, ";
	}
	foreach ( [ 'first', 'third' ] as $p ) {
		arsort( $topHosts[ $e ][ $p ] );
		echo "\n  top $p-party hosts: ";
		foreach ( array_slice( $topHosts[ $e ][ $p ], 0, 8, true ) as $h => $n ) {
			echo "{$h} x{$n}, ";
		}
	}
	echo "\n";
}
