<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\{
	ActionData,
	Actions\Render\Components,
	Actions\ScanResultsTableAction
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\ScanResultsScopeResolver;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\WpContentFindings;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\Scans\{
	ForMalware,
	ForPluginTheme,
	ForWordpress
};

/**
 * @phpstan-import-type ScanResultsDisplayNotice from ActionsQueueScanResultScopeStateBuilder
 * @phpstan-import-type OperatorChromeActionInput from OperatorChromeContract
 * @phpstan-type ScanResultsTableContract array{
 *   title:string,
 *   status:string,
 *   table_id?:string,
 *   datatables_init_attr?:string,
 *   table_action_attr?:string,
 *   results_display_options_attr:string,
 *   prediction_key:array{show:string,heading:string,predicted:string,confirmed:string,verified:string}|null,
 *   malware_refresh_attr:?string,
 *   asset_actions_attr:?string,
 *   render_item_analysis_attr?:string,
 *   full_log_href:string,
 *   full_log_text:string,
 *   full_log_button_class:string,
 *   display_notice:ScanResultsDisplayNotice,
 *   show_header:bool,
 *   is_flat:bool,
 *   is_empty:bool,
 *   empty_status:string,
 *   empty_text:string
 * }
 */
class ScanResultsTableContractBuilder {
	use PluginControllerConsumer;

	private ScanResultsScopeResolver $scopeResolver;
	private ScanResultsDisplayOptions $displayOptions;
	private ActionsQueueScanResultScopeStateBuilder $scopeStateBuilder;

	public function __construct(
		?ScanResultsScopeResolver $scopeResolver = null,
		?ScanResultsDisplayOptions $displayOptions = null,
		?ActionsQueueScanResultScopeStateBuilder $scopeStateBuilder = null
	) {
		$this->scopeResolver = $scopeResolver ?? new ScanResultsScopeResolver();
		$this->displayOptions = $displayOptions ?? new ScanResultsDisplayOptions();
		$this->scopeStateBuilder = $scopeStateBuilder ?? new ActionsQueueScanResultScopeStateBuilder(
			$this->scopeResolver,
			$this->displayOptions
		);
	}

	/**
	 * @phpstan-return ScanResultsTableContract
	 * @throws \InvalidArgumentException
	 */
	public function buildFileStatus(
		string $subjectType,
		string $subjectId,
		string $fullLogHref,
		array $scanResultsActionData = []
	) :array {
		$scope = $this->scopeResolver->canonicalActionDataForSubject( $subjectType, $subjectId );
		$tableActionData = $this->displayOptions->mergeIntoActionData( \array_merge( $scanResultsActionData, $scope ) );

		switch ( $scope[ 'type' ] ) {
			case ScanResultsScopeResolver::SCOPE_TYPE_WORDPRESS:
			case WpContentFindings::SCOPE_TYPE:
				$datatablesInit = ( new ForWordpress() )->buildRaw();
				break;
			case ScanResultsScopeResolver::SCOPE_TYPE_PLUGIN:
			case ScanResultsScopeResolver::SCOPE_TYPE_THEME:
				$datatablesInit = ( new ForPluginTheme() )->buildRaw();
				break;
			default:
				throw new \InvalidArgumentException( \sprintf( 'Unsupported scan result scope type "%s".', $scope[ 'type' ] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Programming-error guard on a type ScanResultsScopeResolver has already validated, not an ActionException: AJAX handlers log it and show a generic message, and the plugin never prints it.
		}

		return $this->buildTableContract(
			__( 'File Scan Status', 'wp-simple-firewall' ),
			'warning',
			'file-status-'.$scope[ 'type' ].'-'.$scope[ 'file' ],
			$datatablesInit,
			ActionData::Build( ScanResultsTableAction::class, true, $tableActionData ),
			$fullLogHref,
			__( 'Full Scan Results', 'wp-simple-firewall' ),
			$this->buildDisplayNotice( $scope, $tableActionData )
		);
	}

	/**
	 * @phpstan-return ScanResultsTableContract
	 * @throws \InvalidArgumentException
	 */
	public function buildFileStatusWithEmptyState(
		string $subjectType,
		string $subjectId,
		int $resultCount,
		string $emptyText,
		string $fullLogHref,
		string $emptyStatus = 'info',
		array $scanResultsActionData = []
	) :array {
		return $this->withEmptyState(
			$this->buildFileStatus( $subjectType, $subjectId, $fullLogHref, $scanResultsActionData ),
			$resultCount,
			$emptyText,
			$emptyStatus
		);
	}

	/**
	 * @phpstan-return ScanResultsTableContract
	 */
	public function buildMalware( string $fullLogHref, array $scanResultsActionData = [] ) :array {
		$con = self::con();
		$scope = $this->scopeResolver->normalizeActionScope(
			ScanResultsScopeResolver::SCOPE_TYPE_MALWARE,
			ScanResultsScopeResolver::SCOPE_TYPE_MALWARE
		);
		$tableActionData = $this->displayOptions->mergeIntoActionData( \array_merge( $scanResultsActionData, $scope ) );

		return $this->buildTableContract(
			__( 'Malware Results', 'wp-simple-firewall' ),
			'warning',
			ScanResultsScopeResolver::SCOPE_TYPE_MALWARE,
			( new ForMalware() )->buildRaw(),
			ActionData::Build( ScanResultsTableAction::class, true, $tableActionData ),
			$fullLogHref,
			__( 'Full Scan Results', 'wp-simple-firewall' ),
			$this->buildDisplayNotice( $scope, $tableActionData ),
			$con->caps->canScanMalwareMalai() && !$con->comps->scans->AFS()->isRestricted()
				? [
					'label'       => __( 'Refresh malware assessments', 'wp-simple-firewall' ),
					'description' => __( 'Recheck malware findings, including files predicted clean.', 'wp-simple-firewall' ),
				]
				: null
		);
	}

	/**
	 * @param array<string,mixed> $datatablesInit
	 * @param array<string,mixed> $tableAction
	 * @phpstan-param ScanResultsDisplayNotice $displayNotice
	 * @param array{label:string,description:string}|null $malwareRefresh
	 * @phpstan-return ScanResultsTableContract
	 */
	private function buildTableContract(
		string $title,
		string $status,
		string $tableKey,
		array $datatablesInit,
		array $tableAction,
		string $fullLogHref,
		string $fullLogText,
		array $displayNotice,
		?array $malwareRefresh = null
	) :array {
		return [
			'title'                     => $title,
			'status'                    => $status,
			'table_id'                  => 'ShieldScanResultsTable-'.\substr( \md5( $tableKey ), 0, 12 ),
			'datatables_init_attr'      => $this->encodeJsonAttr( $datatablesInit ),
			'table_action_attr'         => $this->encodeJsonAttr( $tableAction ),
			'results_display_options_attr' => $this->encodeJsonAttr( $tableAction[ 'results_display_options' ] ),
			'prediction_key'            => $tableKey === ScanResultsScopeResolver::SCOPE_TYPE_MALWARE ? [
				'show'      => $this->scopeStateBuilder->predictionToggleLabel( false ),
				'heading'   => __( 'Which files can I show here?', 'wp-simple-firewall' ),
				'predicted' => __( 'You can show files marked “Predicted clean”. Automated analysis suggests they are safe, but the prediction can change.', 'wp-simple-firewall' ),
				'confirmed' => __( '“Confirmed clean” means the malware service has cleared the file. These files stay out of malware results.', 'wp-simple-firewall' ),
				'verified'  => __( 'Shield skips malware scanning for files that match the official checksum of a WordPress, plugin or theme release.', 'wp-simple-firewall' ),
			] : null,
			'malware_refresh_attr'      => $malwareRefresh === null ? null : $this->encodeJsonAttr( $malwareRefresh ),
			'asset_actions_attr'        => null,
			'render_item_analysis_attr' => $this->encodeJsonAttr(
				ActionData::BuildAjaxRender( Components\Scans\ItemAnalysis\Container::class )
			),
			'full_log_href'             => $fullLogHref,
			'full_log_text'             => $fullLogText,
			'full_log_button_class'     => 'btn btn-primary btn-sm',
			'display_notice'            => $displayNotice,
			'show_header'               => false,
			'is_flat'                   => true,
			'is_empty'                  => false,
			'empty_status'              => 'info',
			'empty_text'                => '',
		];
	}

	/**
	 * What acts on the whole plugin or theme, such as reinstalling it, joins the table's actions column, each
	 * action in the operator chrome's normalized shape so the column reads every field as given.
	 * @phpstan-param ScanResultsTableContract $table
	 * @param list<OperatorChromeActionInput> $actions
	 * @phpstan-return ScanResultsTableContract
	 */
	public function withAssetActions( array $table, string $heading, array $actions ) :array {
		if ( !empty( $actions ) ) {
			$table[ 'asset_actions_attr' ] = $this->encodeJsonAttr( [
				'heading' => $heading,
				'actions' => \array_map( [ OperatorChromeContract::class, 'normalizeAction' ], $actions ),
			] );
		}
		return $table;
	}

	/**
	 * @phpstan-param ScanResultsTableContract $table
	 * @phpstan-return ScanResultsTableContract
	 */
	private function withEmptyState( array $table, int $count, string $emptyText, string $emptyStatus ) :array {
		if ( $count > 0 ) {
			return $table;
		}

		unset(
			$table[ 'table_id' ],
			$table[ 'datatables_init_attr' ],
			$table[ 'table_action_attr' ],
			$table[ 'render_item_analysis_attr' ]
		);
		$table[ 'is_empty' ] = true;
		$table[ 'empty_text' ] = $emptyText;
		$table[ 'empty_status' ] = $emptyStatus;

		return $table;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function encodeJsonAttr( array $data ) :string {
		return empty( $data ) ? '' : ( \is_string( $encoded = \json_encode( $data ) ) ? $encoded : '' );
	}

	/**
	 * @param array{type:string,file:string} $scope
	 * @param array<string,mixed>            $tableActionData
	 * @phpstan-return ScanResultsDisplayNotice
	 */
	private function buildDisplayNotice( array $scope, array $tableActionData ) :array {
		if ( (string)( $tableActionData[ 'scan_results_notice_context' ] ?? '' )
			 !== ActionsQueueScanResultScopeStateBuilder::NOTICE_CONTEXT_ACTIONS_QUEUE ) {
			return $this->scopeStateBuilder->hiddenDisplayNotice();
		}

		return $this->scopeStateBuilder->buildNoticeForActionScope(
			$scope[ 'type' ],
			$scope[ 'file' ],
			$tableActionData[ 'results_display_options' ]
		);
	}
}
