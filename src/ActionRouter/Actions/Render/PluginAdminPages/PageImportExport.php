<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginImportFromFileUpload;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\CommonDisplayStrings;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\ImportExport\ProfileOptionsForm;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\ImportExportController;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\NetworkInviteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Diagnostics\{
	ObservationPresenter,
	ObservationStore,
	SyncObservation
};
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\{
	SiteRepository,
	SyncSiteUrlValidator
};

/**
 * @phpstan-type SyncState 'unavailable'|'disabled'|'enabled'
 * @phpstan-type ImportExportTab array{
 *   key:'network_sync'|'file',
 *   label:string,
 *   icon_class:string,
 *   summary:string,
 *   panel_id:string,
 *   tab_id:string,
 *   is_active:bool,
 *   is_available:bool
 * }
 * @phpstan-type FileTransferContract array{
 *   section_id:string,
 *   export:array{title:string,summary:string,action_label:string,href:string,icon_class:string},
 *   import:array{
 *     title:string,
 *     summary:string,
 *     form_id:string,
 *     form_action:string,
 *     action_data:array<string,scalar|null>,
 *     file_input:array{id:string,name:string,accept:string,label:string},
 *     confirmation:array{id:string,name:string,value:string,label:string,help:string},
 *     submit:array{id:string,label:string,icon_class:string},
 *     icon_class:string
 *   }
 * }
 * @phpstan-type ChoiceOption array{
 *   id:string,
 *   value:string,
 *   label:string,
 *   summary:string,
 *   is_checked:bool,
 *   action_label?:string
 * }
 * @phpstan-type NetworkSyncConnectedMaster array{
 *   master_host:string,
 *   label:string,
 *   graphic_label:string,
 *   import_id:array{label:string,value:string}
 * }
 * @phpstan-type NetworkSyncConnectForm array{
 *   id:string,
 *   master_site_url_id:string,
 *   master_site_url_name:string,
 *   master_site_url_label:string,
 *   master_site_url_placeholder:string,
 *   master_site_url_value:string,
 *   import_mode_label:string,
 *   import_mode_options:list<ChoiceOption>,
 *   verification_label:string,
 *   verification_options:list<ChoiceOption>,
 *   secret_key_id:string,
 *   secret_key_name:string,
 *   secret_key_label:string,
 *   secret_key_placeholder:string,
 *   continue_label:string,
 *   back_label:string,
 *   submit_icon_class:string
 * }
 * @phpstan-type NetworkSyncConnect array{
 *   title:string,
 *   is_connected:true,
 *   connected:NetworkSyncConnectedMaster,
 *   disconnect:array{label:string,summary:string,confirm_message:string},
 *   sync_now:array{id:string,label:string,icon_class:string}
 * }|array{
 *   title:string,
 *   summary:string,
 *   is_connected:false,
 *   form:NetworkSyncConnectForm
 * }
 * @phpstan-type NetworkClientStatus array{success:bool,retrying:bool,time:string,label:string,help:string}
 * @phpstan-type NetworkSyncContract array{
 *   section_id:string,
 *   sync_state:SyncState,
 *   is_disabled:bool,
 *   is_enabled:bool,
 *   status:array{
 *     title:string,
 *     summary:string
 *   },
 *   active_task:string,
 *   toggle:array{id:string,label:string,is_checked:bool},
 *   disabled:array{title:string,summary:string},
 *   tasks:list<array{key:'connect'|'clients',title:string,summary:string,icon_class:string}>,
 *   connect:NetworkSyncConnect,
 *   client_status:NetworkClientStatus|null,
 *   clients:array{
 *     title:string,
 *     summary:string,
 *     add_label:string,
 *     empty_message:string,
 *     table_id:string,
 *     active_count:int,
 *     has_connected_sites:bool
 *   },
 *   profile:array{
 *     url:string,
 *     title:string,
 *     summary:string,
 *     back_url:string,
 *     back_label:string,
 *     copy_from_master:array{id:string,label:string,icon_class:string,confirm_message:string,confirm_label:string},
 *     form_html:string
 *   }
 * }
 * @phpstan-type NetworkInviteReviewContract array{
 *   invite:array{id:string,master_url:string,created_at:int,updated_at:int,review_url:string},
 *   strings:array<string,string>
 * }
 * @phpstan-type ImportExportRenderData array{
 *   flags:array{
 *     can_importexport:bool,
 *     can_importexport_file:bool,
 *     can_importexport_sync:bool,
 *     has_network_invite_review:bool,
 *     network_sync_state:SyncState
 *   },
 *   imgs:array{inner_page_title_icon:string},
 *   vars:array{
 *     import_export_tabs:list<ImportExportTab>,
 *     file_transfer:FileTransferContract,
 *     network_sync:NetworkSyncContract,
 *     network_consent:array<string,string>,
 *     upgrade_feature:array{title:string,icon_class:string,summary:string},
 *     network_invite_review:NetworkInviteReviewContract|null
 *   },
 *   strings:array{inner_page_title:string,inner_page_subtitle:string}
 * }
 */
