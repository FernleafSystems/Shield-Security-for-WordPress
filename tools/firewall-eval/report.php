<?php declare( strict_types=1 );

/**
 * Compares engine results over the evaluation corpus and writes a Markdown report.
 *
 * Usage: php tools/firewall-eval/report.php engine1 engine2 ... [--out=FILE] [--corpus=FILE]
 * Each engine name refers to tmp/firewall-eval/results/<name>.jsonl.
 *
 * The corpus can hold hundreds of thousands of requests, so only each request's labels are kept in
 * memory, and only the blocked results. Values for the detail tables are read back from the corpus.
 */

$root = dirname( __DIR__, 2 );
$evalDir = $root.'/tmp/firewall-eval';
$engines = [];
$outFile = $evalDir.'/report.md';
$corpusFile = $evalDir.'/corpus.jsonl';
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( str_starts_with( $arg, '--out=' ) ) {
		$outFile = substr( $arg, 6 );
	}
	elseif ( str_starts_with( $arg, '--corpus=' ) ) {
		$corpusFile = substr( $arg, 9 );
	}
	else {
		$engines[] = $arg;
	}
}

$eachLine = function ( string $file ) :Generator {
	$fh = fopen( $file, 'r' );
	while ( ( $line = fgets( $fh ) ) !== false ) {
		if ( trim( $line ) !== '' ) {
			yield json_decode( $line, true );
		}
	}
	fclose( $fh );
};

/** id => [source, label, category, desc] */
$samples = [];
foreach ( $eachLine( $corpusFile ) as $s ) {
	$samples[ $s[ 'id' ] ] = [ $s[ 'source' ], $s[ 'label' ], $s[ 'category' ], $s[ 'meta' ][ 'desc' ] ?? '' ];
}

/** engine => id => [rules, param] for blocked requests only */
$blocked = [];
foreach ( $engines as $engine ) {
	$blocked[ $engine ] = [];
	foreach ( $eachLine( "$evalDir/results/$engine.jsonl" ) as $r ) {
		if ( !empty( $r[ 'blocked' ] ) ) {
			$blocked[ $engine ][ $r[ 'id' ] ] = [ array_values( array_unique( $r[ 'rules' ] ?? [] ) ), $r[ 'param' ] ?? null ];
		}
	}
}

$pct = fn( int $n, int $d ) => $d === 0 ? '-' : sprintf( '%.1f%%', 100 * $n / $d );
$cell = fn( string $s ) => str_replace( [ '|', "\n", "\r" ], [ '\|', ' ', ' ' ], $s );
$snip = function ( string $s, int $len = 90 ) use ( $cell ) {
	$s = $cell( $s );
	return mb_strlen( $s ) > $len ? mb_substr( $s, 0, $len ).'…' : $s;
};

/** Legitimate traffic falls into three kinds, kept apart because they answer different questions. */
$benignKind = function ( string $source ) :string {
	if ( $source === 'openappsec' ) {
		return 'real browsing';
	}
	if ( $source === 'wp-content' || str_starts_with( $source, 'fixture:' ) ) {
		return 'WordPress';
	}
	return 'tricky prose';
};

/** Rows of [group label => [engine => [hits, total]]] */
$tally = function ( callable $groupOf, string $label ) use ( $samples, $blocked, $engines ) :array {
	$rows = [];
	foreach ( $samples as $id => $s ) {
		if ( $s[ 1 ] !== $label ) {
			continue;
		}
		$g = $groupOf( $s );
		foreach ( $engines as $e ) {
			$rows[ $g ][ $e ][ 1 ] = ( $rows[ $g ][ $e ][ 1 ] ?? 0 ) + 1;
			$rows[ $g ][ $e ][ 0 ] = ( $rows[ $g ][ $e ][ 0 ] ?? 0 ) + ( isset( $blocked[ $e ][ $id ] ) ? 1 : 0 );
		}
	}
	ksort( $rows );
	return $rows;
};

