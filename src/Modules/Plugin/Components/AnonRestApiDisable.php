<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Components;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

class AnonRestApiDisable {

	use ExecOnce;
	use PluginControllerConsumer;

	protected function canRun() :bool {
		return self::con()->opts->optIs( 'disable_anonymous_restapi', 'Y' );
	}

	protected function run() {
		add_action( 'init', function () {
			add_filter( 'rest_authentication_errors', [ $this, 'disableAnonymousRestApi' ], 99 );
		} );
	}

	/**
	 * Understand that if $mStatus is null, no check has been made. If true, something has
	 * authenticated the request, and if WP_Error, then an error is already present.
	 *
	 * The logged-in check must happen here, not earlier: WordPress only accepts an Application Password
	 * once it is serving a REST request, so until then such a request looks anonymous.
	 * @param \WP_Error|true|null $mStatus
	 * @return \WP_Error|true|null
	 */
	public function disableAnonymousRestApi( $mStatus ) {

		$namespace = Services::Rest()->getNamespace();
		if ( !empty( $namespace ) && $mStatus !== true && !is_wp_error( $mStatus )
			 && !Services::WpUsers()->isUserLoggedIn() ) {
			$con = self::con();

			$exclusions = $con->comps->opts_lookup->getAnonymousRestApiExclusions();

			if ( !\in_array( $namespace, $exclusions ) ) {
				$mStatus = new \WP_Error(
					'shield_block_anon_restapi',
					apply_filters( 'shield/anonymous_rest_api/disabled_message',
						/* translators: %s: plugin name */
						sprintf( __( 'Anonymous access to the WordPress REST API has been restricted by %s.', 'wp-simple-firewall' ), $con->labels->Name ),
						$namespace
					),
					[ 'status' => rest_authorization_required_code() ]
				);

				$con->comps->events->fireEvent(
					'block_anonymous_restapi',
					[ 'audit_params' => [ 'namespace' => $namespace ] ]
				);
			}
		}

		return $mStatus;
	}
}
