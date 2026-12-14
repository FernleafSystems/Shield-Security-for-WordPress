<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Investigation\InvestigationTableContract;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ResultItems\Ops\Handler as ResultItemsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\Investigation\InvestigationSubjectWheres;

/**
 * @phpstan-type ScanResultsQuery array{scope:array{type:string,file:string},malware_only:bool,wheres:list<string>}
 */
class ScanResultsScopeResolver {

	public const SCOPE_TYPE_WORDPRESS = 'wordpress';
	public const SCOPE_FILE_WORDPRESS = 'wordpress';
	public const SCOPE_TYPE_PLUGIN = InvestigationTableContract::SUBJECT_TYPE_PLUGIN;
	public const SCOPE_TYPE_THEME = InvestigationTableContract::SUBJECT_TYPE_THEME;
	public const SCOPE_TYPE_MALWARE = InvestigationTableContract::SUBJECT_TYPE_MALWARE;

	/**
	 * @return array{type:string,file:string}
	 * @throws \InvalidArgumentException
	 */
	public function canonicalActionDataForSubject( string $subjectType, string $subjectId ) :array {
		$subjectType = \strtolower( \trim( $subjectType ) );
		$subjectId = \trim( $subjectId );

		switch ( $subjectType ) {
			case InvestigationTableContract::SUBJECT_TYPE_CORE:
			case self::SCOPE_TYPE_WORDPRESS:
				return [
					'type' => self::SCOPE_TYPE_WORDPRESS,
					'file' => self::SCOPE_FILE_WORDPRESS,
				];
			case self::SCOPE_TYPE_MALWARE:
				return [
					'type' => self::SCOPE_TYPE_MALWARE,
					'file' => self::SCOPE_TYPE_MALWARE,
				];
			case self::SCOPE_TYPE_PLUGIN:
			case self::SCOPE_TYPE_THEME:
				if ( $subjectId === '' ) {
					throw new \InvalidArgumentException( 'No scan result asset scope was provided.' );
				}
				return [
					'type' => $subjectType,
					'file' => $subjectId,
				];
			default:
				throw new \InvalidArgumentException( \sprintf( 'Unsupported scan result scope type "%s".', $subjectType ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message: ScanResultsTableAction::exec() returns it as AJAX JSON text; render and table builders ignore or log it.
		}
	}

	/**
	 * @return array{type:string,file:string}
	 */
	public function normalizeActionScope( string $type, string $file ) :array {
		return $this->canonicalActionDataForSubject( $type, $file );
	}

	/**
	 * @deprecated 22.5.3 Use queryForActionScope(). Kept for callers loaded before an in-place update.
	 * @return list<string>
	 */
	public function wheresForActionScope(
		string $type,
		string $file,
		string $metaTableAbbr = RetrieveBase::ABBR_RESULTITEMMETA
	) :array {
		return $this->queryForActionScope( $type, $file, $metaTableAbbr )[ 'wheres' ];
	}

	/**
	 * Keep the prediction filter and the file selection tied to the same canonical scope.
	 * @phpstan-return ScanResultsQuery
	 */
	public function queryForActionScope(
		string $type,
		string $file,
		string $metaTableAbbr = RetrieveBase::ABBR_RESULTITEMMETA
	) :array {
		$scope = $this->normalizeActionScope( $type, $file );
		[ 'type' => $type, 'file' => $file ] = $scope;
		switch ( $type ) {
			case self::SCOPE_TYPE_PLUGIN:
			case self::SCOPE_TYPE_THEME:
				$wheres = \array_merge(
					[ "`ri`.`item_type`='".ResultItemsHandler::ITEM_TYPE_FILE."'" ],
					InvestigationSubjectWheres::forAssetSlug( $file, $metaTableAbbr )
				);
				break;
			case self::SCOPE_TYPE_MALWARE:
				$wheres = InvestigationSubjectWheres::forMalwareResults( $metaTableAbbr );
				break;
			case self::SCOPE_TYPE_WORDPRESS:
				$wheres = InvestigationSubjectWheres::forCoreResults( $metaTableAbbr );
				break;
			default:
				throw new \InvalidArgumentException( \sprintf( 'Unsupported scan result scope type "%s".', $type ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not reached: normalizeActionScope() has already rejected unknown types, through the throw above.
		}
		return [
			'scope'        => $scope,
			'malware_only' => $type === self::SCOPE_TYPE_MALWARE,
			'wheres'       => $wheres,
		];
	}
}
