<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Investigation;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\ActivityLogs\LoadLogs;

class UserTimelineLogs extends LoadLogs {

	protected static function applyMetaToRecords( array $records, array $metaRecords ) :void {
		parent::applyMetaToRecords( $records, $metaRecords );

		// Actor matches can have several recorded logins. Never choose between conflicting names.
		foreach ( $metaRecords as $meta ) {
			if ( $meta->meta_key === 'user_login' && isset( $records[ $meta->log_ref ] ) ) {
				$log = $records[ $meta->log_ref ];
				$data = $log->meta_data;
				if ( isset( $data[ 'user_login' ] ) && $data[ 'user_login' ] !== $meta->meta_value ) {
					unset( $data[ 'user_login' ] );
					$log->meta_data = $data;
				}
			}
		}
	}
}