$table = function ( array $rows, string $firstCol ) use ( $engines, $pct ) :string {
	$md = "| $firstCol | Requests | ".implode( ' | ', $engines )." |\n";
	$md .= '|---|---:|'.str_repeat( '---:|', count( $engines ) )."\n";
	foreach ( $rows as $g => $byEngine ) {
		$total = reset( $byEngine )[ 1 ];
		$md .= "| $g | $total | ".implode( ' | ', array_map( fn( $e ) => $pct( $byEngine[ $e ][ 0 ], $byEngine[ $e ][ 1 ] ), $engines ) )." |\n";
	}
	return $md;
};

$md = "# Firewall pattern evaluation\n\n";
$md .= 'Generated '.gmdate( 'Y-m-d H:i' )." UTC from ".count( $samples )." requests.\n\n";

$md .= "## Attacks blocked (higher is better)\n\nBy source:\n\n";
$md .= $table( $tally( fn( $s ) => $s[ 0 ], 'attack' ), 'Source' );
$md .= "\nBy source and category:\n\n";
$md .= $table( $tally( fn( $s ) => $s[ 0 ].' / '.$s[ 2 ], 'attack' ), 'Source / category' );

$md .= "\n## Legitimate requests blocked (lower is better)\n\n";
$md .= $table( $tally( fn( $s ) => $s[ 0 ], 'benign' ), 'Source' );
$md .= "\nBy source and category:\n\n";
$md .= $table( $tally( fn( $s ) => $s[ 0 ].' / '.$s[ 2 ], 'benign' ), 'Source / category' );

// open-appsec: how widely the blocks spread across the 692 recorded sites.
$siteOf = [];
foreach ( $samples as $id => $s ) {
	if ( $s[ 0 ] === 'openappsec' ) {
		$siteOf[ $id ] = explode( ':', $id )[ 1 ];
	}
}
if ( !empty( $siteOf ) ) {
	$sites = count( array_unique( $siteOf ) );
	$md .= "\nReal browsing traffic (open-appsec), by recorded site ($sites sites):\n\n";
	$md .= "| Engine | Sites with any request blocked | Sites with over 1% of requests blocked |\n|---|---:|---:|\n";
	$perSite = array_count_values( $siteOf );
	foreach ( $engines as $e ) {
		$hits = [];
		foreach ( $blocked[ $e ] as $id => $_ ) {
			if ( isset( $siteOf[ $id ] ) ) {
				$hits[ $siteOf[ $id ] ] = ( $hits[ $siteOf[ $id ] ] ?? 0 ) + 1;
			}
		}
		$over = count( array_filter( $hits, fn( $n, $site ) => $n / $perSite[ $site ] > 0.01, ARRAY_FILTER_USE_BOTH ) );
		$md .= "| $e | ".count( $hits ).' ('.$pct( count( $hits ), $sites ).') | '.$over.' ('.$pct( $over, $sites ).") |\n";
	}
}

// Rules ranked by how much legitimate traffic they block, split by the kind of legitimate traffic.
$kinds = [ 'WordPress', 'real browsing', 'tricky prose' ];
$md .= "\n## Rules that block legitimate requests\n\n";
$md .= "WordPress = curated WordPress requests and theme test content; real browsing = open-appsec;\n";
$md .= "tricky prose = the GoTestWAF and MGM legitimate sets. Ranked by total legitimate requests blocked.\n";
foreach ( $engines as $e ) {
	$ruleBenign = [];
	$ruleAttack = [];
	foreach ( $blocked[ $e ] as $id => [ $rules ] ) {
		$s = $samples[ $id ] ?? null;
		if ( $s === null ) {
			continue;
		}
		foreach ( $rules as $rule ) {
			if ( $s[ 1 ] === 'benign' ) {
				$k = $benignKind( $s[ 0 ] );
				$ruleBenign[ $rule ][ $k ] = ( $ruleBenign[ $rule ][ $k ] ?? 0 ) + 1;
				$ruleBenign[ $rule ][ 'all' ] = ( $ruleBenign[ $rule ][ 'all' ] ?? 0 ) + 1;
			}
			else {
				$ruleAttack[ $rule ] = ( $ruleAttack[ $rule ] ?? 0 ) + 1;
			}
		}
	}
	uasort( $ruleBenign, fn( $a, $b ) => $b[ 'all' ] <=> $a[ 'all' ] );
	$md .= "\n### $e\n\n";
	if ( empty( $ruleBenign ) ) {
		$md .= "None.\n";
		continue;
	}
	$md .= '| Rule | '.implode( ' | ', $kinds )." | Attack requests |\n|---|".str_repeat( '---:|', count( $kinds ) + 1 )."\n";
	foreach ( array_slice( $ruleBenign, 0, 25, true ) as $rule => $n ) {
		$md .= '| `'.$cell( (string)$rule ).'` | '.implode( ' | ', array_map( fn( $k ) => $n[ $k ] ?? 0, $kinds ) ).' | '.( $ruleAttack[ $rule ] ?? 0 )." |\n";
	}
}

