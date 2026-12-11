<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support;

/**
 * The one-use linking codes a site owner gets for Central, until each expires.
 */
class PairingTokenStore extends ExpiringHashStore {

	public const OPTION_KEY = 'shield_central_pairing_tokens';
}