class PageImportExport extends PageModeLandingBase {

	public const PROFILE_QUERY_KEY = 'sync_profile';
	public const SLUG = 'admin_plugin_page_importexport';
	public const TEMPLATE = '/wpadmin/plugin_pages/inner/import.twig';

	protected function getPageContextualHrefs_Help() :array {
		return [
			'title'      => sprintf( '%s: %s/%s', CommonDisplayStrings::get( 'help_label' ), __( 'Import', 'wp-simple-firewall' ), __( 'Export', 'wp-simple-firewall' ) ),
			'href'       => 'https://help.getshieldsecurity.com/article/129-how-to-create-shield-security-network-with-automatic-import-export-feature',
			'new_window' => true,
		];
	}

	/**
	 * @return ImportExportRenderData
	 */
	protected function getRenderData() :array {
		$con = self::con();
		$importExport = $con->comps->import_export;
		$importMasterURL = $importExport->getImportExportMasterImportUrl();
		$canImportExportFile = $con->caps->canImportExportFile();
		$canImportExportSync = $importExport->isSyncAvailable();
		$networkSyncState = $importExport->networkSyncState();
		$activeClientCount = ( new SiteRepository() )->countActiveRows();
		$networkInviteReview = $this->buildNetworkInviteReview();
		$activeTab = $canImportExportSync ? 'network_sync' : 'file';
		$fileTransfer = $this->buildFileTransfer();

		return \array_replace_recursive( parent::getRenderData(), [
			'flags'   => [
				'can_importexport'          => $canImportExportFile || $canImportExportSync,
				'can_importexport_file'     => $canImportExportFile,
				'can_importexport_sync'     => $canImportExportSync,
				'has_network_invite_review' => $networkInviteReview !== null,
				'network_sync_state'        => $networkSyncState,
			],
			'vars'    => [
				'import_export_tabs'    => $this->buildImportExportTabs( $activeTab, $canImportExportFile, $canImportExportSync, $fileTransfer[ 'import' ][ 'summary' ] ),
				'file_transfer'         => $fileTransfer,
				'network_sync'          => $this->buildNetworkSync( $networkSyncState, $importMasterURL, $activeClientCount ),
				'network_consent'       => [
					'summary'   => __( 'The master site’s sync profile determines which settings you receive. If it includes IP bypass rules, restoring a settings backup won’t remove them.', 'wp-simple-firewall' ),
					'trust'     => __( 'I trust this master site to change my Shield settings.', 'wp-simple-firewall' ),
					'overwrite' => __( 'I understand that imported settings will overwrite my current settings.', 'wp-simple-firewall' ),
					'backup'    => __( 'Download my current settings as a backup', 'wp-simple-firewall' ),
					'href'      => $canImportExportFile ? $fileTransfer[ 'export' ][ 'href' ] : '',
					'error'     => __( 'Shield could not confirm the result. Reload this page before trying again.', 'wp-simple-firewall' ),
				],
				'network_invite_review' => $networkInviteReview,
				'upgrade_feature'       => [
					'title'      => $this->getLandingTitle(),
					'icon_class' => 'bi bi-'.$this->getLandingIcon(),
					'summary'    => $this->getLandingSubtitle(),
				],
			],
		] );
	}

	protected function getLandingTitle() :string {
		return __( 'Import/Export', 'wp-simple-firewall' );
	}

	protected function getLandingSubtitle() :string {
		return __( 'Import, export, and network sync settings between Shield sites.', 'wp-simple-firewall' );
	}

