<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class FileEditingBlock extends Base {

	public function title() :string {
		return __( 'Restrict WP File Editing', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Restrict the ability to edit files from within the WordPress admin area.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		return [
			'action' => __( 'Turn off file editing in the WordPress dashboard', 'wp-simple-firewall' ),
			'why'    => __( 'WordPress lets administrators edit plugin and theme code from the dashboard. Anyone who gets into an administrator account could use it to add malicious code to this site.', 'wp-simple-firewall' ),
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function status() :array {
		$status = parent::status();

		if ( self::con()->opts->optIs( 'disable_file_editing', 'Y' ) ) {
			$status[ 'level' ] = EnumEnabledStatus::GOOD;
		}
		else {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = __( "It's possible to edit files from within the WordPress admin area.", 'wp-simple-firewall' );
		}

		return $status;
	}
}
