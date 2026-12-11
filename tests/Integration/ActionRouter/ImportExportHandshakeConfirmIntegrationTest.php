<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ActionRouter;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginImportExport_HandshakeConfirm;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;
use PHPUnit\Framework\Attributes\DataProvider;

class ImportExportHandshakeConfirmIntegrationTest extends ShieldIntegrationTestCase {

	private array $optionsSnapshot = [];

	public function set_up() {
		parent::set_up();
		$this->optionsSnapshot = $this->snapshotSelectedOptions( [
			'importexport_handshake_expires_at',
			'import_id',
		] );
	}

	public function tear_down() {
		$this->restoreSelectedOptions( $this->optionsSnapshot );
		parent::tear_down();
	}

	#[DataProvider( 'provideConfirmations' )]
	public function test_answers_only_for_its_own_pull_while_it_runs( int $expiresIn, ?string $id, bool $confirmed ) :void {
		$this->requireController()->opts
			->optSet( 'importexport_handshake_expires_at', Services::Request()->ts() + $expiresIn )
			->optSet( 'import_id', 'local-import-id' )
			->store();

		$reply = $this->confirm( $id === null ? [] : [ 'id_hash' => PluginImportExport_HandshakeConfirm::IdHash( $id ) ] );

		if ( $confirmed ) {
			$this->assertTrue( $reply[ 'terminated' ] );
			$this->assertSame( [ 'success' => true ], \json_decode( $reply[ 'output' ], true ) );
		}
		else {
			// Nothing is sent and the request carries on, so the site shows its ordinary page.
			$this->assertFalse( $reply[ 'terminated' ] );
			$this->assertSame( '', $reply[ 'output' ] );
		}
	}

	public static function provideConfirmations() :array {
		return [
			'pull running, own ID'          => [ 600, 'local-import-id', true ],
			'pull running, no ID sent'      => [ 600, null, true ],
			'pull running, another ID'      => [ 600, 'other-import-id', false ],
			'no pull running, own ID'       => [ -1, 'local-import-id', false ],
			'no pull running, no ID sent'   => [ -1, null, false ],
		];
	}

	/**
	 * @return array{terminated:bool,output:string}
	 */
	private function confirm( array $data ) :array {
		$action = new PluginImportExport_HandshakeConfirm( $data );
		$method = new \ReflectionMethod( $action, 'exec' );
		$method->setAccessible( true );
		$terminated = false;
		$ajaxFilter = '__return_true';
		$dieFilter = static fn() => static function () :void {
			throw new ImportExportHandshakeConfirmWpDieException();
		};
		\add_filter( 'wp_doing_ajax', $ajaxFilter );
		\add_filter( 'wp_die_ajax_handler', $dieFilter );
		\ob_start();
		try {
			$method->invoke( $action );
		}
		catch ( ImportExportHandshakeConfirmWpDieException $e ) {
			$terminated = true;
		}
		finally {
			\remove_filter( 'wp_die_ajax_handler', $dieFilter );
			\remove_filter( 'wp_doing_ajax', $ajaxFilter );
			$output = (string)\ob_get_clean();
		}

		return [
			'terminated' => $terminated,
			'output'     => $output,
		];
	}
}

class ImportExportHandshakeConfirmWpDieException extends \Error {
}
