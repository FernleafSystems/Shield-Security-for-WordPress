<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\Scans;

use FernleafSystems\Utilities\Data\Adapter\DynPropertiesClass;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ScanResultsDisplayOptions;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Malware\Ops\Record as MalwareRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Malware\Ops\StorageFailure;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\{
	RetrieveCount,
	RetrieveItems
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\MalwareAssessmentPresenter;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\ResultItem;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Decorate\FormatBytes;
use FernleafSystems\Wordpress\Services\Utilities\File\Paths;

/**
 * @property int                      $limit
 * @property int                      $offset
 * @property string[]                 $wheres
 * @property string                   $order_by
 * @property string                   $order_dir
 * @property string                   $search_text
 * @property array                    $custom_record_retriever_wheres
 * @phpstan-import-type DisplayOptions from ScanResultsDisplayOptions
 */
class LoadFileScanResultsTableData extends DynPropertiesClass {
	use PluginControllerConsumer;

	public bool $malwareOnly = false;
	public bool $wpContentOnly = false;

	/** @var DisplayOptions|null */
	public ?array $results_display_options = null;

	private bool $scanResultsChanged = false;

	public function __get( string $key ) {
		$value = parent::__get( $key );
		switch ( $key ) {
			case 'custom_record_retriever_wheres':
				$value = \is_array( $value ) ? $value : [];
				break;
			default:
				break;
		}
		return $value;
	}

	public function run(): array {
		$this->scanResultsChanged = false;
		$resultsDisplayOptions = $this->results_display_options;
		$results = $this->getRecordRetriever()->retrieveForResultsTables( $resultsDisplayOptions );

		$changed = false;
		$AFS = self::con()->comps->scans->AFS();
		foreach ( $results->getAllItems() as $item ) {
			$changed = $AFS->cleanStaleResultItem( $item ) || $changed;
		}
		if ( $changed ) {
			$this->scanResultsChanged = true;
			$results = $this->getRecordRetriever()->retrieveForResultsTables( $resultsDisplayOptions );
		}

		try {
			$files = \array_map( fn( ResultItem $item ) => $this->getDataFromItem( $item ), $results->getAllItems() );
		}
		catch ( \Exception $e ) {
			$files = [];
		}
		return $files;
	}

	public function hasScanResultsChanged(): bool {
		return $this->scanResultsChanged;
	}

	protected function getDataFromItem( ResultItem $item ): array {
		$isIgnored = $item->VO->ignored_at > 0;
		$actions = $this->getActions( $item );
		$rawData = $item->getRawData();
		unset( $rawData[ 'path_full' ], $rawData[ 'path_fragment' ], $rawData[ 'file_path' ] );
		$data = \array_merge( $rawData, [
			'rid'              => $item->VO->resultitem_id,
			'file'             => $item->path_fragment,
			'created_at'       => $item->VO->created_at,
			'detected_since'   => Services::Request()
			                              ->carbon( true )
			                              ->setTimestamp( $item->VO->created_at )
			                              ->diffForHumans(),
			'file_as_href'     => $this->getColumnContent_FileAction( $item ),
			'file_type'        => $this->column_fileTypeLabel( $item ),
			'status_file_size' => $this->column_fileSize( $item ),
			'status_file_type' => $this->column_fileType( $item ),
			'status'           => $this->getColumnContent_FileStatus( $item ),
			'actions'          => $this->getActionsMarkup( $actions ),
			'action_ids'       => \array_column( $actions, 'key' ),
			'is_ignored'       => $isIgnored,
			'ignored_label'    => $isIgnored ? __( 'Ignored', 'wp-simple-firewall' ) : '',
			'DT_RowClass'      => $isIgnored ? 'scan-result-row scan-result-row--ignored' : 'scan-result-row',
			'DT_RowAttr'       => [
				'data-scan-result-ignored' => $isIgnored ? '1' : '0',
			],
		] );

		if ( $item->is_mal ) {
			$malRecord = $item->getMalwareRecord();
			try {
				$data[ 'mal_sig' ] = $malRecord === null ? ''
					: sprintf( '<code style="white-space: nowrap">%s</code>', esc_html( $malRecord->sig ) );
			}
			catch ( StorageFailure $e ) {
				ErrorLog::write( 'Shield malware signature: '.$e->getMessage() );
				$data[ 'mal_sig' ] = esc_html__( 'Unavailable', 'wp-simple-firewall' );
			}
			$data[ 'mal_details' ] = $this->getColumnContent_MalwareDetailsForRecord( $item, $malRecord, $data[ 'mal_sig' ] );
		}

		return $data;
	}

	public function countAll(): int {
		return $this->results_display_options !== null
			? $this->getRecordCounter()->countForResultsDisplay( $this->results_display_options )
			: $this->getRecordCounter()->count( RetrieveCount::CONTEXT_RESULTS_DISPLAY );
	}

	protected function getRecordCounter(): RetrieveCount {
		$retriever = $this->getRecordRetriever();
		$counter = new RetrieveCount();
		$counter->malwareOnly = $this->malwareOnly;
		$counter->wpContentOnly = $this->wpContentOnly;
		return $counter->setScanController( $retriever->getScanController() )
			->addWheres( $retriever->getWheres() );
	}

	protected function getRecordRetriever(): RetrieveItems {
		$retriever = ( new RetrieveItems() )->setScanController( self::con()->comps->scans->AFS() );
		$retriever->malwareOnly = $this->malwareOnly;
		$retriever->wpContentOnly = $this->wpContentOnly;
		$retriever->limit = $this->limit;
		$retriever->offset = $this->offset;

		if ( !empty( $this->order_by ) ) {
			switch ( $this->order_by ) {
				case 'created_at':
					$by = '`ri`.`created_at`';
					break;
				case 'file':
					$by = '`ri`.`item_id`';
					break;
				default:
					$by = null;
					break;
			}

			$retriever->order_by = $by;
			if ( !empty( $by ) && \in_array( \strtoupper( (string)$this->order_dir ), [ 'ASC', 'DESC' ] ) ) {
				$retriever->order_dir = $this->order_dir;
			}
		}

		if ( !empty( $this->search_text ) ) {
			$retriever->addWheres( [
				sprintf( "`ri`.`item_id` LIKE '%%%s%%'", $this->search_text )
			] );
		}

		if ( \count( $this->custom_record_retriever_wheres ) > 0 ) {
			$retriever->addWheres( $this->custom_record_retriever_wheres );
		}

		return $retriever;
	}

	/**
	 * @return list<array{key:string,class:string,rid:int,label:string,icon_class:string}>
	 */
	protected function getActions( ResultItem $item ): array {
		$con = self::con();
		$actions = [];

		$fileFragment = $item->path_fragment;
		if ( !empty( $fileFragment ) ) {
			$actions[] = $this->buildAction(
				'view',
				'view-file',
				$item->VO->resultitem_id,
				__( 'View File Details', 'wp-simple-firewall' ),
				$con->svgs->iconClass( 'zoom-in.svg' )
			);
		}

		if ( !$item->VO->isDeleted() && ( $item->is_unrecognised || $item->is_mal ) ) {
			$actions[] = $this->buildAction(
				'delete',
				'delete',
				$item->VO->resultitem_id,
				__( 'Delete', 'wp-simple-firewall' ),
				$con->svgs->iconClass( 'x-square.svg' )
			);
		}

		try {
			if ( !$item->VO->isRepaired() && ( $item->is_checksumfail || $item->is_missing || $item->is_mal ) ) {
				$actionHandler = self::con()
					->comps
					->scans
					->getScanCon( $item->VO->scan )
					->getItemActionHandler()
					->setScanItem( $item );
				if ( $actionHandler->getRepairHandler()->canRepairItem() ) {
					$actions[] = $this->buildAction(
						'repair',
						'repair',
						$item->VO->resultitem_id,
						__( 'Repair', 'wp-simple-firewall' ),
						$con->svgs->iconClass( 'tools.svg' )
					);
				}
			}
		}
		catch ( \Exception $e ) {
		}

		if ( $item->VO->ignored_at === 0 ) {
			$actions[] = $this->buildAction(
				'ignore',
				'ignore',
				$item->VO->resultitem_id,
				__( 'Ignore', 'wp-simple-firewall' ),
				$con->svgs->iconClass( 'eye-slash-fill.svg' )
			);
		}
		else {
			$actions[] = $this->buildAction(
				'unignore',
				'unignore',
				$item->VO->resultitem_id,
				__( 'Unignore', 'wp-simple-firewall' ),
				$con->svgs->iconClass( 'eye-fill.svg' )
			);
		}

		return $actions;
	}

	/**
	 * @param list<array{key:string,class:string,rid:int,label:string,icon_class:string}> $actions
	 */
	protected function getActionsMarkup( array $actions ): string {
		return empty( $actions )
			? ''
			: sprintf(
				'<div class="scan-results-row-actions">%s</div>',
				\implode( '', \array_map( fn( array $action ): string => $this->buildActionButton( $action ), $actions ) )
			);
	}

	protected function column_fileSize( ResultItem $item ): string {
		$FS = Services::WpFs();
		return $FS->isAccessibleFile( $item->path_full ) ? FormatBytes::Format( $FS->getFileSize( $item->path_full ) ) : '-';
	}

	protected function column_fileType( ResultItem $item ): string {
		$extension = $this->fileExtensionForDisplay( $item );
		$extensionAttr = esc_attr( $extension );
		$extensionHtml = $this->column_fileTypeLabel( $item );
		if ( \strpos( $extension, 'PHP' ) !== false ) {
			$type = sprintf( '<img src="%s" width="36px" alt="%s" title="%s" />',
				self::con()->urls->forImage( 'icons/icon-php-elephant.png' ), $extensionAttr, $extensionAttr );
		}
		elseif ( $extension === 'JS' ) {
			$type = sprintf( '<img src="%s" height="24px" alt="%s" title="%s" />',
				self::con()->urls->forImage( 'icons/icon-javascript.png' ), $extensionAttr, $extensionAttr );
		}
		elseif ( $extension === 'CSS' ) {
			$type = sprintf( '<img src="%s" height="24px" alt="%s" title="%s" />',
				self::con()->urls->forImage( 'icons/icon-css.png' ), $extensionAttr, $extensionAttr );
		}
		elseif ( $extension === 'ICO' ) {
			$type = sprintf( '<img src="%s" width="24px" alt="%s" title="%s" />',
				self::con()->urls->forImage( 'icons/icon-ico.png' ), $extensionAttr, $extensionAttr );
		}
		elseif ( $extension === 'SVG' ) {
			$type = sprintf( '<i class="%s" title="%s" aria-label="%s"></i>',
				self::con()->svgs->iconClass( 'filetype-svg' ), $extensionAttr, $extensionAttr );
		}
		elseif ( $extension === 'JSON' ) {
			$type = sprintf( '<img src="%s" width="24px" alt="%s" title="%s" />',
				self::con()->urls->forImage( 'icons/icon-json.png' ), $extensionAttr, $extensionAttr );
		}
		else {
			$type = $extensionHtml;
		}
		return $type;
	}

	protected function fileExtensionForDisplay( ResultItem $item ) :string {
		return \strtoupper( Paths::Ext( $item->path_full ) );
	}

	protected function column_fileTypeLabel( ResultItem $item ) :string {
		return esc_html( $this->fileExtensionForDisplay( $item ) );
	}

	protected function getColumnContent_MalwareDetailsForRecord( ResultItem $item, ?MalwareRecord $record, string $sig ): string {
		$assessment = ( new MalwareAssessmentPresenter() )->present( $record, self::con()->caps->canScanMalwareMalai() );
		$meta = [];
		if ( $sig !== '' ) {
			$meta[] = sprintf( '%s: %s', esc_html__( 'Pattern Detected', 'wp-simple-firewall' ), $sig );
		}
		if ( Services::WpFs()->isAccessibleFile( $item->path_full ) ) {
			$meta[] = esc_html( sprintf( '%s: %s', __( 'Modified', 'wp-simple-firewall' ),
				Services::Request()->carbon()->setTimestamp( Services::WpFs()->getModifiedTime( $item->path_full ) )->diffForHumans()
			) );
		}
		return sprintf(
			'<button type="button" class="action view-file shield-button-link scan-results-malware-assessment" data-rid="%d" data-scan-result-action="view" aria-label="%s"><span class="badge text-bg-%s"><i class="bi %s" aria-hidden="true"></i> %s</span><span class="scan-results-malware-assessment__summary">%s</span>%s<span class="scan-results-malware-assessment__details text-primary text-decoration-underline">%s</span></button>',
			$item->VO->resultitem_id,
			/* translators: %1$s: file path, %2$s: scan result assessment label */
			esc_attr( sprintf( __( 'View details: %1$s — %2$s', 'wp-simple-firewall' ), $item->path_fragment, $assessment[ 'label' ] ) ),
			esc_attr( $assessment[ 'tone' ] ),
			esc_attr( $assessment[ 'icon' ] ),
			esc_html( $assessment[ 'label' ] ),
			esc_html( $assessment[ 'summary' ] ),
			\implode( '', \array_map( static fn( string $line ) :string => '<span class="scan-results-malware-assessment__meta">'.$line.'</span>', $meta ) ),
			esc_html__( 'View details', 'wp-simple-firewall' )
		);
	}

	protected function getColumnContent_FileStatus( ResultItem $item ): string {
		$FS = Services::WpFs();
		$carbon = Services::Request()->carbon( true );

		$content = \implode( ' / ', \array_map( function ( string $status ) {
			return \sprintf( '<span class="badge text-bg-secondary">%s</span>', esc_html( $status ) );
		}, $item->getStatusForHuman() ) );

		$meta = [];
		if ( $FS->isAccessibleFile( $item->path_full ) ) {
			$meta[] = \sprintf( '%s: %s', __( 'Modified', 'wp-simple-firewall' ),
				$carbon->setTimestamp( $FS->getModifiedTime( $item->path_full ) )->diffForHumans()
			);
			if ( $this->isOldWpCoreFile( $item ) ) {
				$meta[] = __( 'Obsolete WP core file', 'wp-simple-firewall' );
			}
		}
		elseif ( $item->VO->isDeleted() ) {
			$meta[] = \sprintf( '%s: %s', __( 'Deleted', 'wp-simple-firewall' ),
				$carbon->setTimestamp( $item->VO->resolved_at )->diffForHumans()
			);
		}

		if ( $item->VO->isRepaired() ) {
			$meta[] = \sprintf( '%s: %s', __( 'Repaired', 'wp-simple-firewall' ),
				$carbon->setTimestamp( $item->VO->resolved_at )->diffForHumans()
			);
		}

		if ( $item->VO->ignored_at > 0 ) {
			$meta[] = \sprintf( '%s: %s', __( 'Ignored', 'wp-simple-firewall' ),
				Services::Request()->carbon( true )
				        ->setTimestamp( $item->VO->ignored_at )
				        ->diffForHumans()
			);
		}

		if ( !empty( $meta ) ) {
			$content .= sprintf( '<ul style="list-style: square inside"><li>%s</li></ul>', \implode( '</li><li>', \array_map( 'esc_html', $meta ) ) );
		}

		return $content;
	}

	private function isOldWpCoreFile( ResultItem $item ): bool {
		$coreFile = path_join( ABSPATH, 'wp-admin/includes/update-core.php' );
		if ( Services::WpFs()->isAccessibleFile( $coreFile ) ) {
			include_once $coreFile;
		}
		global $_old_files;
		return \is_array( $_old_files ) && \in_array( $item->path_fragment, $_old_files, true );
	}

	protected function getColumnContent_FileAction( ResultItem $item ): string {
		return sprintf(
			'<div class="scan-results-file-cell" data-scan-result-file-cell="1"><button type="button" title="%s" aria-label="%s" class="action view-file shield-button-link text-primary text-decoration-underline" data-rid="%d" data-scan-result-action="view">%s</button>%s</div>',
			esc_attr__( 'View File Contents', 'wp-simple-firewall' ),
			/* translators: %s: file path */
			esc_attr( sprintf( __( 'View File Contents: %s', 'wp-simple-firewall' ), $item->path_fragment ) ),
			$item->VO->resultitem_id,
			esc_html( $item->path_fragment ),
			$item->VO->ignored_at > 0
				? sprintf(
				' <span class="badge text-bg-secondary scan-results-ignored-badge" data-scan-result-ignored-badge="1">%s</span>',
				esc_html__( 'Ignored', 'wp-simple-firewall' )
			)
				: ''
		);
	}

	/**
	 * @return array{key:string,class:string,rid:int,label:string,icon_class:string}
	 */
	private function buildAction(
		string $actionKey,
		string $actionClass,
		int $scanResultId,
		string $label,
		string $iconClass
	): array {
		return [
			'key'        => $actionKey,
			'class'      => $actionClass,
			'rid'        => $scanResultId,
			'label'      => $label,
			'icon_class' => $iconClass,
		];
	}

	/**
	 * @param array{key:string,class:string,rid:int,label:string,icon_class:string} $action
	 */
	private function buildActionButton(
		array $action
	): string {
		return sprintf(
			'<button type="button" class="btn btn-sm btn-light action actions-landing__table-icon-action scan-results-row-action scan-results-row-action--%1$s %2$s" title="%3$s" aria-label="%3$s" data-bs-toggle="tooltip" data-bs-title="%3$s" data-rid="%4$s" data-scan-result-action="%1$s"><i class="%5$s" aria-hidden="true"></i><span class="visually-hidden">%3$s</span></button>',
			esc_attr( $action[ 'key' ] ),
			esc_attr( $action[ 'class' ] ),
			esc_attr( $action[ 'label' ] ),
			$action[ 'rid' ],
			esc_attr( $action[ 'icon_class' ] )
		);
	}
}