	protected function getLandingIcon() :string {
		return 'arrow-down-up';
	}

	protected function getLandingMode() :string {
		return PluginNavs::MODE_CONFIGURE;
	}

	protected function hasOperatorModeParent() :bool {
		return true;
	}

	/** @return array<string,string> */
	public static function tabLabels() :array {
		return [
			'network_sync' => __( 'Network Sync', 'wp-simple-firewall' ),
			'file'         => __( 'Import/Export File', 'wp-simple-firewall' ),
		];
	}

	public static function tabId( string $key ) :string {
		return 'ImportExportTab-'.\str_replace( '_', '-', $key );
	}

	/**
	 * @return list<ImportExportTab>
	 */
	private function buildImportExportTabs( string $activeTab, bool $canImportExportFile, bool $canImportExportSync, string $fileSummary ) :array {
		$labels = self::tabLabels();
		return [
			$this->buildTab( 'network_sync', $labels[ 'network_sync' ], 'bi bi-diagram-3', __( 'Synchronize settings between Shield sites.', 'wp-simple-firewall' ), $activeTab === 'network_sync', $canImportExportSync ),
			$this->buildTab( 'file', $labels[ 'file' ], 'bi bi-arrow-down-up', $fileSummary, $activeTab === 'file', $canImportExportFile ),
		];
	}

	/**
	 * @param 'network_sync'|'file' $key
	 * @return ImportExportTab
	 */
	private function buildTab( string $key, string $label, string $iconClass, string $summary, bool $active, bool $available ) :array {
		return [
			'key'          => $key,
			'label'        => $label,
			'icon_class'   => $iconClass,
			'summary'      => $summary,
			'panel_id'     => 'ImportExportPanel-'.\str_replace( '_', '-', $key ),
			'tab_id'       => self::tabId( $key ),
			'is_active'    => $active,
			'is_available' => $available,
		];
	}

	/**
	 * @return FileTransferContract
	 */
	private function buildFileTransfer() :array {
		$con = self::con();
		return [
			'section_id' => 'SectionImportExportFile',
			'export'     => [
				'title'        => __( 'Export settings', 'wp-simple-firewall' ),
				'summary'      => __( 'Download current Shield configuration.', 'wp-simple-firewall' ),
				'action_label' => __( 'Download', 'wp-simple-firewall' ),
				'href'         => $con->plugin_urls->fileDownload( 'plugin_export' ),
				'icon_class'   => 'bi bi-download',
			],
			'import'     => [
				'title'        => __( 'Import settings', 'wp-simple-firewall' ),
				'summary'      => __( 'Upload a Shield export file.', 'wp-simple-firewall' ),
				'form_id'      => 'ImportExportFileForm',
				'form_action'  => '#',
				'action_data'  => ActionData::Build( PluginImportFromFileUpload::class, false, [
					'notification_type' => 'wp_admin_notice'
				] ),
				'file_input'   => [
					'id'     => 'ImportFile',
					'name'   => 'import_file',
					'accept' => '.json',
					'label'  => __( 'Select export file', 'wp-simple-firewall' ),
				],
				'confirmation' => [
					'id'    => '_confirm_file',
					'name'  => 'confirm',
					'value' => 'Y',
					'label' => __( 'I understand existing options will be overwritten.', 'wp-simple-firewall' ),
					'help'  => __( 'This action cannot be undone.', 'wp-simple-firewall' ),
				],
				'submit'       => [
					'id'         => 'SubmitForm',
					'label'      => __( 'Import Options', 'wp-simple-firewall' ),
					'icon_class' => 'bi bi-upload',
				],
				'icon_class'   => 'bi bi-upload',
			],
		];
	}

