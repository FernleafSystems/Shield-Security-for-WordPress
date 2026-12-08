<?php declare( strict_types=1 );

/**
 * Runs Shield's firewall patterns over the evaluation corpus, mirroring production matching:
 * FirewallPatternFoundInRequest and RequestTriggersFirewall.
 *
 * Usage:
 *   php tools/firewall-eval/run-shield.php --name=shield-default [options]
 *
 * Options:
 *   --corpus=FILE          Corpus JSONL (default tmp/firewall-eval/corpus.jsonl)
 *   --defs=FILE            Patterns source (default plugin-spec/37_defs.json)
 *   --groups=a,b           Pattern groups to enable (default: Shield's defaults)
 *   --drop=REGEX           Leave out one pattern, by its exact text (repeatable)
 *   --leaves               Also check values nested in arrays (production checks top-level strings only)
 *   --no-exclusions        Ignore whitelisted paths and excluded parameters
 *   --name=NAME            Engine name, used for the output file
 */

$root = dirname( __DIR__, 2 );
$opts = getopt( '', [ 'corpus:', 'defs:', 'groups:', 'drop:', 'leaves', 'no-exclusions', 'name:' ] );

$corpusFile = $opts[ 'corpus' ] ?? $root.'/tmp/firewall-eval/corpus.jsonl';
$defsFile = $opts[ 'defs' ] ?? $root.'/plugin-spec/37_defs.json';
$groups = isset( $opts[ 'groups' ] ) ? explode( ',', $opts[ 'groups' ] ) : [ 'dir_traversal', 'sql_queries', 'field_truncation' ];
$drop = (array)( $opts[ 'drop' ] ?? [] );
$checkLeaves = isset( $opts[ 'leaves' ] );
$useExclusions = !isset( $opts[ 'no-exclusions' ] );
$name = $opts[ 'name' ] ?? 'shield';

$defs = json_decode( (string)file_get_contents( $defsFile ), true, 512, JSON_THROW_ON_ERROR );

$patterns = [];
foreach ( $groups as $group ) {
	if ( !isset( $defs[ 'firewall_patterns' ][ $group ] ) ) {
		fwrite( STDERR, "Unknown pattern group: $group\n" );
		exit( 1 );
	}
	foreach ( $defs[ 'firewall_patterns' ][ $group ] as $pattern ) {
		if ( !in_array( $pattern, $drop, true ) ) {
			$patterns[ $pattern ] = $group;
		}
	}
}

$whitelistedPaths = $defs[ 'whitelisted_paths' ];
$paramExclusions = $defs[ 'default_whitelist' ];

/** IsRequestWhitelistedForFirewall: MatchRequestPath with contains_i. */
$isPathWhitelisted = function ( string $path ) use ( $whitelistedPaths ) :bool {
	foreach ( $whitelistedPaths as $wlPath ) {
		if ( stripos( $path, $wlPath ) !== false ) {
			return true;
		}
	}
	return false;
};

/** FirewallPatternFoundInRequest::isParameterExcluded() */
$isParamExcluded = function ( string $path, string $param ) use ( $paramExclusions ) :bool {
	foreach ( $paramExclusions as $exPath => $exParams ) {
		if ( $exPath === '*' || str_contains( $path, $exPath ) ) {
			foreach ( $exParams as $regex ) {
				if ( preg_match( $regex, $param ) ) {
					return true;
				}
			}
		}
	}
	return false;
};

/** Every value in a parsed parameter array, with a PHP-style name such as a[b][]. */
$leaves = function ( array $params, string $prefix = '' ) use ( &$leaves ) :array {
	$out = [];
	foreach ( $params as $k => $v ) {
		$key = $prefix === '' ? (string)$k : $prefix.'['.$k.']';
		if ( is_array( $v ) ) {
			$out = array_merge( $out, $leaves( $v, $key ) );
		}
		else {
			$out[] = [ $key, (string)$v ];
		}
	}
	return $out;
};

$outDir = $root.'/tmp/firewall-eval/results';
@mkdir( $outDir, 0777, true );
$out = fopen( "$outDir/$name.jsonl", 'w' );

$fh = fopen( $corpusFile, 'r' );
$count = 0;
$blocked = 0;
$pcreErrors = 0;
while ( ( $line = fgets( $fh ) ) !== false ) {
	$sample = json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
	$count++;

	parse_str( $sample[ 'query' ], $query );
	$post = [];
	if ( $sample[ 'body' ] !== '' ) {
		parse_str( $sample[ 'body' ], $post );
	}
	// FirewallPatternFoundInRequest::getParamsToAssess()
	$params = array_merge( $query, $post );

	$result = [ 'id' => $sample[ 'id' ], 'blocked' => false ];

	if ( !( $useExclusions && $isPathWhitelisted( $sample[ 'path' ] ) ) && !empty( $params ) ) {
		$toAssess = [];
		foreach ( $leaves( $params ) as [ $key, $value ] ) {
			$topName = explode( '[', $key )[ 0 ];
			$isTopLevelString = $key === $topName;
			if ( $value === '' || ( !$checkLeaves && !$isTopLevelString ) ) {
				continue;
			}
			// Production tests the top-level parameter name against the exclusions.
			if ( $useExclusions && $isParamExcluded( $sample[ 'path' ], $topName ) ) {
				continue;
			}
			$toAssess[ $key ] = $value;
		}

		foreach ( $patterns as $pattern => $group ) {
			foreach ( $toAssess as $param => $value ) {
				$m = @preg_match( $pattern, $value );
				if ( $m === false ) {
					$pcreErrors++;
					continue;
				}
				if ( $m === 1 ) {
					$result = [
						'id'      => $sample[ 'id' ],
						'blocked' => true,
						'rules'   => [ $group.': '.$pattern ],
						'param'   => $param,
					];
					break 2;
				}
			}
		}
	}

	$blocked += $result[ 'blocked' ] ? 1 : 0;
	fwrite( $out, json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE )."\n" );
}

fclose( $out );
printf( "%s: %d requests, %d blocked, %d PCRE errors -> %s\n", $name, $count, $blocked, $pcreErrors, "$outDir/$name.jsonl" );
