<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Utility\ExternalEntryGuard;

class PluginImportExport_UpdateNotified extends PluginImportExport_Base {

	public const SLUG = 'importexport_updatenotified';

	public static function ExternalAccess() :array {
		return [
			ExternalEntryGuard::ENTRY_ORDINARY => ExternalEntryGuard::PROOF_NONE,
		];
	}

	/**
	 * Only a site that pulls from a master answers, once the pull is scheduled, and the answer is sent at once rather
	 * than after the site has built its home page. Any other site shows its ordinary page, so a ping tells no one
	 * which plugins a site runs or how they're set up.
	 */
	protected function exec() {
		if ( self::con()->comps->import_export->runOptionsUpdateNotified() ) {
			\wp_send_json( [] );
		}
	}
}
