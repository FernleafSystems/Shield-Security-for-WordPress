<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Exceptions\ActionException;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\ImportExport\Sites\SiteRepository;
use FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\LoadData\ImportExportSites\BuildImportExportSitesTableData;

class ImportExportSitesTableAction extends TableActionBase {

	public const SLUG = 'importexport_sites_table_action';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}
	public const SUB_ACTION_QUEUE_SYNC = 'queue_sync';
	public const SUB_ACTION_DELETE_SITE = 'delete_site';
	public const SUB_ACTION_REPAIR_CONNECTION = 'repair_connection';
	public const SUB_ACTION_RETRY_INVITATION = 'retry_invitation';

	protected function getSubActionHandlers() :array {
		return [
			self::SUB_ACTION_RETRIEVE_TABLE_DATA => fn() => $this->retrieveTableData(),
			self::SUB_ACTION_QUEUE_SYNC          => fn() => $this->queueSync(),
			self::SUB_ACTION_DELETE_SITE         => fn() => $this->deleteSite(),
			self::SUB_ACTION_REPAIR_CONNECTION   => fn() => $this->repairConnection(),
			self::SUB_ACTION_RETRY_INVITATION    => fn() => $this->retryInvitation(),
		];
	}

	protected function getSubActionRequiredDataKeysMap() :array {
		return [
			self::SUB_ACTION_QUEUE_SYNC        => [ 'rids' ],
			self::SUB_ACTION_DELETE_SITE       => [ 'rids' ],
			self::SUB_ACTION_REPAIR_CONNECTION => [ 'rids' ],
			self::SUB_ACTION_RETRY_INVITATION  => [ 'rids' ],
		];
	}

	protected function getUnsupportedSubActionMessage( string $subAction ) :string {
		return $this->buildUnsupportedSubActionMessage( __( 'Import/Export Sites', 'wp-simple-firewall' ), $subAction );
	}

	protected function retrieveTableData() :array {
		return $this->buildRetrieveTableDataResponse( new BuildImportExportSitesTableData() );
	}

	protected function queueSync() :array {
		$count = self::con()->comps->import_export->queueSitesForSync( $this->ridsFromActionData() );
		return [
			'success'      => true,
			'table_reload' => true,
			'message'      => $count > 0
				? sprintf(
					/* translators: %s: number of sites queued for synchronization. */
					_n( '%s site queued for sync.', '%s sites queued for sync.', $count, 'wp-simple-firewall' ),
					$count
				)
				: __( 'No sites were queued. Check the current site status before trying again.', 'wp-simple-firewall' ),
		];
	}

	protected function deleteSite() :array {
		$count = self::con()->comps->import_export->deleteSitesById( $this->ridsFromActionData() );
		if ( $count > 0 ) {
			\delete_transient( 'shield_dt_total_'.\md5( BuildImportExportSitesTableData::class ) );
		}
		$shouldReloadPage = $count > 0 && ( new SiteRepository() )->countActiveRows() === 0;
		return [
			'success'      => true,
			'table_reload' => !$shouldReloadPage,
			'page_reload'  => $shouldReloadPage,
			/* translators: %s: number of sites */
			'message'      => sprintf( _n( '%s site removed.', '%s sites removed.', $count, 'wp-simple-firewall' ), $count ),
		];
	}

	protected function repairConnection() :array {
		$count = self::con()->comps->import_export->repairSitesById( $this->ridsFromActionData() );
		return [
			'success'      => true,
			'table_reload' => true,
			'message'      => $count > 0
				? sprintf(
					/* translators: %s: number of sites queued for connection repair. */
					_n( '%s site queued for connection repair.', '%s sites queued for connection repair.', $count, 'wp-simple-firewall' ),
					$count
				)
				: __( 'No sites were queued. Check the current site status before trying again.', 'wp-simple-firewall' ),
		];
	}

	protected function retryInvitation() :array {
		$result = self::con()->comps->import_export->restartSiteInvitationsByIds( $this->ridsFromActionData() );

		$queued = $result[ 'queued_count' ];
		$message = $queued > 0
			? sprintf(
				/* translators: %s: number of invitations */
				_n( '%s invitation queued.', '%s invitations queued.', $queued, 'wp-simple-firewall' ),
				$queued
			)
			: __( 'No invitations were queued.', 'wp-simple-firewall' );
		if ( $result[ 'skipped_count' ] > 0 ) {
			$message .= ' '.__( 'Only sites waiting to connect can be invited again.', 'wp-simple-firewall' );
		}
		if ( $result[ 'failed_count' ] > 0 ) {
			$message .= ' '.__( 'Some invitations could not be queued. Check the site list and try again.', 'wp-simple-firewall' );
		}

		return \array_merge( $result, [
			'success'      => true,
			'table_reload' => true,
			'message'      => $message,
		] );
	}

	/**
	 * @return int[]
	 * @throws ActionException
	 */
	private function ridsFromActionData() :array {
		return $this->fields()->positiveIntList( 'rids', [] );
	}

	protected function isPageReloadOnFailure() :bool {
		return false;
	}
}
