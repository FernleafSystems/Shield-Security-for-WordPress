<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Merlin\Steps;

use FernleafSystems\Wordpress\Plugin\Shield\Profiles\ProtectionLevelPicker;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Response;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;

class ApplySecurityProfile extends Base {

	public const SLUG = 'apply_security_profile';

	public function processStepFormSubmit( array $form ) :Response {
		$resp = parent::processStepFormSubmit( $form );
		$con = self::con();

		$level = \strtolower( $form[ 'security_profile' ] ?? '' );
		if ( empty( $level ) ) {
			// Nothing was chosen, so there's nothing to apply: saying it was done would be untrue.
			$resp->success = false;
			$resp->message = $resp->error = __( 'Choose a protection level to apply, or skip this step.', 'wp-simple-firewall' );
		}
		else {
			try {
				$con->comps->security_profiles->applyLevel( $level );
				$resp->success = true;
				/* translators: %s: name of a protection level */
				$resp->message = sprintf( __( 'Protection level %s applied.', 'wp-simple-firewall' ), $con->comps->security_profiles->meta( $level )[ 'title' ] );
				// A level changes many settings, so Configure opens again on its tab to show them all.
				if ( ( $form[ 'picker_place' ] ?? '' ) === ProtectionLevelPicker::PLACE_CONFIGURE ) {
					$resp->addData( 'page_reload', true )
						 ->addData( 'redirect_url', $con->plugin_urls->protectionLevel() );
				}
			}
			catch ( \Exception $e ) {
				ErrorLog::write( $e->getMessage() );
				$resp->success = false;
				$resp->message = $resp->error = __( 'An unsupported profile was selected', 'wp-simple-firewall' );
			}
		}
		return $resp;
	}

	public function getName() :string {
		return __( 'Security Profile', 'wp-simple-firewall' );
	}

	/**
	 * The recommended level starts chosen, as long as it would make nothing on this site less strict.
	 */
	protected function getStepRenderData() :array {
		$picker = ( new ProtectionLevelPicker() )->build( ProtectionLevelPicker::PLACE_SETUP );
		$picker[ 'strings' ] = \array_merge( $picker[ 'strings' ], [
			'step_title' => __( 'Choose A Protection Level', 'wp-simple-firewall' ),
			'intro'      => __( 'A level sets many options at once. Nothing changes until you apply it, and you can adjust any setting later in Configure.', 'wp-simple-firewall' ),
		] );
		return $picker;
	}
}
