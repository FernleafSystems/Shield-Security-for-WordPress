<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\{
	RetrieveCount,
	ScanResultsQueryBuilder,
	ScanResultsScopeResolver,
	WpContentFindings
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
 *   ignored_count:int
 * }
 * @phpstan-type ActionsQueueScopeCounts array{
 *   scope:array{type:string,file:string},
 *   active_count:int,
 *   predicted_clean_count:int,
 *   ignored_count:int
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
	 * @return ScanResultsDisplayNotice
	 */
	public function buildNoticeForActionScope( string $type, string $file, ?array $currentOptions ) :array {
		$query = ScanResultsQueryBuilder::forActionScope( $type, $file, $this->scopeResolver );
		return $this->buildDisplayNotice(
			$this->displayOptions->normalize( $currentOptions ),
			$this->buildCounterForScope( $query )->countForResultsDisplay( $this->displayOptions->ignoredOnly() )
		);
	}

	/**
	 * @phpstan-return ActionsQueueScopeCounts
	 * @throws \InvalidArgumentException
	 */
	public function buildCountsForActionScope( string $type, string $file ) :array {
		return $this->countsForQuery( ScanResultsQueryBuilder::forActionScope( $type, $file, $this->scopeResolver ) );
	}

	/**
	 * @phpstan-param ScanResultsQuery $query
	 * @return ActionsQueueScopeCounts
	 */
	private function countsForQuery( array $query ) :array {
		$counter = $this->buildCounterForScope( $query );

		$active = $query[ 'scope' ][ 'type' ] === WpContentFindings::SCOPE_TYPE
			? self::con()->comps->scans->getScanResultsCount()->countWpContentFiles()
			: $counter->countForResultsDisplay( $this->displayOptions->activeOnly() );
		return [
			'scope'                 => $query[ 'scope' ],
			'active_count'          => $active,
			'ignored_count'         => $counter->countForResultsDisplay( $this->displayOptions->ignoredOnly() ),
			'predicted_clean_count' => $query[ 'malware_only' ]
				? \max( 0, $counter->countForResultsDisplay( [ 'include_predicted_clean' => true ] ) - $active ) : 0,
		];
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
			'text'          => '',
			'ignored_count' => 0,
		];
	}

	/**
	 * @phpstan-param DisplayOptions $options
	 * @return ScanResultsDisplayNotice
	 */
	private function buildDisplayNotice( array $options, int $ignoredCount ) :array {
		if ( $ignoredCount < 1 ) {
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
			'text'          => \sprintf( $text, \number_format_i18n( $ignoredCount ) ),
			'ignored_count' => $ignoredCount,
		];
	}
}
