<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\{
	IpRuleRecord,
	LoadIpRules
};
use FernleafSystems\Wordpress\Plugin\Shield\DBs\ReqLogs\LoadRequestLogs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Traffic\Lib\Utility\ConvertLogsToFlatText;
use FernleafSystems\Wordpress\Services\Services;

class FileDownloadAsStream extends BaseAction {

	use Traits\IssuesFileDownloads;

	public const SLUG = 'file_download_stream';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_ORDINARY => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		try {
			$category = $this->fields()->string( 'download_category', '' );
			switch ( $category ) {
				case 'ip_rules':
					$extension = 'csv';
					$gen = $this->downloadIpRules();
					break;
				case 'traffic':
					$extension = 'log';
					$gen = $this->downloadTrafficLogs();
					break;
				default:
					throw new \Exception( __( 'Invalid download request.', 'wp-simple-firewall' ) );
			}

			$this->fileDownloadResponse( \sprintf( '%s-%s.%s', $category, Services::Request()->ts(), $extension ) )
				->fromGenerator( $gen );
		}
		catch ( \Exception $e ) {
			$this->response()->mergePayload( [
				'message' => $e->getMessage(),
			] )->setPayloadSuccess( false );
		}
	}

	private function downloadIpRules() :\Generator {
		$page = 0;
		$length = 200;

		$fields = [
			'ip',
			'type',
			'offenses',
			'last_access_at',
			'blocked_at',
		];

		do {
			$logLoader = new LoadIpRules();
			$logLoader->limit = $length;
			$logLoader->offset = $length*( $page++ );
			$logLoader->order_by = 'id';
			$logLoader->order_dir = 'DESC';
			$results = $logLoader->select();
			if ( empty( $results ) ) {
				break;
			}

			$lines = \array_map(
				function ( IpRuleRecord $r ) use ( $fields ) {
					return \implode( ',', \array_map( function ( string $field ) use ( $r ) {
						return $r->{$field};
					}, $fields ) );
				},
				$results
			);

			if ( $page === 1 ) {
				\array_unshift( $lines, \implode( ',', $fields ) );
			}

			yield \implode( "\n", $lines );
		} while ( true );
	}

	/**
	 * Each batch continues below the last ID sent. Paging by offset made every batch re-read all the requests
	 * before it, so a large log took hours to download.
	 */
	private function downloadTrafficLogs() :\Generator {
		$length = 200;
		$belowID = 0;
		do {
			$logLoader = new LoadRequestLogs();
			$logLoader->limit = $length;
			$logLoader->order_by = 'id';
			$logLoader->order_dir = 'DESC';
			if ( $belowID > 0 ) {
				$logLoader->wheres = [ \sprintf( '`req`.`id`<%d', $belowID ) ];
			}
			$results = $logLoader->select();
			if ( empty( $results ) ) {
				break;
			}
			$belowID = (int)\min( \array_keys( $results ) );
			yield \implode( "\n", ( new ConvertLogsToFlatText() )->convert( $results ) );
		} while ( true );
	}
}
