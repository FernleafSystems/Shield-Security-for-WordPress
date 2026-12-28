<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Processing;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\Malware\Ops as MalwareDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Integrations\WpHashes\Malai;

class ReportToMalai {

	use PluginControllerConsumer;

	public function run( int $limit = 25 ) :array {
		$dbh = self::con()->db_con->malware;
		/** @var MalwareDB\Update $updater */
		$updater = $dbh->getQueryUpdater();
		/** @var MalwareDB\Select $select */
		$select = $dbh->getQuerySelector();
		/** @var MalwareDB\Record[] $malwares */
		$malwares = $select->filterByUnreported()
						   ->setLimit( $limit )
						   ->queryWithResult();

		$reports = [];
		$bytes = 0;
		foreach ( $malwares ?? [] as $malware ) {
			// Leave the rest for the next reconciliation instead of holding 25 large files in memory.
			if ( $bytes >= 4*1024*1024 ) {
				break;
			}
			// Only one reporter can claim a row, either for an attempt or for repair.
			$updater->setUpdateWheres( [ 'id' => $malware->id, 'reported_at' => 0, 'sample_corrupt' => 0 ] );
			try {
				$encoded = \base64_encode( $malware->verifiedContent() );
			}
			catch ( MalwareDB\StorageFailure $e ) {
				ErrorLog::write( 'Shield malware reporting: '.$e->getMessage() );
				if ( $e->reason !== MalwareDB\StorageFailure::CORRUPT ) {
					// Retry the unread rows next run. Still send reports already marked below.
					break;
				}
				$updater->setUpdateData( [ 'sample_corrupt' => 1 ] )->query();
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

		if ( !empty( $reports ) ) {
			$token = self::con()->comps->api_token->getToken();
			( new Malai\MalwareReport( $token ) )->report(
				\array_intersect_key(
					$reports,
					\array_flip( ( new Malai\ObtainAcceptableHashes( $token ) )->getAcceptableHashes( \array_keys( $reports ) ) )
				)
			);
		}
		return $reports;
	}
}
