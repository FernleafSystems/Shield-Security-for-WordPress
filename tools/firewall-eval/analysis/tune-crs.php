<?php declare( strict_types=1 );

/**
 * Simulates CRS tuning by re-scoring recorded rule hits, instead of re-running the engine.
 *
 * Each CRS result line records every rule hit with its severity and the variable it matched. CRS blocks
 * when the summed anomaly score reaches the inbound threshold, so removing rules, excluding parameters or
 * changing the threshold can be replayed exactly. The baseline is checked against the real 403s first.
 *
 * Usage: php tools/firewall-eval/analysis/tune-crs.php [evalDir] [engine=crs-pl1]
 */

$dir = $argv[ 1 ] ?? dirname( __DIR__, 3 ).'/tmp/firewall-eval';
$engine = $argv[ 2 ] ?? 'crs-pl1';

const SCORE = [ 2 => 5, 3 => 4, 4 => 3, 5 => 2 ];

$brandOf = function ( string $site ) :string {
	$s = preg_replace( '/^2024_/', '', $site );
	$s = preg_replace( '/_(al|hl|ni)$/', '', $s );
	return preg_replace( '/[^a-z0-9]/', '', explode( '_', $s )[ 0 ] );
};

/** Each request's evaluation groups. */
$groups = [];
$fh = fopen( "$dir/corpus.jsonl", 'r' );
while ( ( $l = fgets( $fh ) ) !== false ) {
	$s = json_decode( $l, true );
	$g = [];
	if ( $s[ 'label' ] === 'attack' ) {
		$g[] = 'attack: '.( $s[ 'source' ] === 'mgm' ? 'MGM' : ( $s[ 'source' ] === 'fixture:wordpress-attacks' ? 'WordPress exploits' : 'other sets' ) );
	}
	elseif ( $s[ 'source' ] === 'openappsec' ) {
		$brand = $brandOf( $s[ 'meta' ][ 'site' ] );
		$host = preg_replace( '/:\d+$/', '', $s[ 'meta' ][ 'host' ] ?? '' );
		$labels = explode( '.', $host );
		$compact = preg_replace( '/[^a-z0-9]/', '', implode( '.', array_slice( $labels, -3 ) ) );
		if ( strlen( $brand ) >= 3 && str_contains( $compact, $brand ) ) {
			$g[] = 'legit: browsing, first-party';
			$first = explode( '.', preg_replace( '/^(www\d?|m)\./', '', $host ) )[ 0 ];
			if ( preg_replace( '/[^a-z0-9]/', '', $first ) === $brand ) {
				$g[] = 'legit: browsing, main host';
			}
		}
	}
	elseif ( $s[ 'source' ] === 'fixture:wordpress-benign' ) {
		$g[] = 'legit: WordPress ordinary';
	}
	elseif ( $s[ 'source' ] === 'fixture:wordpress-benign-technical' ) {
		$g[] = 'legit: WordPress technical';
	}
	elseif ( $s[ 'source' ] === 'wp-content' ) {
		$g[] = 'legit: WP '.$s[ 'category' ];
	}
	if ( $g ) {
		$groups[ $s[ 'id' ] ] = $g;
	}
}
fclose( $fh );

/** id => [ [rule, score, var], ... ] and the real verdicts. */
$hits = [];
$real = [];
$fh = fopen( "$dir/results/$engine.jsonl", 'r' );
while ( ( $l = fgets( $fh ) ) !== false ) {
	$r = json_decode( $l, true );
	if ( !isset( $groups[ $r[ 'id' ] ] ) || ( $r[ 'status' ] ?? 0 ) === 414 ) {
		continue;
	}
	$real[ $r[ 'id' ] ] = (bool)$r[ 'blocked' ];
	$hits[ $r[ 'id' ] ] = array_map( fn( $h ) => [ $h[ 'id' ], SCORE[ $h[ 'sev' ] ] ?? 0, $h[ 'var' ] ], $r[ 'hits' ] ?? [] );
}
fclose( $fh );

