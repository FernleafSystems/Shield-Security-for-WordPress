<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\RetrieveItems;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\MalwareFinding;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\ResultItem as FileResultItem;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Base\ResultItem;
use FernleafSystems\Wordpress\Services\Services;

/**
 * @phpstan-type ScanFindingsItem array{
 *   item_id:string,
 *   states:list<string>,
 *   is_ignored:bool,
 *   is_predicted_clean:bool,
 *   scope?:'core'|'plugin'|'theme'|'other',
 *   asset_slug?:string
 * }
 * @phpstan-type ScanFindingsResult array{
 *   total:int,
 *   items:list<ScanFindingsItem>
 * }
 * @phpstan-type ScanFindingsQuery array{
 *   generated_at:int,
 *   is_available:bool,
 *   message:string,
 *   filters:array{
 *     scan_slugs:list<string>,
 *     states:list<string>
 *   },
 *   results:array<string,ScanFindingsResult>
 * }
 */
class BuildScanFindings {

	use PluginControllerConsumer;

	public const SUPPORTED_STATES = [
		'is_checksumfail',
		'is_unrecognised',
		'is_mal',
		'is_missing',
		'is_abandoned',
		'is_vulnerable',
	];

	/**
	 * @param string[] $scanSlugs
	 * @param string[] $statesToInclude
	 * @return ScanFindingsQuery
	 */
	public function build( array $scanSlugs = [], array $statesToInclude = [] ) :array {
		$scanSlugs = $this->sanitizeScanSlugs( $scanSlugs );
		$statesToInclude = $this->sanitizeStatesToInclude( $statesToInclude );

		$query = [
			'generated_at' => Services::Request()->ts(),
			'is_available' => true,
			'message'      => '',
			'filters'      => [
				'scan_slugs' => $scanSlugs,
				'states'     => $statesToInclude,
			],
			'results'      => [],
		];

		foreach ( $scanSlugs as $scanSlug ) {
			$items = [];
			foreach ( $this->getScanItems( $scanSlug, $statesToInclude ) as $item ) {
				$states = $this->extractSupportedStates( $item );
				if ( empty( $statesToInclude ) || \array_intersect( $statesToInclude, $states ) ) {
					$items[] = $this->buildFinding( $item, $states );
				}
			}

			$query[ 'results' ][ $scanSlug ] = [
				'total' => \count( $items ),
				'items' => $items,
			];
		}

		\ksort( $query[ 'results' ] );
		return $query;
	}

	/**
	 * @return string[]
	 */
	protected function getScanSlugs() :array {
		return self::con()->comps->scans->getScanSlugs();
	}

	/**
	 * @return list<ResultItem>
	 */
	protected function getScanItems( string $scanSlug, array $statesToInclude = [] ) :array {
		$scanCon = self::con()->comps->scans->getScanCon( $scanSlug );
		if ( $scanCon === null ) {
			return [];
		}

		return ( new RetrieveItems() )
			->setScanController( $scanCon )
			->addWheres( [ "`ri`.`auto_filtered_at`=0" ] )
			->retrieveLatestForFindings( $statesToInclude )
			->getAllItems();
	}

	/**
	 * @param string[] $scanSlugs
	 * @return list<string>
	 */
	private function sanitizeScanSlugs( array $scanSlugs ) :array {
		$possible = $this->getScanSlugs();
		$requested = \array_values( \array_unique( \array_filter( \array_map(
			static fn( $slug ) :string => \trim( (string)$slug ),
			$scanSlugs
		), static fn( string $slug ) :bool => $slug !== '' ) ) );
		if ( empty( $requested ) ) {
			return \array_values( $possible );
		}

		$invalid = \array_values( \array_diff( $requested, $possible ) );
		if ( !empty( $invalid ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message listing fixed slugs: the REST route (Rest\v1\Process\ScanResults) sends it as an ApiException and the MCP ability as a WP_Error, both JSON text.
			throw new \InvalidArgumentException(
				\sprintf( 'Invalid scan slugs provided. Please only supply: %s', \implode( ', ', $possible ) )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return \array_values( \array_intersect( $possible, $requested ) );
	}

	/**
	 * @param string[] $statesToInclude
	 * @return list<string>
	 */
	private function sanitizeStatesToInclude( array $statesToInclude ) :array {
		$requested = \array_values( \array_unique( \array_filter( \array_map(
			static fn( $state ) :string => \trim( (string)$state ),
			$statesToInclude
		), static fn( string $state ) :bool => $state !== '' ) ) );
		if ( empty( $requested ) ) {
			return [];
		}

		$invalid = \array_values( \array_diff( $requested, self::SUPPORTED_STATES ) );
		if ( !empty( $invalid ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text message listing fixed states: the REST route (Rest\v1\Process\ScanResults) sends it as an ApiException and the MCP ability as a WP_Error, both JSON text.
			throw new \InvalidArgumentException(
				\sprintf( 'Invalid scan item states provided. Please only supply: %s', \implode( ', ', self::SUPPORTED_STATES ) )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return \array_values( \array_intersect( self::SUPPORTED_STATES, $requested ) );
	}

	/**
	 * @param list<string> $states
	 * @return ScanFindingsItem
	 */
	private function buildFinding( ResultItem $item, array $states ) :array {
		$finding = [
			'item_id'            => (string)( $item->VO->item_id ?? '' ),
			'states'             => $states,
			'is_ignored'         => (int)( $item->VO->ignored_at ?? 0 ) !== 0,
			'is_predicted_clean' => $item instanceof FileResultItem && MalwareFinding::isPredictedClean( $item ),
		];
		if ( $item instanceof FileResultItem ) {
			$scope = (string)( $item->VO->asset_type ?? '' );
			$finding[ 'scope' ] = \in_array( $scope, [ 'core', 'plugin', 'theme' ], true ) ? $scope : 'other';
			if ( \in_array( $scope, [ 'plugin', 'theme' ], true ) ) {
				$slug = \trim( (string)( $item->VO->asset_key ?? '' ) );
				if ( $slug !== '' ) {
					$finding[ 'asset_slug' ] = $slug;
				}
			}
		}
		return $finding;
	}

	/**
	 * @return list<string>
	 */
	private function extractSupportedStates( ResultItem $item ) :array {
		return \array_values( \array_filter(
			self::SUPPORTED_STATES,
			static fn( string $state ) :bool => !empty( $item->{$state} )
		) );
	}
}
