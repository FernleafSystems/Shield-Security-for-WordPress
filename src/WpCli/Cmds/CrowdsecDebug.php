<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\WpCli\Cmds;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Decisions\ImportDecisions;

/**
 * Internal debug command - not included in public WP-CLI documentation.
 * This command is for development/debugging purposes only.
 */
class CrowdsecDebug extends CrowdsecBase {

	protected function cmdParts() :array {
		return [ 'debug' ];
	}

	protected function cmdShortDescription() :string {
		return 'Import CrowdSec decisions.';
	}

	public function runCmd() :void {
		( new ImportDecisions() )->runImport();
	}
}
