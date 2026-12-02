<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\DBs\BotSignal;

/**
 * NOT a true DB Model
 * @property string $ip
 */
class BotSignalRecord extends Ops\Record {

	/**
	 * Whether the address has been active on the site: a signal of something it did, with a time recorded. Being
	 * blocked, unblocked or whitelisted isn't something the address did: those times come from IP rules, such as a
	 * blocked range the address sits in, so they don't count. Nor do the record's own times.
	 */
	public function hasActivity() :bool {
		foreach ( $this->getRawData() as $column => $value ) {
			if ( \str_ends_with( (string)$column, '_at' )
				 && !\in_array( $column, [ 'created_at', 'updated_at', 'deleted_at', 'snsent_at', 'blocked_at', 'unblocked_at', 'bypass_at' ], true )
				 && !empty( $value ) ) {
				return true;
			}
		}
		return false;
	}
}
