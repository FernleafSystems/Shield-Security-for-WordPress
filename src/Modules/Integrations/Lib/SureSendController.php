<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Integrations\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

class SureSendController {

	use PluginControllerConsumer;

	public function can_2FA( \WP_User $user ) :bool {
		return $this->isEnabledFor2FA() && $this->canUserSend( $user );
	}

	public function canUserSend( \WP_User $user ) :bool {
		return Services::WpUsers()->isUserAdmin( $user );
	}

	public function isEnabledFor2FA() :bool {
		return \in_array( '2fa', self::con()->opts->optGet( 'suresend_emails' ), true );
	}
}