/**
 * @param callable $keep fn( rule, var, id ) => bool, false drops that hit
 * @param bool $perMessage score every message (true) or each rule once (false)
 */
$verdicts = function ( callable $keep, int $threshold = 5, bool $perMessage = false ) use ( $hits ) :array {
	$out = [];
	foreach ( $hits as $id => $list ) {
		$score = 0;
		$seen = [];
		foreach ( $list as [ $rule, $points, $var ] ) {
			if ( !$keep( $rule, $var, $id ) || ( !$perMessage && isset( $seen[ $rule ] ) ) ) {
				continue;
			}
			$seen[ $rule ] = true;
			$score += $points;
		}
		$out[ $id ] = $score >= $threshold;
	}
	return $out;
};

$rates = function ( array $v ) use ( $groups ) :array {
	$t = [];
	foreach ( $v as $id => $blocked ) {
		foreach ( $groups[ $id ] as $g ) {
			$t[ $g ][ 0 ] = ( $t[ $g ][ 0 ] ?? 0 ) + ( $blocked ? 1 : 0 );
			$t[ $g ][ 1 ] = ( $t[ $g ][ 1 ] ?? 0 ) + 1;
		}
	}
	ksort( $t );
	return $t;
};

// 1. Does re-scoring reproduce the real verdicts?
foreach ( [ 'each rule once' => false, 'every message' => true ] as $label => $perMessage ) {
	$v = $verdicts( fn() => true, 5, $perMessage );
	$agree = count( array_filter( array_keys( $v ), fn( $id ) => $v[ $id ] === $real[ $id ] ) );
	printf( "Re-scoring with %s reproduces %d of %d real verdicts (%.3f%%)\n", $label, $agree, count( $v ), 100 * $agree / count( $v ) );
}
echo "\n";

// 943120 needs a Referer the runner never sends, so it is left out of every scenario.
$artefact = fn( $rule ) => $rule !== '943120';

$scenarios = [];
$scenarios[ 'A. CRS level 1 as shipped' ] = $verdicts( $artefact );

// 2. Which rules cost the most legitimate traffic for the fewest attacks? Remove each one alone.
$base = $scenarios[ 'A. CRS level 1 as shipped' ];
$baseRates = $rates( $base );
$ruleSet = [];
foreach ( $hits as $list ) {
	foreach ( $list as [ $rule ] ) {
		$ruleSet[ $rule ] = true;
	}
}
$impact = [];
foreach ( array_keys( $ruleSet ) as $rule ) {
	$rule = (string)$rule; // numeric array keys come back as integers
	$v = $verdicts( fn( $r ) => $r !== '943120' && $r !== $rule );
	$legitSaved = 0;
	$attacksLost = 0;
	$wpSaved = 0;
	foreach ( $v as $id => $b ) {
		if ( $b === $base[ $id ] ) {
			continue;
		}
		$isAttack = str_starts_with( $groups[ $id ][ 0 ], 'attack' );
		if ( $isAttack ) {
			$attacksLost++;
		}
		elseif ( in_array( 'legit: browsing, first-party', $groups[ $id ], true ) ) {
			$legitSaved++;
		}
		if ( !$isAttack && str_starts_with( $groups[ $id ][ 0 ], 'legit: W' ) ) {
			$wpSaved++;
		}
	}
	if ( $legitSaved + $wpSaved > 0 ) {
		$impact[ $rule ] = [ $legitSaved, $wpSaved, $attacksLost ];
	}
}
uasort( $impact, fn( $a, $b ) => ( $b[ 0 ] + 50 * $b[ 1 ] ) <=> ( $a[ 0 ] + 50 * $a[ 1 ] ) );
echo "Removing one rule: first-party browsing requests unblocked | WordPress requests unblocked | attacks no longer blocked\n";
foreach ( array_slice( $impact, 0, 25, true ) as $rule => [ $l, $w, $a ] ) {
	printf( "  %-7s %6d %4d %6d\n", $rule, $l, $w, $a );
}
echo "\n";

