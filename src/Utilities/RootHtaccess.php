<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Utilities;

use FernleafSystems\Utilities\Logic\ExecOnce;
use FernleafSystems\Wordpress\Plugin\Shield\Crons\PluginCronsConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;
use FernleafSystems\Wordpress\Services\Utilities\URL;

class RootHtaccess {

	use ExecOnce;
	use PluginControllerConsumer;
	use PluginCronsConsumer;

	/**
	 * Only the daily cron does anything, so other requests skip reading the transient.
	 */
	protected function canRun() :bool {
		return Services::WpGeneral()->isCron()
			   && empty( Transient::Get( $this->checkedKey() ) );
	}

	protected function run() {
		$this->setupCronHooks();
	}

	public function runDailyCron() {
		Transient::Set( $this->checkedKey(), 1, DAY_IN_SECONDS );

		$hadFile = (bool)Services::WpFs()->exists( $this->getPathToHtaccess() );
		$couldAccess = $this->testCanAccessURL();

		if ( $hadFile && !$couldAccess ) {
			$this->deleteHtaccess();
		}
		elseif ( $couldAccess && ( !$hadFile || !$this->isHtaccessCurrent() ) ) {
			// Create the file and test you can access it. If not, delete it again.
			if ( $this->createHtaccess() && !$this->testCanAccessURL() ) {
				$this->deleteHtaccess();
			}
		}
	}

	private function checkedKey() :string {
		return self::con()->prefix( \hash( 'md5', __FILE__ ) );
	}

	private function testCanAccessURL() :bool {
		$httpReq = Services::HttpRequest();
		return $httpReq->get( $this->getTestURL() ) && $httpReq->lastResponse->getCode() < 400;
	}

	private function getTestURL() :string {
		return URL::Build( self::con()->urls->forDistJS( 'main' ), [ 'rand' => wp_rand( 1000, 9999 ) ] );
	}

	private function getPathToHtaccess() :string {
		return path_join( self::con()->getRootDir(), '.htaccess' );
	}

	private function deleteHtaccess() {
		Services::WpFs()->deleteFile( $this->getPathToHtaccess() );
	}

	private function isHtaccessCurrent() :bool {
		$content = Services::WpFs()->getFileContent( $this->getPathToHtaccess() );
		return \is_string( $content ) && \hash_equals(
			\hash( 'sha256', $this->getHtaccessContent() ),
			\hash( 'sha256', $content )
		);
	}

	private function createHtaccess() :bool {
		return Services::WpFs()->putFileContent(
			$this->getPathToHtaccess(),
			$this->getHtaccessContent()
		);
	}

	private function getHtaccessContent() :string {
		return \implode( "\n", [
			'Order Allow,Deny',
			'<FilesMatch "^.*\.(zip|archive|sqlite3|css|js|png|jpg|svg|woff|woff2)$" >',
			' Allow from all',
			'</FilesMatch>',
		] );
	}
}