	/**
	 * @param SyncState $networkSyncState
	 * @return NetworkSyncContract
	 */
	private function buildNetworkSync( string $networkSyncState, string $importMasterURL, int $activeClientCount ) :array {
		$hasMasterURL = !empty( $importMasterURL );
		$isEnabled = $networkSyncState === ImportExportController::SYNC_STATE_ENABLED;
		$isDisabled = $networkSyncState === ImportExportController::SYNC_STATE_DISABLED;
		$editProfile = $isEnabled && ( $this->action_data[ self::PROFILE_QUERY_KEY ] ?? '' ) === '1';
		$clientStatus = $isEnabled && $hasMasterURL ? $this->buildClientStatus( $importMasterURL ) : null;
		$activeTask = $hasMasterURL ? 'connect' : '';
		if ( $activeClientCount > 0 && ( $clientStatus === null || $clientStatus[ 'success' ] || $clientStatus[ 'retrying' ] ) ) {
			$activeTask = 'clients';
		}

		return [
			'section_id'           => 'SectionImportExportNetworkSync',
			'sync_state'           => $networkSyncState,
			'is_disabled'          => $isDisabled,
			'is_enabled'           => $isEnabled,
			'status'               => [
				'title'            => $isEnabled ? __( 'Network sync enabled', 'wp-simple-firewall' ) : __( 'Network sync disabled', 'wp-simple-firewall' ),
				'summary'          => $this->buildNetworkSummary( $isEnabled, $hasMasterURL, $activeClientCount ),
			],
			'active_task'          => $editProfile ? 'profile' : $activeTask,
			'toggle'               => [
				'id'          => 'ImportExportNetworkToggle',
				'label'       => __( 'Automatic Network Import/Export', 'wp-simple-firewall' ),
				'is_checked'  => $isEnabled,
			],
			'disabled'             => [
				'title'   => __( 'Network import/export is off', 'wp-simple-firewall' ),
				'summary' => __( 'Turn it on to connect this site or manage client sites.', 'wp-simple-firewall' ),
			],
			'tasks'                => [
				[
					'key'        => 'clients',
					'title'      => __( 'Manage other sites', 'wp-simple-firewall' ),
					'summary'    => __( 'Share a sync profile with client sites.', 'wp-simple-firewall' ),
					'icon_class' => 'bi bi-diagram-3',
				],
				[
					'key'        => 'connect',
					'title'      => $hasMasterURL ? __( 'My master site', 'wp-simple-firewall' ) : __( 'Join a network', 'wp-simple-firewall' ),
					'summary'    => $hasMasterURL ? $this->hostFromUrl( $importMasterURL ) : __( 'Import settings from a master site.', 'wp-simple-firewall' ),
					'icon_class' => 'bi bi-link-45deg',
				],
			],
			'connect'              => $this->buildNetworkConnect( $hasMasterURL, $importMasterURL ),
			'client_status'        => $clientStatus,
			'clients'              => [
				'title'              => __( 'Manage client sites', 'wp-simple-firewall' ),
				'summary'            => __( 'Clients request settings from this site. Only the client can confirm that it applied them.', 'wp-simple-firewall' ),
				'add_label'          => __( 'Add client sites', 'wp-simple-firewall' ),
				'empty_message'      => __( 'Add a client site to invite its administrator to join your network.', 'wp-simple-firewall' ),
				'table_id'           => 'ShieldTable-ImportExportSites',
				'active_count'       => $activeClientCount,
				'has_connected_sites' => $activeClientCount > 0,
			],
			'profile'              => $this->buildNetworkProfile( $editProfile ),
		];
	}

	/**
	 * @return NetworkClientStatus|null
	 */
	private function buildClientStatus( string $importMasterURL ) :?array {
		$client = ( new ObservationStore() )->readClientImport();
		$master = ( new SyncSiteUrlValidator() )->canonicalize( $importMasterURL );
		if ( $client === null || $master === ''
			 || ( $client[ 'target_fingerprint' ] ?? '' ) !== SyncObservation::targetFingerprint( $master ) ) {
			return null;
		}

		$success = $client[ 'result' ] === SyncObservation::RESULT_NETWORK_IMPORT_COMPLETED;
		$retrying = isset( $client[ 'automatic_failures' ] ) && $client[ 'automatic_failures' ] < SyncObservation::FAILURES_BEFORE_ATTENTION;
		return [
			'success'   => $success,
			'retrying' => $retrying,
			'time'      => wp_date( 'j M Y, H:i T', $client[ 'observed_at' ] ),
			'label'     => $retrying ? __( 'Shield will retry automatically', 'wp-simple-firewall' )
				: ( $success ? __( 'Settings imported', 'wp-simple-firewall' ) : __( 'Last import failed', 'wp-simple-firewall' ) ),
			'help'      => $success || $retrying ? '' : ( new ObservationPresenter() )->failureMessage( $client, '' ),
		];
	}

