<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\Investigation;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\Common\IpAddressSql;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\RetrieveBase;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\WpContentFindings;

class InvestigationSubjectWheres {

	public static function impossible() :array {
		return [ '1=0' ];
	}

	public static function forUserColumn( string $column, int $uid ) :array {
		return $uid > 0 ? [ \sprintf( '%s=%d', $column, $uid ) ] : self::impossible();
	}

	public static function forIpColumn( string $column, string $ip ) :array {
		$ip = \trim( $ip );
		return empty( $ip ) ? self::impossible() : [ IpAddressSql::equality( $column, $ip ) ];
	}

	public static function forAssetSlug( string $slug, string $metaTableAbbr = RetrieveBase::ABBR_RESULTITEMMETA ) :array {
		$slug = \trim( $slug );
		if ( empty( $slug ) ) {
			return self::impossible();
		}

		return [
			\sprintf( "%s.`meta_key`='ptg_slug'", $metaTableAbbr ),
			\sprintf( "%s.`meta_value`='%s'", $metaTableAbbr, esc_sql( $slug ) ),
		];
	}

	public static function forCoreResults( string $metaTableAbbr = RetrieveBase::ABBR_RESULTITEMMETA ) :array {
		return [
			'NOT '.WpContentFindings::discovery(),
			\sprintf( "%s.`meta_key`='is_in_core'", $metaTableAbbr ),
			\sprintf( "%s.`meta_value`=1", $metaTableAbbr ),
		];
	}

	public static function forMalwareResults( string $metaTableAbbr = RetrieveBase::ABBR_RESULTITEMMETA ) :array {
		return [
			\sprintf( "%s.`meta_key`='is_mal'", $metaTableAbbr ),
			\sprintf( "%s.`meta_value`=1", $metaTableAbbr ),
		];
	}

	public static function forActivitySubject( string $subjectType, string $subjectId, string $activityMetaTable ) :array {
		$subjectType = \strtolower( \trim( $subjectType ) );
		switch ( $subjectType ) {
			case 'plugin':
				$wheres = self::forPluginActivitySubject( $subjectId, $activityMetaTable );
				break;
			case 'theme':
				$wheres = self::forThemeActivitySubject( $subjectId, $activityMetaTable );
				break;
			case 'all_plugins':
				$wheres = self::forAllPluginsActivitySubject();
				break;
			case 'all_themes':
				$wheres = self::forAllThemesActivitySubject();
				break;
			case 'core':
				$wheres = self::forCoreActivitySubject();
				break;
			default:
				$wheres = self::impossible();
				break;
		}
		return $wheres;
	}

	public static function forPluginActivitySubject( string $subjectId, string $activityMetaTable ) :array {
		$subjectId = \trim( $subjectId );
		if ( empty( $subjectId ) || empty( $activityMetaTable ) ) {
			return self::impossible();
		}

		$metaWhere = \sprintf(
			'(%s OR %s)',
			self::activityMetaEquals( $activityMetaTable, 'plugin', $subjectId, 'meta_plugin' ),
			self::activityFileEditMetaMatches(
				$activityMetaTable,
				'plugin_file_edited',
				self::pluginFileEditFallbacks( $subjectId ),
				'meta_plugin_file'
			)
		);

		return [
			"`log`.`event_slug` LIKE 'plugin_%'",
			$metaWhere,
		];
	}

	public static function forThemeActivitySubject( string $subjectId, string $activityMetaTable ) :array {
		$subjectId = \trim( $subjectId );
		if ( empty( $subjectId ) || empty( $activityMetaTable ) ) {
			return self::impossible();
		}

		$metaWhere = \sprintf(
			'(%s OR %s)',
			self::activityMetaEquals( $activityMetaTable, 'theme', $subjectId, 'meta_theme' ),
			self::activityFileEditMetaMatches(
				$activityMetaTable,
				'theme_file_edited',
				self::themeFileEditFallbacks( $subjectId ),
				'meta_theme_file'
			)
		);

		return [
			"`log`.`event_slug` LIKE 'theme_%'",
			$metaWhere,
		];
	}

	public static function forAllPluginsActivitySubject() :array {
		return [
			"`log`.`event_slug` LIKE 'plugin_%'",
		];
	}

