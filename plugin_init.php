<?php

use FernleafSystems\Wordpress\Plugin\Shield\Controller;
use FernleafSystems\Wordpress\Services\Services;

if ( !\defined( 'ABSPATH' ) ) { exit(); }

/** @var string $rootFile */
global $oICWP_Wpsf;
if ( isset( $oICWP_Wpsf ) || empty( $rootFile ) ) {
	return;
}

class ICWP_WPSF_Shield_Security {

	private static ?ICWP_WPSF_Shield_Security $oInstance = null;

	private Controller\Controller $con;

	private function __construct( Controller\Controller $controller ) {
		$this->con = $controller;
	}

	/**
	 * @throws \Exception
	 */
	public function start() {
		$this->con->boot();
	}

	public function getController() :Controller\Controller {
		return Controller\Controller::GetInstance();
	}

	/**
	 * @throws \Exception
	 */
	public static function GetInstance( ?Controller\Controller $con = null ) :\ICWP_WPSF_Shield_Security {
		if ( \is_null( self::$oInstance ) ) {
			if ( !$con instanceof Controller\Controller ) {
				throw new \Exception( 'Trying to create a Shield Plugin instance without a valid Controller' );
			}
			self::$oInstance = new self( $con );
		}
		return self::$oInstance;
	}
}

Services::GetInstance();

try {
	$oICWP_Wpsf_Controller = Controller\Controller::GetInstance( $rootFile ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Not a global: plugin_init.php is required from inside icwp_wpsf_init().
	$oICWP_Wpsf = ICWP_WPSF_Shield_Security::GetInstance( $oICWP_Wpsf_Controller ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Long-standing global that stops the plugin loading twice; icwp is Shield's own prefix.
	$oICWP_Wpsf->start();
}
catch ( Controller\Exceptions\VersionMismatchException $e ) {
	add_action( 'admin_notices', function () {
		echo sprintf( '<div class="notice error"><p>%s</p></div>',
			'Shield Security: There appears to be a configuration issue - please reinstall the Shield Security plugin.' );
	} );
}
catch ( Controller\Exceptions\PluginConfigInvalidException $e ) {
	add_action( 'admin_notices', function () use ( $e ) {
		echo sprintf( '<div class="notice error"><p>%s</p><p>%s</p></div>',
			'Shield Security: Could not load the plugin modules configuration. Please refresh and if the problem persists, please reinstall the Shield plugin.',
			esc_html( $e->getMessage() )
		);
	} );
}
catch ( \Exception $e ) {
	// Direct calls, not the ErrorLog helper: after a failed upgrade, Shield's own classes may be missing.
	// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Last-resort report that the plugin failed to load.
	try {
		if ( function_exists( 'error_log' ) ) {
			@error_log( 'Perhaps due to a failed upgrade, the Shield plugin failed to load certain component(s) - you should remove the plugin and reinstall.' );
			@error_log( $e->getMessage() );
		}
	}
	catch ( \Throwable $loggingFailure ) {
		// A failed report must not take down WordPress.
	}
	// phpcs:enable WordPress.PHP.DevelopmentFunctions.error_log_error_log
}
