<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\LoginGuard\Lib\TwoFactor;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * The dialog shown once, on the page the emailed verification link opens, when that link verifies email delivery.
 * Opening the link again does nothing, so it doesn't come back.
 *
 * @phpstan-type Dialog array{title:string,message:string,icon_class:string,strings:array{ok:string}}
 */
class EmailDeliveryVerifiedDialog {

	use PluginControllerConsumer;

	/**
	 * Not when the setup guide opens on its two-factor step instead, which says the same in its place.
	 */
	public function isRequired() :bool {
		$req = self::con()->this_req;
		return $req->email_delivery_verified_by_link === true && !\is_string( $req->setup_guide_return_step );
	}

	/**
	 * @return Dialog
	 */
	public function build() :array {
		return [
			'title'      => __( 'Email 2FA is now available', 'wp-simple-firewall' ),
			'message'    => __( 'You have verified that this site can send emails. Email 2FA is available to your users.', 'wp-simple-firewall' ),
			'icon_class' => 'bi bi-envelope-check',
			'strings'    => [
				'ok' => __( 'OK', 'wp-simple-firewall' ),
			],
		];
	}
}