	public static function forAllThemesActivitySubject() :array {
		return [
			"`log`.`event_slug` LIKE 'theme_%'",
		];
	}

	public static function forCoreActivitySubject() :array {
		return [
			"(`log`.`event_slug` LIKE 'core_%' OR `log`.`event_slug`='permalinks_structure' OR `log`.`event_slug` LIKE 'wp_option_%')",
		];
	}

	private static function activityMetaEquals( string $activityMetaTable, string $metaKey, string $metaValue, string $abbr ) :string {
		return \sprintf(
			"`log`.`id` IN (SELECT `%s`.`log_ref` FROM `%s` as `%s` WHERE `%s`.`meta_key`='%s' AND `%s`.`meta_value`='%s')",
			$abbr,
			$activityMetaTable,
			$abbr,
			$abbr,
			esc_sql( $metaKey ),
			$abbr,
			esc_sql( $metaValue )
		);
	}

	/**
	 * @param array{exact:string[], prefix:string[]} $fallbacks
	 */
	private static function activityFileEditMetaMatches( string $activityMetaTable, string $eventSlug, array $fallbacks, string $abbr ) :string {
		$clauses = \array_values( \array_unique( \array_merge(
			\array_map(
				static fn( string $file ) :string => \sprintf( "`%s`.`meta_value`='%s'", $abbr, esc_sql( $file ) ),
				$fallbacks[ 'exact' ]
			),
			\array_map(
				static fn( string $prefix ) :string => \sprintf( "`%s`.`meta_value` LIKE '%s%%'", $abbr, esc_sql( self::escapeLikeToken( $prefix ) ) ),
				$fallbacks[ 'prefix' ]
			)
		) ) );

		if ( empty( $clauses ) ) {
			return '0=1';
		}

		return \sprintf(
			"(`log`.`event_slug`='%s' AND `log`.`id` IN (SELECT `%s`.`log_ref` FROM `%s` as `%s` WHERE `%s`.`meta_key`='file' AND (%s)))",
			esc_sql( $eventSlug ),
			$abbr,
			$activityMetaTable,
			$abbr,
			$abbr,
			\implode( ' OR ', $clauses )
		);
	}

	/**
	 * @return array{exact:string[], prefix:string[]}
	 */
	private static function pluginFileEditFallbacks( string $subjectId ) :array {
		$subjectId = self::normaliseAssetFilePath( $subjectId );
		if ( empty( $subjectId ) ) {
			return [ 'exact' => [], 'prefix' => [] ];
		}

		$prefixes = [];
		$dir = \trim( \dirname( $subjectId ), './\\' );
		if ( !empty( $dir ) && $dir !== '.' ) {
			$prefixes[] = $dir.'/';
		}

		return [
			'exact'  => [ $subjectId ],
			'prefix' => self::normaliseFilePrefixes( $prefixes ),
		];
	}

	/**
	 * @return array{exact:string[], prefix:string[]}
	 */
	private static function themeFileEditFallbacks( string $subjectId ) :array {
		$subjectId = self::normaliseAssetFilePath( $subjectId );
		if ( empty( $subjectId ) ) {
			return [ 'exact' => [], 'prefix' => [] ];
		}

		return [
			'exact'  => [ $subjectId ],
			'prefix' => self::normaliseFilePrefixes( [ $subjectId.'/' ] ),
		];
	}

	private static function normaliseAssetFilePath( string $path ) :string {
		return \trim( \str_replace( '\\', '/', $path ), '/' );
	}

	/**
	 * @param string[] $prefixes
	 * @return string[]
	 */
	private static function normaliseFilePrefixes( array $prefixes ) :array {
		return \array_values( \array_unique( \array_filter( \array_map(
			static fn( string $prefix ) :string => \rtrim( \trim( \str_replace( '\\', '/', $prefix ) ), '/' ).'/',
			$prefixes
		), static fn( string $prefix ) :bool => $prefix !== '/' ) ) );
	}

	private static function escapeLikeToken( string $token ) :string {
		return \function_exists( 'esc_like' )
			? esc_like( $token )
			: \addcslashes( $token, '_%\\' );
	}
}
