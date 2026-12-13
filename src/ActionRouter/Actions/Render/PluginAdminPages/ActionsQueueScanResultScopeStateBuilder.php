<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\{
	RetrieveCount,
	ScanResultsScopeResolver
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * @phpstan-import-type ScanResultsQuery from ScanResultsScopeResolver
 * @phpstan-import-type DisplayOptions from ScanResultsDisplayOptions
 * @phpstan-type ScanResultsDisplayNotice array{
 *   is_visible:bool,
 *   mode:'none'|'hidden_ignored'|'including_ignored'|'showing_ignored',
 *   status:string,
 *   text:string,
 *   predicted_clean_text:string,
 *   predicted_clean_toggle:string,
 *   ignored_count:int
 * }
 * @phpstan-type ActionsQueueScopeCounts array{
 *   scope:array{type:string,file:string},
 *   active_count:int,
 *   predicted_clean_count:int,
 *   ignored_count:int
 * }
 * @phpstan-type ActionsQueueScopeState array{
 *   scope:array{type:string,file:string},
 *   active_count:int,
 *   ignored_count:int,
 *   current_count:int,
 *   display_notice:ScanResultsDisplayNotice
 * }
 */
class ActionsQueueScanResultScopeStateBuilder {

	use PluginControllerConsumer;

	public const NOTICE_CONTEXT_ACTIONS_QUEUE = 'actions_queue';

	public const MODE_NONE = 'none';
	public const MODE_HIDDEN_IGNORED = 'hidden_ignored';
	public const MODE_INCLUDING_IGNORED = 'including_ignored';
	public const MODE_SHOWING_IGNORED = 'showing_ignored';

	private ScanResultsScopeResolver $scopeResolver;
	private ScanResultsDisplayOptions $displayOptions;

	public function __construct(
		?ScanResultsScopeResolver $scopeResolver = null,
		?ScanResultsDisplayOptions $displayOptions = null
	) {
		$this->scopeResolver = $scopeResolver ?? new ScanResultsScopeResolver();
		$this->displayOptions = $displayOptions ?? new ScanResultsDisplayOptions();
	}

	/**
	 * @phpstan-param ActionsQueueScopeCounts $counts
	 */
	public static function hasOnlyHiddenResults( array $counts ) :bool {
		return $counts[ 'active_count' ] === 0
			   && ( $counts[ 'ignored_count' ] > 0 || $counts[ 'predicted_clean_count' ] > 0 );
	}

	/**
	 * @param array<string,mixed>|null $currentOptions
	 * @phpstan-return ActionsQueueScopeState
	 * @throws \InvalidArgumentException
	 */
	public function buildForActionScope(
		string $type,
		string $file,
		?array $currentOptions = null,
		bool $displayNotice = false
	) :array {
		$options = $this->displayOptions->normalize( $currentOptions );
		$counts = $this->buildCountsForActionScope( $type, $file );
		$currentCount = $this->countForCurrentOptions( $counts, $options );
		$notice = $this->buildDisplayNotice( $options, $counts[ 'ignored_count' ], $displayNotice );
		if ( $displayNotice && !$options[ 'ignored_only' ] && $counts[ 'predicted_clean_count' ] > 0 ) {
			$showing = !empty( $options[ 'include_predicted_clean' ] );
			$notice[ 'predicted_clean_text' ] = $this->predictionSummary( $counts[ 'predicted_clean_count' ], $showing );
			$notice[ 'predicted_clean_toggle' ] = $this->predictionToggleLabel( $showing );
		}

		return [
			'scope'          => $counts[ 'scope' ],
			'active_count'   => $counts[ 'active_count' ],
			'ignored_count'  => $counts[ 'ignored_count' ],
			'current_count'  => $currentCount,
			'display_notice' => $notice,
		];
	}

	public function predictionToggleLabel( bool $showing ) :string {
		return $showing
			? __( 'Hide predicted clean results', 'wp-simple-firewall' )
			: __( 'Show predicted clean results', 'wp-simple-firewall' );
	}

	public function predictionSummary( int $count, bool $showing = false ) :string {
		return \sprintf(
			$showing
				/* translators: %s: number of malware findings predicted clean */
				? _n( 'Showing %s file predicted clean.', 'Showing %s files predicted clean.', $count, 'wp-simple-firewall' )
				/* translators: %s: number of malware findings predicted clean */
				: _n( '%s file hidden as predicted clean.', '%s files hidden as predicted clean.', $count, 'wp-simple-firewall' ),
			\number_format_i18n( $count )
		);
	}

	/**
	 * @phpstan-return ActionsQueueScopeCounts
	 * @throws \InvalidArgumentException
	 */
	public function buildCountsForActionScope( string $type, string $file ) :array {
		$query = $this->scopeResolver->queryForActionScope( $type, $file );
		$counter = $this->buildCounterForScope( $query );

		$counts = [
			'scope'         => $query[ 'scope' ],
			'active_count'  => $counter->countForResultsDisplay( $this->displayOptions->activeOnly() ),
			'ignored_count' => $counter->countForResultsDisplay( $this->displayOptions->ignoredOnly() ),
			'predicted_clean_count' => 0,
		];
		if ( $query[ 'malware_only' ] ) {
			$includingPredictions = $counter->countForResultsDisplay( [ 'include_predicted_clean' => true ] );
			$counts[ 'predicted_clean_count' ] = \max( 0, $includingPredictions - $counts[ 'active_count' ] );
		}
		return $counts;
	}

	/**
	 * @phpstan-param ActionsQueueScopeCounts $counts
	 * @phpstan-param DisplayOptions $options
	 */
	private function countForCurrentOptions( array $counts, array $options ) :int {
		if ( !$options[ 'include_repaired' ] && !$options[ 'include_deleted' ] ) {
			return ( $options[ 'ignored_only' ] ? 0 : $counts[ 'active_count' ] )
				   + ( $options[ 'include_ignored' ] ? $counts[ 'ignored_count' ] : 0 )
				   + ( !empty( $options[ 'include_predicted_clean' ] ) ? $counts[ 'predicted_clean_count' ] : 0 );
		}

		$scope = $counts[ 'scope' ];
		$query = $this->scopeResolver->queryForActionScope( $scope[ 'type' ], $scope[ 'file' ] );
		return $this->buildCounterForScope( $query )->countForResultsDisplay( $options );
	}

	/**
	 * @phpstan-param ScanResultsQuery $query
	 */
	protected function buildCounterForScope( array $query ) :RetrieveCount {
		$counter = new RetrieveCount();
		$counter->malwareOnly = $query[ 'malware_only' ];
		return $counter->setScanController( self::con()->comps->scans->AFS() )
			->addWheres( $query[ 'wheres' ] );
	}

	/**
	 * @return ScanResultsDisplayNotice
	 */
	public function hiddenDisplayNotice() :array {
		return [
			'is_visible'    => false,
			'mode'          => self::MODE_NONE,
			'status'        => 'info',
			'predicted_clean_text' => '',
			'predicted_clean_toggle' => '',
			'text'          => '',
			'ignored_count' => 0,
		];
	}

	/**
	 * @phpstan-param DisplayOptions $options
	 * @return ScanResultsDisplayNotice
	 */
	private function buildDisplayNotice( array $options, int $ignoredCount, bool $isEnabled ) :array {
		if ( !$isEnabled || $ignoredCount < 1 ) {
			return $this->hiddenDisplayNotice();
		}

		if ( $options[ 'ignored_only' ] ) {
			return $this->visibleDisplayNotice(
				self::MODE_SHOWING_IGNORED,
				/* translators: %s: number of ignored results */
				\_n(
					'Showing %s ignored result for this scope. Ignored results are hidden from active Actions Queue work.',
					'Showing %s ignored results for this scope. Ignored results are hidden from active Actions Queue work.',
					$ignoredCount,
					'wp-simple-firewall'
				),
				$ignoredCount
			);
		}

		if ( $options[ 'include_ignored' ] ) {
			return $this->visibleDisplayNotice(
				self::MODE_INCLUDING_IGNORED,
				/* translators: %s: number of ignored results */
				\_n(
					'This view includes %s ignored result.',
					'This view includes %s ignored results.',
					$ignoredCount,
					'wp-simple-firewall'
				),
				$ignoredCount
			);
		}

		return $this->visibleDisplayNotice(
			self::MODE_HIDDEN_IGNORED,
			/* translators: %s: number of ignored results */
			\_n(
				'There is %s ignored result hidden from this active work view. Use Display Results to show ignored results.',
				'There are %s ignored results hidden from this active work view. Use Display Results to show ignored results.',
				$ignoredCount,
				'wp-simple-firewall'
			),
			$ignoredCount
		);
	}

	/**
	 * @phpstan-param self::MODE_HIDDEN_IGNORED|self::MODE_INCLUDING_IGNORED|self::MODE_SHOWING_IGNORED $mode
	 * @return ScanResultsDisplayNotice
	 */
	private function visibleDisplayNotice( string $mode, string $text, int $ignoredCount ) :array {
		return [
			'is_visible'    => true,
			'mode'          => $mode,
			'status'        => 'info',
			'predicted_clean_text' => '',
			'predicted_clean_toggle' => '',
			'text'          => \sprintf( $text, \number_format_i18n( $ignoredCount ) ),
			'ignored_count' => $ignoredCount,
		];
	}
}
