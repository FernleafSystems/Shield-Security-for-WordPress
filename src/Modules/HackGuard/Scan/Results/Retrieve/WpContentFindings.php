<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\MalwareFinding;

final class WpContentFindings {
	use PluginControllerConsumer;

	// A previous version of ScanResultsScopeResolver may still be loaded during an upgrade.
	public const SCOPE_TYPE = 'wpcontent';

	/** @return list<string> */
	private static function integrityFlags() :array {
		return \array_values( \array_diff( MalwareFinding::NON_MALWARE_FINDINGS, [ 'is_unidentified' ] ) );
	}

	/** @return list<string> */
	private static function otherFindings() :array {
		return \array_merge( self::integrityFlags(), [ 'is_in_plugin', 'is_in_theme' ] );
	}

	public static function isDiscovery( array $meta ) :bool {
		if ( empty( $meta[ 'is_in_wpcontent' ] ) || empty( $meta[ 'is_unidentified' ] ) ) {
			return false;
		}
		foreach ( self::otherFindings() as $flag ) {
			if ( !empty( $meta[ $flag ] ) ) {
				return false;
			}
		}
		return true;
	}

	public static function isReviewOnly( array $meta ) :bool {
		return empty( $meta[ 'is_mal' ] ) && self::isDiscovery( $meta );
	}

	/**
	 * A discovery can also carry a malware result. Neither belongs in WordPress integrity counts.
	 */
	public static function discovery() :string {
		return self::matches( self::matchingFileIds( self::otherFindings() ) );
	}

	/**
	 * Even a hidden Likely Clean match stays exclusively in the malware table.
	 */
	public static function reviewOnly() :string {
		return self::matches( self::reviewFileIds() );
	}

	/** @param non-empty-list<int>|null $itemIDs */
	public static function reviewFileIds( ?array $itemIDs = null ) :string {
		return self::matchingFileIds( \array_merge( self::otherFindings(), [ 'is_mal' ] ), $itemIDs );
	}

	/**
	 * Findings that remain visible when a prediction is hidden. An unidentified root file
	 * still needs attention. A WP Content discovery returns to review once is_mal clears.
	 */
	public static function independentFindingFileIds() :string {
		$integrity = \implode( "','", self::integrityFlags() );
		return self::groupedFileIds( "'$integrity','is_mal'" )."
			HAVING MAX(meta_key IN ('$integrity'))=1
				OR (MAX(meta_key='is_unidentified')=1 AND (MAX(meta_key='is_in_wpcontent')=0 OR MAX(meta_key='is_mal')=0))";
	}

	private static function matches( string $fileIds ) :string {
		// Keep the grouped IDs in a derived table even when the optimiser rewrites IN to EXISTS.
		return "(ri.id IN (SELECT discoveries.ri_ref FROM ($fileIds) AS discoveries))";
	}

	/** @param list<string> $excluded */
	private static function matchingFileIds( array $excluded, ?array $itemIDs = null ) :string {
		$keys = \implode( "','", $excluded );
		return self::groupedFileIds( "'$keys'", $itemIDs )."
			HAVING MAX(meta_key='is_in_wpcontent')=1 AND MAX(meta_key='is_unidentified')=1
				AND MAX(meta_key IN ('$keys'))=0";
	}

	/**
	 * Group once per file. Grouping on the numeric expression avoids walking the ri_ref
	 * index and fetching each meta value separately on large MySQL and MariaDB installations.
	 */
	private static function groupedFileIds( string $flagList, ?array $itemIDs = null ) :string {
		$table = self::con()->db_con->scan_result_item_meta->getTable();
		$selection = $itemIDs === null ? '' : ' AND ri_ref IN ('.\implode( ',', \array_map( '\intval', $itemIDs ) ).')';
		return "SELECT ri_ref+0 AS ri_ref FROM `$table`
			WHERE meta_key IN ('is_in_wpcontent','is_unidentified',$flagList) AND meta_value='1'$selection
			GROUP BY ri_ref+0";
	}
}
