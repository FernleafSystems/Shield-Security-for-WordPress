<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles\{
	EnvelopeVerifier,
	SignedFileRefused,
	TrustedKeys
};
use FernleafSystems\Wordpress\Services\Services;

/**
 * Proves this host can check rule set signatures before any downloaded set is used: a known message, signed by a key
 * used for nothing else, must verify through the same code path as a real rule set. The result is kept for a day
 * and checked again whenever Shield's version changes.
 */
class SelfTest {

	use PluginControllerConsumer;

	private const KEY = [
		'keyId'     => '5745e60ced32f3a6',
		'epoch'     => 1,
		'publicKey' => 'FBI6T8uJOeTBfpNiQmfBalHH/MDoQpa8Jmlj7TaR/Ic=',
	];

	private const ENVELOPE = '{"format":"orle-fw-signed\/1","keyId":"5745e60ced32f3a6","context":"selftest","payload":"c2hpZWxkLWZpcmV3YWxsLXNlbGZ0ZXN0","signature":"vUUv4bi78lVxDitY\/2qbNMYndj4UIFOUIjKjlHDPV4HGIxe5uhr0XOCMQhWlCc8VL9nK9XNj91h0DR3y0sfHAQ=="}';

	private const PAYLOAD = 'shield-firewall-selftest';

	public function passes() :bool {
		$state = self::con()->opts->optGet( 'fw_rules_state' );
		$last = $state[ 'selftest' ] ?? null;
		$now = Services::Request()->ts();
		$version = self::con()->cfg->version();

		if ( $last === null || $last[ 'version' ] !== $version || $now - $last[ 'at' ] > \DAY_IN_SECONDS ) {
			$last = [
				'ok'      => self::run(),
				'at'      => $now,
				'version' => $version,
			];
			$state[ 'selftest' ] = $last;
			self::con()->opts->optSet( 'fw_rules_state', $state )->store();
		}
		return $last[ 'ok' ];
	}

	public static function run() :bool {
		try {
			$verified = ( new EnvelopeVerifier( new TrustedKeys( [ self::KEY ] ), Schema::FORMAT, 'selftest', 1024 ) )
				->verify( self::ENVELOPE );
			return $verified->payload === self::PAYLOAD;
		}
		catch ( SignedFileRefused|\InvalidArgumentException $e ) {
			return false;
		}
	}
}
