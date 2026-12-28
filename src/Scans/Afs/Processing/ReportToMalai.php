<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Processing;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\Malware\Ops as MalwareDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;
use FernleafSystems\Wordpress\Services\Services;

class ReportToMalai {

	use PluginControllerConsumer;

	public function run( int $limit = 25 ) :array {
		$con = self::con();
		if ( $limit < 1 || !$con->comps->scans->AFS()->isAutomaticMalwareReportingEnabled() ) {
			return [];
		}
		// Move past a whole page of memory deferrals without doing unbounded work in one cron request.
		$pageKey = $con->prefix( 'malai_deferred_page' );
		$page = \max( 1, (int)\get_transient( $pageKey ) );
		$dbh = $con->db_con->malware;
		/** @var MalwareDB\Update $updater */
		$updater = $dbh->getQueryUpdater();
		/** @var MalwareDB\Select $select */
		$select = $dbh->getQuerySelector();
		try {
			$malwares = $select->metadata()->filterByUnreported()
							   ->setOrderBy( 'created_at' )->setOrderBy( 'id' )
							   ->setLimit( $limit )->setPage( $page )->readRecords();
		}
		catch ( MalwareDB\StorageFailure $e ) {
			ErrorLog::write( $e->getMessage() );
			return [];
		}
		if ( $page > 1 && \count( $malwares ) < $limit ) {
			\delete_transient( $pageKey );
		}
		if ( empty( $malwares ) ) {
			return [];
		}

		$tokens = $con->comps->api_token;
		$token = $tokens->getToken();
		// The services client silently retains its previous static token if the new token is invalid.
		if ( !\preg_match( '/^[a-z0-9]{40}$/D', $token ) || $tokens->isExpired() ) {
			return [];
		}
		$client = new MalaiReportClient( $token );
		if ( !$client->isReady() ) {
			return [];
		}

		$reports = [];
		$bytes = 0;
		$deferred = 0;
		foreach ( $malwares as $malware ) {
			// Leave the rest for the next reconciliation instead of holding 25 large files in memory.
			if ( $bytes >= 4*1024*1024 ) {
				break;
			}
			// Only one reporter can claim a row, either for an attempt or for repair.
			$updater->setUpdateWheres( [ 'id' => $malware->id, 'reported_at' => 0, 'sample_corrupt' => 0 ] );
			try {
				$content = $malware->verifiedContent();
				// Allow for Base64 and form encoding before claiming this record.
				MalwareDB\SampleMemory::requireSpace( 4*\strlen( $content ) + 2*$bytes );
				$encoded = \base64_encode( $content );
				unset( $content );
			}
			catch ( MalwareDB\StorageFailure $e ) {
				unset( $content );
				if ( $e->reason === MalwareDB\StorageFailure::MEMORY_LIMIT ) {
					$deferred++;
					continue;
				}
				ErrorLog::write( 'Shield malware reporting: '.$e->getMessage() );
				if ( $e->reason !== MalwareDB\StorageFailure::CORRUPT ) {
					// Retry the unread rows next run. Still send reports already marked below.
					break;
				}
				$updater->setUpdateData( [ 'sample_corrupt' => 1 ] )->query();
				if ( $updater->getLastQueryResult() === false ) {
					ErrorLog::write( \sprintf( 'Shield could not hold malware record %d.', $malware->id ) );
				}
				continue;
			}
			// reported_at records an attempt. Mark it before contacting MALai so a failed
			// API request isn't repeated on every subsequent reconciliation.
			if ( $updater->setUpdateData( [ 'reported_at' => Services::Request()->ts() ] )->query() ) {
				$bytes += \strlen( $encoded );
				$reports[ $malware->hash_sha256 ] = [
					'file_name'    => \basename( $malware->file_path ),
					'file_content' => $encoded,
					'code_type'    => $malware->code_type,
				];
			}
		}

		if ( $deferred > 0 ) {
			ErrorLog::write( \sprintf( 'Shield deferred %d malware samples due to limited memory.', $deferred ) );
			if ( $deferred === $limit ) {
				\set_transient( $pageKey, $page + 1, \DAY_IN_SECONDS );
			}
		}
		if ( !empty( $reports ) ) {
			$client->submit( $reports );
		}
		return $reports;
	}
}
