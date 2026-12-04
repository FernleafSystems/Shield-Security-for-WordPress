<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\Signals\BotSignalsRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\IpRuleRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\IpRules\Ops\Handler as IpRulesHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules\{
	IpRuleStatus,
	UnblockConfirmation
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\{
	IsHighReputationIP,
	IsIpSeenOnSite
};

/**
 * What an IP address search finds, for the site search and Investigate alike. A whole address gets an answer to "is
 * this IP address blocked?": whether its IP rules block it, so an address inside a blocked range is blocked even with
 * no record of its own, and, as request handling decides it, whether a high reputation lets it in all the same. With
 * it, what decides that (the rule, and the range it covers), the address's offences, and when there's no record of it
 * on the site (IsIpSeenOnSite), that there isn't. A blocked address also carries the action that unblocks it. Part of
 * an address finds the recorded addresses that contain it.
 *
 * Searching adds no record of the address: its bot signals are loaded, not retrieved, which would store them.
 *
 * @phpstan-type IpAction array{label:string,classes:list<string>,attributes:array<string,string>}
 * @phpstan-type IpAnswer array{ip:string,is_blocked:bool,is_exempt:bool,status:string,detail:string,unblock:?IpAction}
 * @phpstan-type IpLookup array{answer:?IpAnswer,matches:list<string>}
 */
class IpLookupAnswer {

	/**
	 * Whether what's typed is a whole IP address, written any valid way, and so gets an answer.
	 */
	public static function IsWholeAddress( string $search ) :bool {
		return \filter_var( \trim( $search ), \FILTER_VALIDATE_IP ) !== false;
	}

	/**
	 * @return IpLookup for a whole address, the address as Shield writes it and its answer; otherwise at most $limit
	 *                  recorded addresses that contain what's typed
	 */
	public function lookup( string $search, int $limit ) :array {
		$search = \strtolower( \trim( $search ) );
		return self::IsWholeAddress( $search )
			? [ 'answer' => $this->answer( (string)\inet_ntop( (string)\inet_pton( $search ) ) ), 'matches' => [] ]
			: [ 'answer' => null, 'matches' => \array_values( ( new IpLookupSearch() )->findMatchingIps( $search, $limit ) ) ];
	}

	/**
	 * @return IpAnswer
	 */
	private function answer( string $ip ) :array {
		$status = new IpRuleStatus( $ip );
		$signals = ( new BotSignalsRecord() )->setIP( $ip )->load();
		$isBlocked = $status->isBlocked();
		$isExempt = ( new IsHighReputationIP() )->setIP( $ip )->setSignals( $signals )->exemptsFromBlock( $status );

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
		if ( !( new IsIpSeenOnSite() )->setIP( $ip )->setSignals( $signals )->setRuleStatus( $status )->query() ) {
			$details[] = __( 'No record on your site', 'wp-simple-firewall' );
		}

		if ( $isExempt ) {
			$statusLabel = __( 'Blocked/High Reputation', 'wp-simple-firewall' );
		}
		else {
			$statusLabel = $isBlocked ? __( 'Blocked', 'wp-simple-firewall' ) : __( 'Not blocked', 'wp-simple-firewall' );
		}

		return [
			'ip'         => $ip,
			'is_blocked' => $isBlocked,
			'is_exempt'  => $isExempt,
			'status'     => $statusLabel,
			'detail'     => \implode( ' · ', $details ),
			'unblock'    => $isBlocked ? $this->unblockAction( $ip, $status ) : null,
		];
	}

	/**
	 * The IP analysis drawer's own unblock, which asks first and reloads the page with the result. Unblocking deletes
	 * every rule that blocks the address, so for an address blocked by a range it asks about unblocking the range.
	 * @return IpAction
	 */
	private function unblockAction( string $ip, IpRuleStatus $status ) :array {
		return [
			'label'      => __( 'Unblock', 'wp-simple-firewall' ),
			'classes'    => [ 'ip_analyse_action' ],
			'attributes' => [
				'data-ip_action'       => 'unblock',
				'data-ip'              => $ip,
				'data-confirm-message' => ( new UnblockConfirmation() )->forStatus( $status ),
			],
		];
	}
}
