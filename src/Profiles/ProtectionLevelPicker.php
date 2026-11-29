<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Profiles;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * The protection level picker, wherever it's shown: the setup guide's step and Configure's Protection level tab.
 * Each level is shown with what it would change on this site, so choosing one is a comparison of the site as it is
 * with the site as it would be, rather than of one level's list against another's.
 */
class ProtectionLevelPicker {

	use PluginControllerConsumer;

	/**
	 * The setup guide's step (and the welcome wizard, which shares it).
	 */
	public const PLACE_SETUP = 'setup';

	/**
	 * Configure's Protection level tab.
	 */
	public const PLACE_CONFIGURE = 'configure';

	/**
	 * @param string $place where the picker is shown, sent with the form so applying a level can reply to suit it.
	 *                      Setup puts a level forward, with the recommended level chosen, but only while it would make
	 *                      nothing on this site less strict: a level that loosens what the site already has is never
	 *                      the one put forward, so then nothing starts chosen. Configure shows the site as it is.
	 */
	public function build( string $place ) :array {
		$profiles = self::con()->comps->security_profiles;

		$levels = [];
		foreach ( Levels::Enum() as $level ) {
			$comparison = ( new CompareLevelWithCurrent() )->build( $level );
			$changes = $comparison[ 'stricter' ] + $comparison[ 'looser' ];
			$title = $profiles->meta( $level )[ 'title' ];
			$levels[ $level ] = [
				'key'         => $level,
				'title'       => $title,
				'subtitle'    => $profiles->meta( $level )[ 'subtitle' ],
				'changes'     => $changes,
				'comparison'  => $comparison,
				'strings'     => [
					'changes'  => $changes === 0
						? __( 'Matches your site now', 'wp-simple-firewall' )
						/* translators: %s: number of settings */
						: sprintf( _n( '%s setting changes', '%s settings change', $changes, 'wp-simple-firewall' ), $changes ),
					// Said on the level's own card, so a level that loosens the site is plain before it's chosen.
					'loosens'  => $comparison[ 'looser' ] === 0 ? ''
						/* translators: %s: number of settings */
						: sprintf( _n( 'Makes %s setting less strict', 'Makes %s settings less strict', $comparison[ 'looser' ], 'wp-simple-firewall' ), $comparison[ 'looser' ] ),
					/* translators: %s: name of a protection level */
					'compared' => sprintf( __( '%s compared with your site now', 'wp-simple-firewall' ), $title ),
					'apply'    => $changes === 0
						? __( 'Keep my settings as they are', 'wp-simple-firewall' )
						: sprintf(
						/* translators: %1$s: name of a protection level, %2$s: "5 changes" */
							__( 'Apply %1$s (%2$s)', 'wp-simple-firewall' ),
							$title,
							/* translators: %s: number of changes */
							sprintf( _n( '%s change', '%s changes', $changes, 'wp-simple-firewall' ), $changes )
						),
				],
			];
		}

		return [
			'strings' => [
				'levels_label'   => __( 'Protection level', 'wp-simple-firewall' ),
				'recommended'    => __( 'Recommended to get started', 'wp-simple-firewall' ),
				'choose_first'   => __( 'Choose a level to apply', 'wp-simple-firewall' ),
				/* translators: %s: number of settings */
				'stricter'       => __( '%s stricter', 'wp-simple-firewall' ),
				/* translators: %s: number of settings */
				'looser'         => __( '%s less strict', 'wp-simple-firewall' ),
				/* translators: %s: number of settings */
				'unchanged'      => __( '%s unchanged', 'wp-simple-firewall' ),
				'show_unchanged' => __( 'Show or hide the settings that stay the same', 'wp-simple-firewall' ),
				'col_setting'    => __( 'Setting', 'wp-simple-firewall' ),
				'col_now'        => __( 'Current', 'wp-simple-firewall' ),
				'col_after'      => __( 'New', 'wp-simple-firewall' ),
				// How each row's change reads, by the change the comparison gives it.
				'change_labels'  => [
					'stricter'    => __( 'Stricter', 'wp-simple-firewall' ),
					'looser'      => __( 'Less strict', 'wp-simple-firewall' ),
					'same'        => __( 'No change', 'wp-simple-firewall' ),
					'unavailable' => __( 'Not on your plan', 'wp-simple-firewall' ),
				],
				'all_match'      => __( 'Your site already matches this level.', 'wp-simple-firewall' ),
			],
			'vars'    => [
				'levels'      => $levels,
				'recommended' => $place === self::PLACE_SETUP && $levels[ Levels::MEDIUM ][ 'comparison' ][ 'looser' ] === 0 ? Levels::MEDIUM : '',
				'place'       => $place,
			],
		];
	}
}
