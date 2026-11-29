<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Common;

/**
 * How a Configure topic rates itself. Only two levels are called out, and sparingly: BAD is Critical, kept for
 * Shield's core protections being off; OKAY is Important, a real weakness worth deciding on. OFF is a protection
 * that isn't in effect but isn't called out: tuning, extras, and what another topic already says. NEUTRAL has
 * nothing to rate.
 */
class EnumEnabledStatus {

	public const BAD = 'bad';
	public const GOOD = 'good';
	public const OKAY = 'okay';
	public const OFF = 'off';
	public const NEUTRAL = 'neutral';
	public const NEUTRAL_ENABLED = 'neutral_enabled';

	/**
	 * Whether the level is called out: Critical or Important, shown as critical or warning. Anything else has
	 * nothing to raise.
	 * @return 'good'|'warning'|'critical'
	 */
	public static function toSeverity( string $enabledStatus, string $defaultSeverity = 'good' ) :string {
		$defaultSeverity = \in_array( $defaultSeverity, [ 'good', 'warning', 'critical' ], true )
			? $defaultSeverity
			: 'good';

		switch ( \strtolower( \trim( $enabledStatus ) ) ) {
			case self::BAD:
				return 'critical';

			case self::OKAY:
				return 'warning';

			case self::GOOD:
			case self::OFF:
			case self::NEUTRAL:
			case self::NEUTRAL_ENABLED:
				return 'good';

			default:
				return $defaultSeverity;
		}
	}
}