// 3. Scenarios.
$scenarios[ 'B. Threshold 10 (two critical rules needed)' ] = $verdicts( $artefact, 10 );
$scenarios[ 'C. Threshold 7' ] = $verdicts( $artefact, 7 );

// Rules whose legitimate cost far outweighs what they catch alone in this corpus.
$noisy = array_map( 'strval', array_keys( array_filter( $impact, fn( $x ) => $x[ 0 ] + 50 * $x[ 1 ] >= 50 && $x[ 2 ] * 10 < $x[ 0 ] + 50 * $x[ 1 ] ) ) );
sort( $noisy );
printf( "Noisy rules (legitimate cost over 10x the attacks they alone catch): %s\n\n", implode( ', ', $noisy ) );
$scenarios[ 'D. Remove the noisy rules' ] = $verdicts( fn( $r ) => $r !== '943120' && !in_array( $r, $noisy, true ) );

// WordPress rich-text fields: no XSS rules on post content, excerpts or comments (as for users WordPress
// already lets post unfiltered HTML).
$richText = fn( $var ) => (bool)preg_match( '/^ARGS(_POST)?:(message|content|excerpt|comment)$/', $var );
$scenarios[ 'E. No XSS rules on rich-text fields' ] = $verdicts( fn( $r, $var ) => $r !== '943120' && !( str_starts_with( $r, '941' ) && $richText( $var ) ) );

$scenarios[ 'F. D + E' ] = $verdicts( fn( $r, $var ) => $r !== '943120' && !in_array( $r, $noisy, true ) && !( str_starts_with( $r, '941' ) && $richText( $var ) ) );

// Two tiers: block at 10; 5 to 9 only logs and adds an offense.
$scenarios[ 'G. F, blocking only at 10 (5-9 logs and counts an offense)' ] = $verdicts( fn( $r, $var ) => $r !== '943120' && !in_array( $r, $noisy, true ) && !( str_starts_with( $r, '941' ) && $richText( $var ) ), 10 );

// What a PHP engine can run: no libinjection (941100, 942100), whose hits also carry no variable name.
$php = fn( $r ) => !in_array( $r, [ '943120', '941100', '942100' ], true );
$noisyPhp = array_values( array_diff( $noisy, [ '941100', '942100' ] ) );
$scenarios[ 'P. Without libinjection (what PHP can run)' ] = $verdicts( $php );
$scenarios[ 'Q. P + no XSS rules on rich-text fields' ] = $verdicts( fn( $r, $var ) => $php( $r ) && !( str_starts_with( $r, '941' ) && $richText( $var ) ) );
$scenarios[ 'R. Q + remove the noisy rules' ] = $verdicts( fn( $r, $var ) => $php( $r ) && !in_array( $r, $noisyPhp, true ) && !( str_starts_with( $r, '941' ) && $richText( $var ) ) );
$scenarios[ 'S. Q, blocking only at 10 (5-9 logs and counts an offense)' ] = $verdicts( fn( $r, $var ) => $php( $r ) && !( str_starts_with( $r, '941' ) && $richText( $var ) ), 10 );

$allGroups = array_keys( $baseRates );
printf( "%-62s", 'Scenario' );
foreach ( $allGroups as $g ) {
	printf( " | %s", $g );
}
echo "\n";
foreach ( $scenarios as $name => $v ) {
	$t = $rates( $v );
	printf( "%-62s", $name );
	foreach ( $allGroups as $g ) {
		printf( " | %s", sprintf( '%.2f%% (%d)', 100 * $t[ $g ][ 0 ] / $t[ $g ][ 1 ], $t[ $g ][ 0 ] ) );
	}
	echo "\n";
}
echo "\nGroup sizes: ".implode( ', ', array_map( fn( $g ) => "$g ".$baseRates[ $g ][ 1 ], $allGroups ) )."\n";
