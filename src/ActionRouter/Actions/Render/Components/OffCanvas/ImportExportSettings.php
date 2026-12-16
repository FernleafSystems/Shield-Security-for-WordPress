<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\ImportExport\ProfileOptionsForm;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Traits\SecurityAdminRequired;

class ImportExportSettings extends OffCanvasBase {

	use SecurityAdminRequired;

	public const SLUG = 'offcanvas_import_export_settings';

	protected function buildCanvasTitle() :string {
		return $this->isLocal()
			? __( 'Sync exclusions for this site', 'wp-simple-firewall' )
			: __( 'Configure sync profile', 'wp-simple-firewall' );
	}

	protected function buildCanvasBody() :string {
		if ( !self::con()->comps->import_export->isSyncEnabled() ) {
			return esc_html__( 'These transfer settings are unavailable on this site.', 'wp-simple-firewall' );
		}
		return self::con()->action_router->render( ProfileOptionsForm::class, [
			'local_exclusions' => $this->isLocal(),
		] );
	}

	private function isLocal() :bool {
		return $this->fields()->string( 'editor', '' ) === 'exclusions';
	}
}
