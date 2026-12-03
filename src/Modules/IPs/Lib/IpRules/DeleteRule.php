<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\IpRuleRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Components\IpAddressConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

class DeleteRule {

	use IpAddressConsumer;
	use PluginControllerConsumer;

	/**
	 * Unblocks the address: deletes every rule that blocks it, including a range it sits in, which unblocks the whole
	 * range. UnblockConfirmation asks about exactly this before it goes ahead.
	 * @return bool whether the address had a rule blocking it and every such rule was deleted
	 */
	public function unblock( IpRuleStatus $status ) :bool {
		return $this->deleteAll( $status->getRulesForBlock() );
	}

	/**
	 * Takes the address off the bypass list: deletes every bypass rule that covers it.
	 * @return bool whether the address had a bypass rule and every such rule was deleted
	 */
	public function removeBypass( IpRuleStatus $status ) :bool {
		return $this->deleteAll( $status->getRulesForBypass() );
	}

	/**
	 * @param IpRuleRecord[] $records
	 */
	private function deleteAll( array $records ) :bool {
		$deletedAll = !empty( $records );
		foreach ( $records as $record ) {
			$deletedAll = $this->byRecord( $record ) && $deletedAll;
		}
		return $deletedAll;
	}

	public function byRecord( IpRuleRecord $record ) :bool {
		$dbh = self::con()->db_con->ip_rules;
		$deleted = $dbh->getQueryDeleter()->deleteById( $record->id );

		if ( $record->is_range ) {
			IpRulesCache::Delete( IpRulesCache::COLLECTION_RANGES, IpRulesCache::GROUP_COLLECTIONS );
		}

		if ( $deleted ) {
			switch ( $record->type ) {

				case $dbh::T_AUTO_BLOCK:
				case $dbh::T_MANUAL_BLOCK:
				case $dbh::T_CROWDSEC:
					self::con()->comps->events->fireEvent( 'ip_unblock', [
						'audit_params' => [
							'ip'   => $record->ipAsSubnetRange(),
							'type' => $dbh::GetTypeName( $record->type ),
						]
					] );
					break;

				case $dbh::T_MANUAL_BYPASS:
					self::con()->comps->events->fireEvent( 'ip_bypass_remove', [
						'audit_params' => [
							'ip' => $record->ipAsSubnetRange()
						]
					] );
					break;
			}
		}

		return $deleted;
	}
}
