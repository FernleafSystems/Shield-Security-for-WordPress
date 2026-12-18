<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\ResultItems\Ops\Handler as ResultItemsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\Investigation\InvestigationSubjectWheres;

/**
 * @phpstan-import-type ScanResultsQuery from ScanResultsScopeResolver
 */
final class ScanResultsQueryBuilder {

	/**
	 * Use only normalizeActionScope() on the resolver. An in-place upgrade can leave an older
	 * resolver in memory without queryForActionScope() or the file-only asset filter.
	 * @phpstan-return ScanResultsQuery
	 */
	public static function forActionScope(
		string $type,
		string $file,
		?ScanResultsScopeResolver $resolver = null,
		string $metaTableAbbr = RetrieveBase::ABBR_RESULTITEMMETA
	) :array {
		$scope = ( $resolver ?? new ScanResultsScopeResolver() )->normalizeActionScope( $type, $file );
		[ 'type' => $type, 'file' => $file ] = $scope;
		switch ( $type ) {
			case ScanResultsScopeResolver::SCOPE_TYPE_PLUGIN:
			case ScanResultsScopeResolver::SCOPE_TYPE_THEME:
				$wheres = \array_merge(
					[ "`ri`.`item_type`='".ResultItemsHandler::ITEM_TYPE_FILE."'" ],
					InvestigationSubjectWheres::forAssetSlug( $file, $metaTableAbbr )
				);
				break;
			case ScanResultsScopeResolver::SCOPE_TYPE_MALWARE:
				$wheres = InvestigationSubjectWheres::forMalwareResults( $metaTableAbbr );
				break;
			case WpContentFindings::SCOPE_TYPE:
				$wheres = [ WpContentFindings::reviewOnly() ];
				break;
			case ScanResultsScopeResolver::SCOPE_TYPE_WORDPRESS:
				$wheres = InvestigationSubjectWheres::forCoreResults( $metaTableAbbr );
				break;
			default:
				throw new \InvalidArgumentException( \sprintf( 'Unsupported scan result scope type "%s".', $type ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- normalizeActionScope() already rejects unknown types.
		}
		return [
			'scope'        => $scope,
			'malware_only' => $type === ScanResultsScopeResolver::SCOPE_TYPE_MALWARE,
			'wheres'       => $wheres,
		];
	}
}