// Every curated WordPress request, side by side.
$md .= "\n## Curated WordPress requests\n\nB = blocked. Attacks should all be B; legitimate requests none.\n\n";
$md .= '| Fixture | Request | '.implode( ' | ', $engines )." |\n|---|---|".str_repeat( '---|', count( $engines ) )."\n";
foreach ( $samples as $id => $s ) {
	if ( !str_starts_with( $s[ 0 ], 'fixture:' ) ) {
		continue;
	}
	$flags = array_map( function ( $e ) use ( $blocked, $id, $s ) {
		$isBlocked = isset( $blocked[ $e ][ $id ] );
		$wrong = $isBlocked === ( $s[ 1 ] === 'benign' );
		return ( $isBlocked ? 'B' : '·' ).( $wrong ? ' ✗' : '' );
	}, $engines );
	$md .= '| '.substr( $s[ 0 ], 8 ).' | '.$cell( $s[ 3 ] !== '' ? $s[ 3 ] : (string)$id ).' | '.implode( ' | ', $flags )." |\n";
}

// Legitimate requests blocked, with the value, for review. Up to 40 per source and engine, spread evenly.
$perSource = 40;
$blockedBenign = [];
foreach ( $engines as $e ) {
	foreach ( $blocked[ $e ] as $id => $_ ) {
		if ( ( $samples[ $id ][ 1 ] ?? '' ) === 'benign' ) {
			$blockedBenign[ $e ][ $samples[ $id ][ 0 ] ][] = $id;
		}
	}
}
$shown = [];
foreach ( $blockedBenign as $e => $bySource ) {
	foreach ( $bySource as $source => $ids ) {
		$step = max( 1, (int)ceil( count( $ids ) / $perSource ) );
		for ( $i = 0; $i < count( $ids ); $i += $step ) {
			$shown[ $ids[ $i ] ] = true;
		}
	}
}
$values = [];
foreach ( $eachLine( $corpusFile ) as $s ) {
	if ( isset( $shown[ $s[ 'id' ] ] ) ) {
		parse_str( $s[ 'query' ], $q );
		parse_str( $s[ 'body' ], $p );
		$values[ $s[ 'id' ] ] = array_merge( $q, $p );
	}
}

$md .= "\n## Legitimate requests blocked, in detail\n\nUp to $perSource examples per source, spread evenly.\n";
foreach ( $engines as $e ) {
	$total = array_sum( array_map( 'count', $blockedBenign[ $e ] ?? [] ) );
	$md .= "\n### $e ($total)\n\n";
	if ( $total === 0 ) {
		$md .= "None.\n";
		continue;
	}
	$md .= "| Source | Value | Rules |\n|---|---|---|\n";
	foreach ( $blockedBenign[ $e ] as $source => $ids ) {
		$step = max( 1, (int)ceil( count( $ids ) / $perSource ) );
		for ( $i = 0; $i < count( $ids ); $i += $step ) {
			$id = $ids[ $i ];
			[ $rules, $param ] = $blocked[ $e ][ $id ];
			$vals = $values[ $id ] ?? [];
			$value = $param !== null && isset( $vals[ $param ] ) && is_string( $vals[ $param ] )
				? $vals[ $param ]
				: json_encode( $vals, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
			$md .= '| '.$source.' | '.$snip( (string)$value ).' | '.$cell( implode( ', ', $rules ) )." |\n";
		}
		if ( count( $ids ) > $perSource ) {
			$md .= "| $source | ".count( $ids )." in total | |\n";
		}
	}
}

file_put_contents( $outFile, $md );
echo "Report written to $outFile\n";
