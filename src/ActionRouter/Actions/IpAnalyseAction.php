<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SilentCaptcha\Signals\BotSignalsRecord;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules;
use FernleafSystems\Wordpress\Services\Utilities\Net\IpID;

class IpAnalyseAction extends BaseAction {

	public const SLUG = 'ip_analyse_action';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$fields = $this->fields();
		$ip = $fields->string( 'ip' );
		$ipAction = $fields->oneOf( 'ip_action', [
			'reset_offenses',
			'block',
			'unblock',
			'bypass',
			'unbypass',
			'delete_notbot',
		] );

		try {
			[ $ipKey, $ipName ] = ( new IpID( $ip ) )->run();
			$validIP = true;
		}
		catch ( \Exception $e ) {
			$ipKey = IpID::UNKNOWN;
			$ipName = 'Unknown';
			$validIP = false;
		}

		$success = false;

		if ( !$validIP ) {
			$msg = __( "IP provided was invalid.", 'wp-simple-firewall' );
		}
		else {
			$ruleStatus = new IpRules\IpRuleStatus( $ip );

			switch ( $ipAction ) {

				case 'reset_offenses':
					try {
						$autoBlockIP = $ruleStatus->getRuleForAutoBlock();
						if ( empty( $autoBlockIP ) ) {
							throw new \Exception( __( "IP isn't on the auto block list.", 'wp-simple-firewall' ) );
						}
						$success = ( new IpRules\DeleteRule() )->byRecord( $autoBlockIP );
						$msg = $success ? __( 'Offenses reset to zero.', 'wp-simple-firewall' )
							: __( "Offenses couldn't be reset at this time.", 'wp-simple-firewall' );
					}
					catch ( \Exception $e ) {
						$msg = $e->getMessage();
					}
					break;

				case 'block':
					try {
						if ( !\in_array( $ipKey, [ IpID::UNKNOWN, IpID::VISITOR ] ) ) {
							/* translators: %s: name of the service the IP address belongs to */
							throw new \Exception( sprintf( __( "IP can't be blocked from this page as it's a known service IP: %s", 'wp-simple-firewall' ), $ipName ) );
						}
						( new IpRules\AddRule() )
							->setIP( $ip )
							->toManualBlacklist();
						$success = true;
						$msg = __( 'IP address blocked.', 'wp-simple-firewall' );
					}
					catch ( \Exception $e ) {
						$msg = $e->getMessage();
					}
					break;

				case 'unblock':
					foreach ( $ruleStatus->getRulesForBlock() as $record ) {
						$success = ( new IpRules\DeleteRule() )->byRecord( $record );
					}
					$msg = $success ? __( 'IP address unblocked.', 'wp-simple-firewall' )
						: __( "IP address couldn't be unblocked at this time.", 'wp-simple-firewall' );
					break;

				case 'bypass':
					try {
						( new IpRules\AddRule() )
							->setIP( $ip )
							->toManualWhitelist();
						$success = true;
						$msg = __( 'IP address added to the whitelist.', 'wp-simple-firewall' );
					}
					catch ( \Exception $e ) {
						$msg = $e->getMessage();
					}
					break;

				case 'unbypass':
					foreach ( $ruleStatus->getRulesForBypass() as $record ) {
						$success = ( new IpRules\DeleteRule() )->byRecord( $record );
					}
					$msg = $success ? __( 'IP address removed from the whitelist.', 'wp-simple-firewall' )
						: __( "IP address couldn't be removed from the whitelist at this time.", 'wp-simple-firewall' );
					break;

				case 'delete_notbot':
					$abRule = $ruleStatus->getRuleForAutoBlock();
					if ( !empty( $abRule ) ) {
						( new IpRules\DeleteRule() )->byRecord( $abRule );
					}
					$success = ( new BotSignalsRecord() )
						->setIP( $ip )
						->delete();
					/* translators: %s: name of the bot detection feature */
					$msg = $success ? sprintf( __( 'IP %s Score Reset.', 'wp-simple-firewall' ), self::con()->labels->getBrandName( 'silentcaptcha' ) )
						: __( "IP NotBot Score couldn't be reset at this time.", 'wp-simple-firewall' );
					break;

				default:
					$msg = __( 'Unsupported Action.', 'wp-simple-firewall' );
					break;
			}
		}

		$this->response()->setPayload( [
			'message'     => $msg,
			'page_reload' => true,
		] )->setPayloadSuccess( $success );
	}
}
