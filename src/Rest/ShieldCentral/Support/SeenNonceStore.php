<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rest\ShieldCentral\Support;

/**
 * The nonces of Central's signed requests that the site has accepted, kept for longer than a request stays fresh, so a
 * request can't be accepted twice.
 */
class SeenNonceStore extends ExpiringHashStore {

	public const OPTION_KEY = 'shield_central_seen_nonces';
}