	/**
	 * @return NetworkSyncConnect
	 */
	private function buildNetworkConnect( bool $hasMasterURL, string $importMasterURL ) :array {
		if ( $hasMasterURL ) {
			return [
				'title'        => __( 'Master site connection', 'wp-simple-firewall' ),
				'is_connected' => true,
				'connected'    => [
					'master_host'   => $this->hostFromUrl( $importMasterURL ),
					'label'         => __( 'Master site', 'wp-simple-firewall' ),
					'graphic_label' => __( 'Client and master site', 'wp-simple-firewall' ),
					'import_id'     => [
						'label' => __( 'My Import ID', 'wp-simple-firewall' ),
						'value' => $this->displayImportID( (string)self::con()->opts->optGet( 'import_id' ) ),
					],
				],
				'disconnect'   => [
					'label'           => __( 'Disconnect', 'wp-simple-firewall' ),
					'confirm_message' => sprintf(
						/* translators: %s: master site hostname. */
						__( 'Disconnect from %s? Automatic imports will stop. Your current settings will stay in place.', 'wp-simple-firewall' ),
						$this->hostFromUrl( $importMasterURL )
					),
					'summary'         => __( 'Disconnecting stops automatic imports here. It does not change the client list on the master site.', 'wp-simple-firewall' ),
				],
				'sync_now'     => [
					'id'         => 'ImportExportSyncNow',
					'label'      => __( 'Sync settings now', 'wp-simple-firewall' ),
					'icon_class' => 'bi bi-arrow-clockwise',
				],
			];
		}

		return [
			'title'        => __( 'Connect to a master site', 'wp-simple-firewall' ),
			'summary'      => __( 'Enter the address of the site that manages your settings.', 'wp-simple-firewall' ),
			'is_connected' => false,
			'form'         => $this->buildNetworkConnectForm( $importMasterURL ),
		];
	}

	private function buildNetworkProfile( bool $editProfile ) :array {
		return [
			'title'            => __( 'Configure sync profile', 'wp-simple-firewall' ),
			'url'              => self::con()->plugin_urls->syncProfile(),
			'summary'          => __( 'This profile is shared. Saved changes and inclusion choices apply to every site using it.', 'wp-simple-firewall' ),
			'back_url'         => self::con()->plugin_urls->adminTopNav( PluginNavs::NAV_TOOLS, PluginNavs::SUBNAV_TOOLS_IMPORT ),
			'back_label'       => __( 'Back to Network Sync', 'wp-simple-firewall' ),
			'copy_from_master' => [
				'id'              => 'ImportExportProfileCopyFromMaster',
				'label'           => __( 'Copy from this Site Configuration', 'wp-simple-firewall' ),
				'icon_class'      => 'bi bi-copy',
				'confirm_message' => __( 'Copy the current site configuration into this sync profile? Existing profile will be overwritten, but transfer exclusions will be preserved.', 'wp-simple-firewall' ),
				'confirm_label'   => __( 'Copy', 'wp-simple-firewall' ),
			],
			'form_html'        => $editProfile ? self::con()->action_router->render( ProfileOptionsForm::class ) : '',
		];
	}

	private function displayImportID( string $importID ) :string {
		$importID = \trim( $importID );
		return empty( $importID ) ? __( 'Not generated yet', 'wp-simple-firewall' ) : $importID;
	}

