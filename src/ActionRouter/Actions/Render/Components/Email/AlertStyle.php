<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Email;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\AlertPreferences;
use FernleafSystems\Wordpress\Services\Services;

class AlertStyle {

	private const COLOURS = [
		'essential'     => [ 'accent' => '#c62f3e', 'ink' => '#c62f3e', 'background' => '#fdeaec', 'button' => '#c62f3e', 'button_text' => '#ffffff' ],
		'recommended'   => [ 'accent' => '#edb41d', 'ink' => '#946200', 'background' => '#fef6e6', 'button' => '#edb41d', 'button_text' => '#302506' ],
		'comprehensive' => [ 'accent' => '#0ea8c7', 'ink' => '#0a58ca', 'background' => '#e7f7fb', 'button' => '#0a58ca', 'button_text' => '#ffffff' ],
		'blocked'       => [ 'accent' => '#008000', 'ink' => '#006400', 'background' => '#e6f5e6', 'button' => '#008000', 'button_text' => '#ffffff' ],
	];

	public static function siteName( string $homeUrl ) :string {
		return (string)\preg_replace( '#^https?://#i', '', \rtrim( $homeUrl, '/' ) );
	}

	public static function timestamp( ?int $time = null ) :string {
		$wp = Services::WpGeneral();
		return (string)wp_date( $wp->getDateFormat().' '.$wp->getTimeFormat().' T', $time );
	}

	/** @return array{accent:string,ink:string,background:string,button:string,button_text:string} */
	public static function forOption( string $option ) :array {
		if ( $option === 'instant_alert_firewall_block' ) {
			return self::COLOURS[ 'blocked' ];
		}
		foreach ( AlertPreferences::GROUPS as $group => $keys ) {
			if ( \in_array( $option, $keys, true ) ) {
				return self::COLOURS[ $group ];
			}
		}
		return self::COLOURS[ 'comprehensive' ];
	}
}
