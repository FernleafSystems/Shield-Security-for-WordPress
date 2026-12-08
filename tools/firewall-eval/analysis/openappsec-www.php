<?php
// Blocks on each recorded site's main web host (www.<brand>... or <brand>.<tld>), with sample values.
[ , $dir ] = $argv;
$engines = array_slice( $argv, 2 );
$ignore = [ '943120', '920360', '920370' ];

$brandOf = function ( string $site ) :string {
	$s = preg_replace( '/^2024_/', '', $site );
	$s = preg_replace( '/_(al|hl|ni)$/', '', $s );
	return preg_replace( '/[^a-z0-9]/', '', explode( '_', $s )[ 0 ] );
};

$main = [];
$fh = fopen( "$dir/corpus.jsonl", 'r' );
while ( ( $l = fgets( $fh ) ) !== false ) {
	$s = json_decode( $l, true );
	if ( $s[ 'source' ] !== 'openappsec' ) {
		continue;
	}
	$brand = $brandOf( $s[ 'meta' ][ 'site' ] );
	$host = preg_replace( '/:\d+$/', '', $s[ 'meta' ][ 'host' ] ?? '' );
	$first = explode( '.', preg_replace( '/^(www\d?|m)\./', '', $host ) )[ 0 ];
	if ( strlen( $brand ) >= 3 && preg_replace( '/[^a-z0-9]/', '', $first ) === $brand ) {
		$main[ $s[ 'id' ] ] = [ $host, $s[ 'path' ], $s[ 'query' ], $s[ 'body' ] ];
	}
}
fclose( $fh );
printf( "Requests to a site's main host: %d\n", count( $main ) );

mt_srand( 7 );
foreach ( $engines as $e ) {
	$n = 0;
	$rules = [];
	$examples = [];
	$fh = fopen( "$dir/results/$e.jsonl", 'r' );
	while ( ( $l = fgets( $fh ) ) !== false ) {
		$r = json_decode( $l, true );
		if ( empty( $r[ 'blocked' ] ) || !isset( $main[ $r[ 'id' ] ] ) ) {
			continue;
		}
		$real = array_values( array_filter( array_unique( $r[ 'rules' ] ?? [] ), fn( $id ) => !in_array( (string)$id, $ignore, true ) && ( !str_starts_with( (string)$id, '920' ) || in_array( (string)$id, [ '920440', '920230' ], true ) ) ) );
		if ( str_starts_with( $e, 'shield' ) ) {
			$real = $r[ 'rules' ];
		}
		if ( empty( $real ) ) {
			continue;
		}
		$n++;
		foreach ( $real as $rule ) {
			$rules[ $rule ] = ( $rules[ $rule ] ?? 0 ) + 1;
		}
		if ( mt_rand( 1, 100 ) <= 6 && count( $examples ) < 14 ) {
			[ $host, $path, $query, $body ] = $main[ $r[ 'id' ] ];
			$examples[] = sprintf( "    [%s] %s%s?%s%s", implode( ',', $real ), $host, $path,
				mb_substr( urldecode( $query ), 0, 150 ), $body !== '' ? ' BODY '.mb_substr( urldecode( $body ), 0, 100 ) : '' );
		}
	}
	fclose( $fh );
	arsort( $rules );
	printf( "\n%s: %d blocked (%.2f%%)\n  rules: %s\n%s\n", $e, $n, 100 * $n / count( $main ),
		implode( ', ', array_map( fn( $k, $v ) => "{$k} x{$v}", array_keys( array_slice( $rules, 0, 10, true ) ), array_slice( $rules, 0, 10, true ) ) ),
		implode( "\n", $examples ) );
}