	/**
	 * @return NetworkSyncConnectForm
	 */
	private function buildNetworkConnectForm( string $importMasterURL ) :array {
		return [
			'id'                          => 'ImportSiteForm',
			'master_site_url_id'          => 'MasterSiteUrl',
			'master_site_url_name'        => 'MasterSiteUrl',
			'master_site_url_label'       => __( 'Master site URL', 'wp-simple-firewall' ),
			'master_site_url_placeholder' => 'https://master.example.com',
			'master_site_url_value'       => $importMasterURL,
			'import_mode_label'           => __( 'Import type', 'wp-simple-firewall' ),
			'import_mode_options'         => [
				[
					'id'           => 'ShieldNetworkImportOnce',
					'value'        => 'NC',
					'label'        => __( 'Import once', 'wp-simple-firewall' ),
					'summary'      => __( 'Import the master site’s sync profile once without joining its network.', 'wp-simple-firewall' ),
					'is_checked'   => true,
					'action_label' => __( 'Import settings', 'wp-simple-firewall' ),
				],
				[
					'id'           => 'ShieldNetworkJoin',
					'value'        => 'Y',
					'label'        => __( 'Join network', 'wp-simple-firewall' ),
					'summary'      => __( 'Import now and accept future updates automatically.', 'wp-simple-firewall' ),
					'is_checked'   => false,
					'action_label' => __( 'Join network', 'wp-simple-firewall' ),
				],
			],
			'verification_label'          => __( 'Master site verification', 'wp-simple-firewall' ),
			'verification_options'        => [
				[
					'id'         => 'MasterSiteTrusted',
					'value'      => 'trusted',
					'label'      => __( 'Master site already trusts this site', 'wp-simple-firewall' ),
					'summary'    => __( 'No secret key needed.', 'wp-simple-firewall' ),
					'is_checked' => true,
				],
				[
					'id'         => 'MasterSiteUseKey',
					'value'      => 'key',
					'label'      => __( 'Use master site secret key', 'wp-simple-firewall' ),
					'summary'    => __( 'Paste key from master site.', 'wp-simple-firewall' ),
					'is_checked' => false,
				],
			],
			'secret_key_id'               => 'MasterSiteSecretKey',
			'secret_key_name'             => 'MasterSiteSecretKey',
			'secret_key_label'            => __( 'Master site secret key', 'wp-simple-firewall' ),
			'secret_key_placeholder'      => __( 'Paste secret key from master site', 'wp-simple-firewall' ),
			'continue_label'              => __( 'Continue', 'wp-simple-firewall' ),
			'back_label'                  => __( 'Back', 'wp-simple-firewall' ),
			'submit_icon_class'           => 'bi bi-cloud-download',
		];
	}

	private function hostFromUrl( string $url ) :string {
		$host = (string)wp_parse_url( $url, \PHP_URL_HOST );
		return empty( $host ) ? $url : $host;
	}

	private function buildNetworkSummary( bool $isEnabled, bool $hasMasterURL, int $activeClientCount ) :string {
		if ( !$isEnabled ) {
			return __( 'This site stays fully local.', 'wp-simple-firewall' );
		}
		if ( $hasMasterURL ) {
			return __( 'Linked to a master site.', 'wp-simple-firewall' );
		}
		$invites = new NetworkInviteRepository();
		if ( $activeClientCount === 0 && $invites->isCooldownActive() ) {
			return sprintf(
				/* translators: %s: date and time in the site timezone. */
				__( 'Invitations paused until %s. You can still join manually.', 'wp-simple-firewall' ),
				wp_date( 'j M Y, H:i T', $invites->blockUntil() )
			);
		}
		return $activeClientCount > 0
			? __( 'Manage the sites that receive your settings.', 'wp-simple-firewall' )
			: __( 'Choose how you want to use Network Sync.', 'wp-simple-firewall' );
	}

	/**
	 * @return NetworkInviteReviewContract|null
	 */
	private function buildNetworkInviteReview() :?array {
		$invite = ( new NetworkInviteRepository() )->find(
			(string)( $this->action_data[ NetworkInviteRepository::REVIEW_QUERY_KEY ] ?? '' )
		);
		if ( $invite === null ) {
			return null;
		}

		return [
			'invite'  => $invite,
			'strings' => [
				'title'          => __( 'Review Network Invite', 'wp-simple-firewall' ),
				'summary'        => __( 'A Shield site has invited this site to join its import/export network.', 'wp-simple-firewall' ),
				'master_url'     => __( 'Master Site URL', 'wp-simple-firewall' ),
				'implications'   => __( 'Accepting imports settings now and allows this master site to update them automatically.', 'wp-simple-firewall' ),
				'reject_help'    => __( 'Rejecting pauses all new invitations for one hour. You can still join a network manually.', 'wp-simple-firewall' ),
				'accept_button'  => __( 'Accept Invite', 'wp-simple-firewall' ),
				'reject_button'  => __( 'Reject Invite', 'wp-simple-firewall' ),
			],
		];
	}
}
