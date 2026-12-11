<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules\Admin;

/**
 * The Fix button for a blocked request, which opens its fix drawer by the activity log row ID. Once the site has done
 * something about the place it was blocked in, the button is that state instead.
 */
final class FixButton {

	public static function forPlace( string $state, int $logId ) :string {
		$badges = self::badges();
		if ( isset( $badges[ $state ] ) ) {
			return \sprintf( '<span class="badge text-bg-success fwr-row-state">%s</span>', esc_html( $badges[ $state ] ) );
		}
		return \sprintf( '<button type="button" class="btn btn-sm btn-light action scan-results-row-action scan-results-row-action--repair" data-fwr-fix="%d"><i class="bi bi-wrench-adjustable" aria-hidden="true"></i> %s</button>',
			$logId,
			esc_html__( 'Fix', 'wp-simple-firewall' )
		);
	}

	/**
	 * @return array<string, string> place state => what the row shows
	 */
	public static function badges() :array {
		return [
			PlaceState::ALLOWED => __( 'Whitelisted', 'wp-simple-firewall' ),
			PlaceState::LOG     => __( 'Set to Log', 'wp-simple-firewall' ),
			PlaceState::OFF     => __( 'Turned off', 'wp-simple-firewall' ),
		];
	}
}
