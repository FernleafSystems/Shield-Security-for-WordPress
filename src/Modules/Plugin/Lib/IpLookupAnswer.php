<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\IPs\IPRecords;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\IpRuleRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\Ops\Handler as IpRulesHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules\IpRuleStatus;

/**
 * The answer to "is this IP address blocked?" for a whole address typed into a search: blocked or not, from the same
 * check that blocks requests, so an address inside a blocked range is blocked even with no record of its own. With
 * it, what decides that (the rule, and the range it covers), the address's offences, and when Shield has no record
 * of the address at all, that it has none. A blocked address also carries the action that unblocks it, when that
 * would unblock only this address.
 *
 * @phpstan-type IpAction array{label:string,classes:list<string>,attributes:array<string,string>}
 * @phpstan-type IpAnswer array{ip:string,is_blocked:bool,status:string,detail:string,unblock:?IpAction}
 */
class IpLookupAnswer {

	/**
	 * Whether what's typed is a whole IP address, written any valid way, and so gets an answer.
	 */
	public static function IsWholeAddress( string $search ) :bool {
		return \filter_var( \trim( $search ), \FILTER_VALIDATE_IP ) !== false;
	}

	/**
	 * @return IpAnswer|null for a whole address, the address as Shield writes it and its answer; otherwise nothing
	 */
	public function forSearch( string $search ) :?array {
		return self::IsWholeAddress( $search ) ? $this->answer( (string)\inet_ntop( (string)\inet_pton( \trim( $search ) ) ) ) : null;
	}

	/**
	 * @return IpAnswer
	 */
	private function answer( string $ip ) :array {
		$status = new IpRuleStatus( $ip );
		$isBlocked = $status->isBlocked();

		$details = [];
		$rule = $isBlocked ? $status->getRuleForBlock() : \current( $status->getRulesForBypass() );
		if ( $rule instanceof IpRuleRecord ) {
			$details[] = IpRulesHandler::GetTypeName( $rule->type );
			if ( $rule->is_range ) {
				/* translators: %s: a range of IP addresses, such as 203.0.113.0/24 */
				$details[] = \sprintf( __( 'Range %s', 'wp-simple-firewall' ), $rule->ipAsSubnetRange() );
			}
		}
		$offences = $status->getOffenses();
		if ( $offences > 0 ) {
			/* translators: %s: number of offences */
			$details[] = \sprintf( _n( '%s offence', '%s offences', $offences, 'wp-simple-firewall' ), $offences );
		}
		if ( empty( $details ) && !$this->hasRecord( $ip ) ) {
			$details[] = __( 'Shield has no record of this address.', 'wp-simple-firewall' );
		}

		return [
			'ip'         => $ip,
			'is_blocked' => $isBlocked,
			'status'     => $isBlocked ? __( 'Blocked', 'wp-simple-firewall' ) : __( 'Not blocked', 'wp-simple-firewall' ),
			'detail'     => \implode( ' · ', $details ),
			'unblock'    => $isBlocked && $this->isBlockedOnlyByOwnRules( $status ) ? $this->unblockAction( $ip ) : null,
		];
	}

	/**
	 * Unblocking deletes every rule that blocks the address. A range rule among them would unblock the whole range,
	 * so then there's no unblock here: the answer names the range, to be dealt with in IP Rules.
	 */
	private function isBlockedOnlyByOwnRules( IpRuleStatus $status ) :bool {
		return empty( \array_filter( $status->getRulesForBlock(), fn( IpRuleRecord $rule ) :bool => (bool)$rule->is_range ) );
	}

	/**
	 * The IP analysis drawer's own unblock, which asks first and reloads the page with the result.
	 * @return IpAction
	 */
	private function unblockAction( string $ip ) :array {
		return [
			'label'      => __( 'Unblock', 'wp-simple-firewall' ),
			'classes'    => [ 'ip_analyse_action' ],
			'attributes' => [
				'data-ip_action' => 'unblock',
				'data-ip'        => $ip,
			],
		];
	}

	private function hasRecord( string $ip ) :bool {
		try {
			( new IPRecords() )->loadIP( $ip, false, false );
			return true;
		}
		catch ( \Exception $e ) {
			return false;
		}
	}
}
