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
			try {
				$encoded = $this->encodeVerifiedContent( $malware );
			}
			catch ( MalwareDB\StorageFailure $e ) {
				ErrorLog::write( 'Shield malware reporting: '.$e->getMessage() );
				continue;
			}
			// reported_at records an attempt. Mark it before contacting MALai so a failed
			// API request isn't repeated on every subsequent reconciliation.
			$updateSuccess = $updater->updateRecord( $malware, [
				'reported_at' => Services::Request()->ts(),
			] );
			if ( $updateSuccess ) {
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

	private function encodeVerifiedContent( MalwareDB\Record $malware ) :string {
		// Legacy inline Base64 can decode to a prefix of the original sample.
		$content = $malware->file_content;
		$hash = $malware->getRawData()[ 'hash_sha256' ] ?? null;
		if ( !\is_string( $content ) || !\is_string( $hash ) || !\hash_equals( $hash, \hash( 'sha256', $content, true ) ) ) {
			throw new MalwareDB\StorageFailure( \sprintf( 'Incomplete or corrupt malware file_content for record %d.', $malware->id ) );
		}
		return \base64_encode( $content );
	}
}
