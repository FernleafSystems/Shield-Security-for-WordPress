<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\{
	ExternalEntryGuard,
	RequestFields
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\IpRules;
use IPLib\Factory;

class IpRuleAddSubmit extends BaseAction {

	public const SLUG = 'ip_rule_add_submit';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_AJAX => ExternalEntryGuard::PROOF_NONCE,
		];
	}

	protected function exec() {
		$con = self::con();
		$dbh = $con->db_con->ip_rules;
		try {
			$formData = $this->fields()->array( 'form_data', [] );
			if ( empty( $formData ) ) {
				throw new \Exception( __( 'No data. Please retry', 'wp-simple-firewall' ) );
			}
			$form = new RequestFields( $formData );
			$label = \trim( $form->string( 'label', '' ) );
			$type = $form->string( 'type', '' );
			$ip = $form->string( 'ip', '' );
			if ( !empty( $label ) && \preg_match( '#[^a-z\d\s_-]#i', $label ) ) {
				throw new \Exception( __( 'The label must be alphanumeric with no special characters', 'wp-simple-firewall' ) );
			}
			if ( empty( $type ) ) {
				throw new \Exception( __( 'Please select one of the IP Rule Types - Block or Whitelist', 'wp-simple-firewall' ) );
			}
			if ( $form->string( 'confirm', '' ) !== 'Y' ) {
				throw new \Exception( __( 'Please check the box to confirm this action', 'wp-simple-firewall' ) );
			}
			if ( empty( $ip ) ) {
				throw new \Exception( __( 'Please provide an IP Address', 'wp-simple-firewall' ) );
			}

			$formIP = \preg_replace( '#[^a-f\d:./]#i', '', $ip );
			$range = Factory::parseRangeString( $formIP );

			// You can't manually block your own IP if your IP isn't whitelisted.
			if ( $type === $dbh::T_MANUAL_BLOCK
				 && !empty( $range )
				 && !( new IpRules\IpRuleStatus( $con->this_req->ip ) )->isBypass()
				 && Factory::parseAddressString( $con->this_req->ip )->matches( $range ) ) {
				throw new \Exception( __( "Manually blocking your own IP address isn't supported.", 'wp-simple-firewall' ) );
			}

			$ipAdder = ( new IpRules\AddRule() )->setIP( $formIP );
			switch ( $type ) {
				case $dbh::T_MANUAL_BYPASS:
					$ipAdder->toManualWhitelist( $label );
					break;

				case $dbh::T_MANUAL_BLOCK:
					$ipAdder->toManualBlacklist( $label );
					break;

				default:
					throw new \Exception( __( 'Please select one of the IP Rule Types - Block or Whitelist', 'wp-simple-firewall' ) );
			}

			$msg = __( 'IP address added successfully', 'wp-simple-firewall' );
			$success = true;
		}
		catch ( \Exception $e ) {
			$success = false;
			$msg = $e->getMessage();
		}

		$this->response()->setPayload( [
			'page_reload' => false,
			'message'     => $msg,
		] )->setPayloadSuccess( $success );
	}
}
