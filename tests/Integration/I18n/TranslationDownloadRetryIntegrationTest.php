<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\I18n;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\I18n\LoadTextDomain;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\I18n\TranslationDownloadController;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Utilities\IsExcludedPhpTranslationFile;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;
use FernleafSystems\Wordpress\Services\Services;

class TranslationDownloadRetryIntegrationTest extends ShieldIntegrationTestCase {

	public function set_up() {
		parent::set_up();
		$this->resetTranslationConfig();
	}

	public function tear_down() {
		$this->resetTranslationConfig();
		parent::tear_down();
	}

	private function resetTranslationConfig() :void {
		$controller = $this->controller();
		$this->addCfg( $controller, 'queue', [] );
		$this->addCfg( $controller, 'locales', [] );
		$this->addCfg( $controller, 'last_fetch_at', 0 );
		$this->addCfg( $controller, 'last_download_at', 0 );
		$this->addCfg( $controller, 'last_download_failed', false );
	}

	private function controller() :TranslationDownloadController {
		$controller = $this->requireController()->comps->translation_downloads;
		$this->assertInstanceOf( TranslationDownloadController::class, $controller );
		return $controller;
	}

	/**
	 * @return mixed
	 */
	private function callPrivateMethod( TranslationDownloadController $controller, string $method, array $args = [] ) {
		$reflection = new \ReflectionClass( $controller );
		$m = $reflection->getMethod( $method );
		$m->setAccessible( true );
		return $m->invokeArgs( $controller, $args );
	}

	private function addCfg( TranslationDownloadController $controller, string $key, $value ) :void {
		$this->callPrivateMethod( $controller, 'addCfg', [ [ $key => $value ] ] );
	}

	private function listCacheTtl() :int {
		return (int)( ( $this->requireController()->cfg->translations[ 'list_cache_hours' ] ?? 24 )*\HOUR_IN_SECONDS );
	}

	private function clearLocalesLookupCron() :string {
		$hook = $this->requireController()->prefix( 'adhoc_locales_check' );
		wp_clear_scheduled_hook( $hook );
		return $hook;
	}

	private function seedQueueConfig(
		TranslationDownloadController $controller,
		string $locale,
		string $hash,
		int $lastFetchAt
	) :void {
		$this->addCfg( $controller, 'locales', [
			$locale => [
				'hash'      => $hash,
				'hash_type' => 'sha256',
			],
		] );
		$this->addCfg( $controller, 'queue', [ $locale ] );
		$this->addCfg( $controller, 'last_fetch_at', $lastFetchAt );
		$this->addCfg( $controller, 'last_download_at', 0 );
	}

	private function ensureLocaleCachePathAvailable( TranslationDownloadController $controller, string $locale ) :string {
		$path = (string)$this->callPrivateMethod( $controller, 'buildMoFilePath', [ $locale ] );
		if ( empty( $path ) ) {
			$this->markTestSkipped( 'Translation cache path is not available in this integration environment.' );
		}
		return $path;
	}

	private function clearLocaleMoFile( string $path ) :void {
		foreach ( [ $path, $this->phpPath( $path ) ] as $file ) {
			if ( Services::WpFs()->exists( $file ) ) {
				Services::WpFs()->deleteFile( $file );
			}
		}
	}

	private function phpPath( string $moPath ) :string {
		return \substr_replace( $moPath, '.l10n.php', -\strlen( '.mo' ) );
	}

	private function buildRealMoContent( string $original, string $translation ) :string {
		$mo = new \MO();
		$mo->add_entry( new \Translation_Entry( [ 'singular' => $original, 'translations' => [ $translation ] ] ) );
		return $mo->export();
	}

	private function httpResponse( string $body ) :array {
		return [
			'headers'  => [],
			'body'     => $body,
			'response' => [ 'code' => 200, 'message' => 'OK' ],
			'cookies'  => [],
			'filename' => null,
		];
	}

	private function buildValidMoContent( string $payload ) :string {
		return \pack( 'N', 0x950412de ).$payload.\str_repeat( "\x00", 20 );
	}

	private function buildLittleEndianMoContent( string $payload ) :string {
		return \pack( 'V', 0x950412de ).$payload.\str_repeat( "\x00", 20 );
	}

	public function testHashMismatchRefreshesMetadataOnceAndRetrySucceeds() :void {
		$controller = $this->controller();
		$locale = 'es_ES';

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );

		$moContent = $this->buildValidMoContent( 'retry-success' );
		$freshHash = \hash( 'sha256', $moContent );
		$staleHash = \hash( 'sha256', 'stale-hash-value' );
		$this->seedQueueConfig( $controller, $locale, $staleHash, \time() - 3700 );

		$listCalls = 0;
		$downloadCalls = 0;

		$httpStub = function ( $pre, $args, $url ) use ( &$listCalls, &$downloadCalls, $locale, $freshHash, $moContent ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				$listCalls++;
				return $this->httpResponse( (string)\wp_json_encode( [
					'error_code' => 0,
					'locales'    => [
						$locale => [
							'hash'      => $freshHash,
							'hash_type' => 'sha256',
						],
					],
				] ) );
			}
			if ( \str_contains( $url, '/translations/download' ) ) {
				$downloadCalls++;
				return $this->httpResponse( $moContent );
			}
			return $pre;
		};

		$this->captureShieldEvents();
		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->processQueue( true );
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
		}

		$this->assertSame( 1, $listCalls, 'Metadata should be force-refreshed once after hash mismatch.' );
		$this->assertSame( 2, $downloadCalls, 'Download should run initial attempt plus one retry.' );

		$downloaded = $this->getCapturedEventsByKey( 'translation_downloaded' );
		$failed = $this->getCapturedEventsByKey( 'translation_download_failed' );
		$this->assertCount( 1, $downloaded );
		$this->assertCount( 0, $failed );
		$this->assertSame( $locale, $downloaded[ 0 ][ 'meta' ][ 'audit_params' ][ 'locale' ] ?? '' );

		$savedPath = $controller->getLocaleMoFilePath( $locale );
		$this->assertNotNull( $savedPath );
		$this->assertFileExists( (string)$savedPath );
		$this->assertSame( $freshHash, \hash_file( 'sha256', (string)$savedPath ) );
	}

	public function testHashMismatchFailsWithoutRefreshWhenGuardBlocks() :void {
		$controller = $this->controller();
		$locale = 'es_ES';

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );

		$moContent = $this->buildValidMoContent( 'guard-blocks' );
		$staleHash = \hash( 'sha256', 'guard-blocks-stale-hash' );
		$this->seedQueueConfig( $controller, $locale, $staleHash, \time() - 300 );

		$listCalls = 0;
		$downloadCalls = 0;

		$httpStub = function ( $pre, $args, $url ) use ( &$listCalls, &$downloadCalls, $moContent ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				$listCalls++;
				return $this->httpResponse( (string)\wp_json_encode( [ 'error_code' => 0, 'locales' => [] ] ) );
			}
			if ( \str_contains( $url, '/translations/download' ) ) {
				$downloadCalls++;
				return $this->httpResponse( $moContent );
			}
			return $pre;
		};

		$this->captureShieldEvents();
		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->processQueue( true );
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
		}

		$this->assertSame( 0, $listCalls, 'No metadata refresh should happen within 1-hour guard window.' );
		$this->assertSame( 1, $downloadCalls, 'Only the initial download attempt should run.' );

		$downloaded = $this->getCapturedEventsByKey( 'translation_downloaded' );
		$failed = $this->getCapturedEventsByKey( 'translation_download_failed' );
		$this->assertCount( 0, $downloaded );
		$this->assertCount( 1, $failed );
		$this->assertSame( 'hash_mismatch', $failed[ 0 ][ 'meta' ][ 'audit_params' ][ 'reason' ] ?? '' );
		$this->assertSame( [ $locale ], $controller->getQueue() );
	}

	public function testHashMismatchFailsWhenRefreshHasNoLocaleMeta() :void {
		$controller = $this->controller();
		$locale = 'es_ES';

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );

		$staleHash = \hash( 'sha256', 'missing-meta-stale-hash' );
		$this->seedQueueConfig( $controller, $locale, $staleHash, \time() - 3700 );

		$listCalls = 0;
		$downloadCalls = 0;

		$httpStub = function ( $pre, $args, $url ) use ( &$listCalls, &$downloadCalls ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				$listCalls++;
				return $this->httpResponse( (string)\wp_json_encode( [
					'error_code' => 0,
					'locales'    => [
						'fr_FR' => [
							'hash'      => 'abc',
							'hash_type' => 'sha256',
						],
					],
				] ) );
			}
			if ( \str_contains( $url, '/translations/download' ) ) {
				$downloadCalls++;
				return $this->httpResponse( $this->buildValidMoContent( 'missing-meta' ) );
			}
			return $pre;
		};

		$this->captureShieldEvents();
		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->processQueue( true );
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
		}

		$this->assertSame( 1, $listCalls, 'Metadata refresh should run once after hash mismatch.' );
		$this->assertSame( 1, $downloadCalls, 'Retry should not run if refreshed metadata is missing.' );

		$downloaded = $this->getCapturedEventsByKey( 'translation_downloaded' );
		$failed = $this->getCapturedEventsByKey( 'translation_download_failed' );
		$this->assertCount( 0, $downloaded );
		$this->assertCount( 1, $failed );
		$this->assertSame(
			'missing_locale_meta_after_hash_mismatch',
			$failed[ 0 ][ 'meta' ][ 'audit_params' ][ 'reason' ] ?? ''
		);
	}

	public function testHashMismatchFailsWhenRetryAfterMetadataRefreshStillMismatches() :void {
		$controller = $this->controller();
		$locale = 'es_ES';

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );

		$downloadedContent = $this->buildValidMoContent( 'retry-still-mismatches' );
		$freshHash = \hash( 'sha256', $this->buildValidMoContent( 'fresh-meta-points-elsewhere' ) );
		$staleHash = \hash( 'sha256', 'retry-failure-stale-hash' );
		$this->seedQueueConfig( $controller, $locale, $staleHash, \time() - 3700 );

		$listCalls = 0;
		$downloadCalls = 0;

		$httpStub = function ( $pre, $args, $url ) use ( &$listCalls, &$downloadCalls, $locale, $freshHash, $downloadedContent ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				$listCalls++;
				return $this->httpResponse( (string)\wp_json_encode( [
					'error_code' => 0,
					'locales'    => [
						$locale => [
							'hash'      => $freshHash,
							'hash_type' => 'sha256',
						],
					],
				] ) );
			}
			if ( \str_contains( $url, '/translations/download' ) ) {
				$downloadCalls++;
				return $this->httpResponse( $downloadedContent );
			}
			return $pre;
		};

		$this->captureShieldEvents();
		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->processQueue( true );
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
		}

		$this->assertSame( 1, $listCalls, 'Metadata refresh should run once after the first hash mismatch.' );
		$this->assertSame( 2, $downloadCalls, 'Download should run initial attempt plus one retry.' );

		$downloaded = $this->getCapturedEventsByKey( 'translation_downloaded' );
		$failed = $this->getCapturedEventsByKey( 'translation_download_failed' );
		$this->assertCount( 0, $downloaded );
		$this->assertCount( 1, $failed );
		$this->assertSame( 'hash_mismatch', $failed[ 0 ][ 'meta' ][ 'audit_params' ][ 'reason' ] ?? '' );
		$this->assertSame( [ $locale ], $controller->getQueue() );
	}

	public function testInvalidFileFailureDoesNotTriggerRefresh() :void {
		$controller = $this->controller();
		$locale = 'es_ES';

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );

		$validMoForExpectedHash = $this->buildValidMoContent( 'expected-hash' );
		$expectedHash = \hash( 'sha256', $validMoForExpectedHash );
		$this->seedQueueConfig( $controller, $locale, $expectedHash, \time() - 3700 );

		$listCalls = 0;
		$downloadCalls = 0;

		$httpStub = function ( $pre, $args, $url ) use ( &$listCalls, &$downloadCalls ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				$listCalls++;
				return $this->httpResponse( (string)\wp_json_encode( [ 'error_code' => 0, 'locales' => [] ] ) );
			}
			if ( \str_contains( $url, '/translations/download' ) ) {
				$downloadCalls++;
				return $this->httpResponse( 'invalid-not-mo-content' );
			}
			return $pre;
		};

		$this->captureShieldEvents();
		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->processQueue( true );
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
		}

		$this->assertSame( 0, $listCalls, 'Non-hash failures should not trigger metadata refresh.' );
		$this->assertSame( 1, $downloadCalls, 'Only one download attempt should run for invalid file failures.' );

		$downloaded = $this->getCapturedEventsByKey( 'translation_downloaded' );
		$failed = $this->getCapturedEventsByKey( 'translation_download_failed' );
		$this->assertCount( 0, $downloaded );
		$this->assertCount( 1, $failed );
		$this->assertSame( 'invalid_file', $failed[ 0 ][ 'meta' ][ 'audit_params' ][ 'reason' ] ?? '' );
	}

	public function testFailedDownloadWaitsSixHoursBeforeNextAttempt() :void {
		$controller = $this->controller();
		$locale = 'es_ES';
		$now = Services::Request()->ts();
		$hook = $this->requireController()->prefix( 'adhoc_locales_download' );

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );

		$moContent = $this->buildValidMoContent( 'after-backoff' );
		$this->seedQueueConfig( $controller, $locale, \hash( 'sha256', $moContent ), $now );

		$downloadCalls = 0;
		$serveValid = false;
		$httpStub = function ( $pre, $args, $url ) use ( &$downloadCalls, &$serveValid, $moContent ) {
			if ( \str_contains( $url, '/translations/download' ) ) {
				$downloadCalls++;
				return $this->httpResponse( $serveValid ? $moContent : 'invalid-not-mo-content' );
			}
			return $pre;
		};

		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->processQueue();
			$this->assertSame( 1, $downloadCalls );
			$this->assertSame( [ $locale ], $controller->getQueue(), 'A failed locale stays queued.' );

			wp_clear_scheduled_hook( $hook );
			$this->callPrivateMethod( $controller, 'scheduleCrons' );
			$this->assertSame( $now + 6*\HOUR_IN_SECONDS + 10, wp_next_scheduled( $hook ) );

			// Past the normal 10-minute cooldown, but a failure holds the next attempt back for 6 hours.
			$this->addCfg( $controller, 'last_download_at', $now - 601 );
			$controller->processQueue();
			$this->assertSame( 1, $downloadCalls, 'No retry 10 minutes after a failure.' );

			$serveValid = true;
			$this->addCfg( $controller, 'last_download_at', $now - 6*\HOUR_IN_SECONDS );
			$controller->processQueue();
			$this->assertSame( 2, $downloadCalls, 'Retried once 6 hours have passed.' );
			$this->assertSame( [], $controller->getQueue() );

			// After a success the normal 10-minute cooldown applies again.
			$this->clearLocaleMoFile( $path );
			$this->addCfg( $controller, 'queue', [ $locale ] );
			$this->addCfg( $controller, 'last_download_at', $now - 601 );
			$controller->processQueue();
			$this->assertSame( 3, $downloadCalls, 'A success restores the 10-minute cooldown.' );
		}
		finally {
			wp_clear_scheduled_hook( $hook );
			remove_filter( 'pre_http_request', $httpStub, 10 );
			$this->clearLocaleMoFile( $path );
		}
	}

	public function testLittleEndianMoFileIsAcceptedByDownloadFlow() :void {
		$controller = $this->controller();
		$locale = 'de_DE';

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );

		$moContent = $this->buildLittleEndianMoContent( 'little-endian' );
		$expectedHash = \hash( 'sha256', $moContent );
		$this->seedQueueConfig( $controller, $locale, $expectedHash, \time() );

		$listCalls = 0;
		$downloadCalls = 0;
		$httpStub = function ( $pre, $args, $url ) use ( &$listCalls, &$downloadCalls, $moContent ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				$listCalls++;
			}
			if ( \str_contains( $url, '/translations/download' ) ) {
				$downloadCalls++;
				return $this->httpResponse( $moContent );
			}
			return $pre;
		};

		$this->captureShieldEvents();
		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->processQueue( true );

			$this->assertSame( 0, $listCalls, 'Fresh cached locale metadata should be reused.' );
			$this->assertSame( 1, $downloadCalls );
			$this->assertSame( [], $controller->getQueue() );
			$this->assertSame( $expectedHash, \hash_file( 'sha256', (string)$controller->getLocaleMoFilePath( $locale ) ) );
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
			$this->clearLocaleMoFile( $path );
		}
	}

	public function testEmptyLocaleCacheFailureIsThrottledByLastFetchAt() :void {
		$controller = $this->controller();
		$this->addCfg( $controller, 'locales', [] );
		$this->addCfg( $controller, 'last_fetch_at', 0 );

		$listCalls = 0;

		$httpStub = function ( $pre, $args, $url ) use ( &$listCalls ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				$listCalls++;
				return $this->httpResponse( (string)\wp_json_encode( [
					'error_code' => 1,
					'locales'    => [],
				] ) );
			}
			return $pre;
		};

		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$firstResult = $this->callPrivateMethod( $controller, 'getAvailableLocales' );
			$lastFetchAt = $controller->cfg()[ 'last_fetch_at' ] ?? 0;
			$secondResult = $this->callPrivateMethod( $controller, 'getAvailableLocales' );
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
		}

		$this->assertSame( [], $firstResult );
		$this->assertSame( [], $secondResult );
		$this->assertSame( 1, $listCalls );
		$this->assertGreaterThan( 0, $lastFetchAt );
		$this->assertSame( $lastFetchAt, $controller->cfg()[ 'last_fetch_at' ] ?? 0 );
	}

	public function testRecentEmptyLocaleFetchAttemptDoesNotScheduleAdhocLookup() :void {
		$controller = $this->controller();
		$hook = $this->clearLocalesLookupCron();

		$this->addCfg( $controller, 'locales', [] );
		$this->addCfg( $controller, 'last_fetch_at', Services::Request()->ts() );

		try {
			$this->callPrivateMethod( $controller, 'scheduleCrons' );
			$this->assertFalse( wp_next_scheduled( $hook ) );
		}
		finally {
			wp_clear_scheduled_hook( $hook );
		}
	}

	public function testExpiredEmptyLocaleFetchAttemptSchedulesAdhocLookup() :void {
		$controller = $this->controller();
		$hook = $this->clearLocalesLookupCron();

		$this->addCfg( $controller, 'locales', [] );
		$this->addCfg( $controller, 'last_fetch_at', Services::Request()->ts() - $this->listCacheTtl() - 1 );

		try {
			$this->callPrivateMethod( $controller, 'scheduleCrons' );
			$this->assertNotFalse( wp_next_scheduled( $hook ) );
		}
		finally {
			wp_clear_scheduled_hook( $hook );
		}
	}

	public function testSuccessfulMetadataRefreshUpdatesCachedLocales() :void {
		$controller = $this->controller();
		$freshLocales = [
			'de_DE' => [
				'hash'      => 'fresh-hash',
				'hash_type' => 'sha256',
			],
		];
		$this->addCfg( $controller, 'locales', [] );
		$this->addCfg( $controller, 'last_fetch_at', 0 );

		$listCalls = 0;

		$httpStub = function ( $pre, $args, $url ) use ( &$listCalls, $freshLocales ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				$listCalls++;
				return $this->httpResponse( (string)\wp_json_encode( [
					'error_code' => 0,
					'locales'    => $freshLocales,
				] ) );
			}
			return $pre;
		};

		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$available = $this->callPrivateMethod( $controller, 'getAvailableLocales' );
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
		}

		$this->assertSame( 1, $listCalls );
		$this->assertSame( $freshLocales, $available );
		$this->assertSame( $freshLocales, $controller->getCachedLocales() );
		$this->assertGreaterThan( 0, $controller->cfg()[ 'last_fetch_at' ] ?? 0 );
	}

	public function testDailyRefreshQueuesStaleLocaleWithoutDownload() :void {
		$controller = $this->controller();
		$locale = 'de_DE';

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );
		Services::WpFs()->putFileContent( $path, 'daily-refresh-local-v1' );
		$this->addCfg( $controller, 'queue', [] );

		$listCalls = 0;
		$downloadCalls = 0;
		$remoteHash = \hash( 'sha256', 'daily-refresh-remote-v2' );

		$httpStub = function ( $pre, $args, $url ) use ( &$listCalls, &$downloadCalls, $locale, $remoteHash ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				$listCalls++;
				return $this->httpResponse( (string)\wp_json_encode( [
					'error_code' => 0,
					'locales'    => [
						$locale => [
							'hash'      => $remoteHash,
							'hash_type' => 'sha256',
						],
					],
				] ) );
			}
			if ( \str_contains( $url, '/translations/download' ) ) {
				$downloadCalls++;
			}
			return $pre;
		};

		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->queueStaleCachedLocalesForDownload();
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
			$this->clearLocaleMoFile( $path );
		}

		$this->assertSame( 1, $listCalls );
		$this->assertSame( 0, $downloadCalls );
		$this->assertContains( $locale, $controller->getQueue() );
	}

	public function testDailyRefreshSkipsMatchingHash() :void {
		$controller = $this->controller();
		$locale = 'fr_FR';

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );
		$content = 'daily-refresh-match';
		Services::WpFs()->putFileContent( $path, $content );
		$this->addCfg( $controller, 'queue', [] );

		$httpStub = function ( $pre, $args, $url ) use ( $locale, $content ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				return $this->httpResponse( (string)\wp_json_encode( [
					'error_code' => 0,
					'locales'    => [
						$locale => [
							'hash'      => \hash( 'sha256', $content ),
							'hash_type' => 'sha256',
						],
					],
				] ) );
			}
			return $pre;
		};

		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->queueStaleCachedLocalesForDownload();
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
			$this->clearLocaleMoFile( $path );
		}

		$this->assertNotContains( $locale, $controller->getQueue() );
	}

	public function testDailyRefreshSkipsMissingLocalFile() :void {
		$controller = $this->controller();
		$locale = 'es_ES';

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );
		$this->addCfg( $controller, 'queue', [] );

		$httpStub = function ( $pre, $args, $url ) use ( $locale ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				return $this->httpResponse( (string)\wp_json_encode( [
					'error_code' => 0,
					'locales'    => [
						$locale => [
							'hash'      => \hash( 'sha256', 'remote-only' ),
							'hash_type' => 'sha256',
						],
					],
				] ) );
			}
			return $pre;
		};

		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->queueStaleCachedLocalesForDownload();
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
		}

		$this->assertNotContains( $locale, $controller->getQueue() );
	}

	public function testDailyRefreshSkipsUnsupportedHashType() :void {
		$controller = $this->controller();
		$locale = 'nl_NL';

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );
		Services::WpFs()->putFileContent( $path, 'daily-refresh-local' );
		$this->addCfg( $controller, 'queue', [] );

		$httpStub = function ( $pre, $args, $url ) use ( $locale ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				return $this->httpResponse( (string)\wp_json_encode( [
					'error_code' => 0,
					'locales'    => [
						$locale => [
							'hash'      => \hash( 'sha256', 'daily-refresh-remote' ),
							'hash_type' => 'not-a-real-algo',
						],
					],
				] ) );
			}
			return $pre;
		};

		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->queueStaleCachedLocalesForDownload();
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
			$this->clearLocaleMoFile( $path );
		}

		$this->assertNotContains( $locale, $controller->getQueue() );
	}

	public function testDailyRefreshPreservesCacheAndQueueOnMetadataFailure() :void {
		$controller = $this->controller();
		$seededLocales = [
			'it_IT' => [ 'hash' => 'seeded-hash', 'hash_type' => 'sha256', ],
		];
		$seededQueue = [ 'it_IT' ];
		$seededLastFetchAt = Services::Request()->ts() - $this->listCacheTtl() - 1;
		$listCalls = 0;

		$this->addCfg( $controller, 'locales', $seededLocales );
		$this->addCfg( $controller, 'queue', $seededQueue );
		$this->addCfg( $controller, 'last_fetch_at', $seededLastFetchAt );

		$httpStub = function ( $pre, $args, $url ) use ( &$listCalls ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				$listCalls++;
				return $this->httpResponse( (string)\wp_json_encode( [
					'error_code' => 1,
					'locales'    => [],
				] ) );
			}
			return $pre;
		};

		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->queueStaleCachedLocalesForDownload();
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
		}

		$this->assertSame( 1, $listCalls );
		$this->assertSame( $seededLocales, $controller->getCachedLocales() );
		$this->assertSame( $seededQueue, $controller->getQueue() );
		$this->assertGreaterThan( $seededLastFetchAt, $controller->cfg()[ 'last_fetch_at' ] ?? 0 );
	}

	public function testDailyRefreshQueueDeduplicatesLocale() :void {
		$controller = $this->controller();
		$locale = 'pt_PT';

		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );
		Services::WpFs()->putFileContent( $path, 'daily-refresh-local' );
		$this->addCfg( $controller, 'queue', [ $locale ] );

		$httpStub = function ( $pre, $args, $url ) use ( $locale ) {
			if ( \str_contains( $url, '/translations/list' ) ) {
				return $this->httpResponse( (string)\wp_json_encode( [
					'error_code' => 0,
					'locales'    => [
						$locale => [
							'hash'      => \hash( 'sha256', 'daily-refresh-remote' ),
							'hash_type' => 'sha256',
						],
					],
				] ) );
			}
			return $pre;
		};

		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->queueStaleCachedLocalesForDownload();
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
			$this->clearLocaleMoFile( $path );
		}

		$count = \array_count_values( $controller->getQueue() )[ $locale ] ?? 0;
		$this->assertSame( 1, $count );
	}

	public function testDynamicMoLookupQueuesLanguageFallbackLocaleDeterministically() :void {
		$controller = $this->controller();
		$this->addCfg( $controller, 'queue', [] );
		$this->addCfg( $controller, 'locales', [
			'ar' => [
				'hash'      => \hash( 'sha256', 'ar-fallback-mo' ),
				'hash_type' => 'sha256',
			],
		] );

		$loader = new LoadTextDomain();
		$reflection = new \ReflectionClass( $loader );
		$findDynamicMo = $reflection->getMethod( 'findDynamicMo' );
		$findDynamicMo->setAccessible( true );

		try {
			$resolvedPath = $findDynamicMo->invoke( $loader, 'ar_EG' );
			$this->assertNull( $resolvedPath, 'No cached MO should resolve before download.' );
			$loader->queueLocalesForDownload();
		}
		finally {
			remove_action( 'shutdown', [ $loader, 'queueLocalesForDownload' ] );
		}

		$queue = $controller->getQueue();
		$this->assertContains( 'ar', $queue, 'Language fallback locale should be queued.' );
		$this->assertNotContains( 'ar_EG', $queue, 'Unavailable exact locale should not be queued.' );
	}

	public function testChoosingTranslationFileDefersQueueSaveToShutdown() :void {
		$controller = $this->controller();
		$con = $this->requireController();
		$domain = $con->getTextDomain();
		$this->addCfg( $controller, 'queue', [] );
		$this->addCfg( $controller, 'locales', [
			'en_GB' => [
				'hash'      => \hash( 'sha256', 'en-gb-mo' ),
				'hash_type' => 'sha256',
			],
		] );
		if ( $controller->getLocaleMoFilePath( 'en_GB' ) !== null ) {
			$this->markTestSkipped( 'A cached en_GB translation already exists in this environment.' );
		}

		$originalOverride = $con->opts->optGet( 'language_override' );
		$con->opts->optSet( 'language_override', 'en' );

		$loader = new LoadTextDomain();
		$stores = 0;
		$countStores = function () use ( &$stores ) :void {
			$stores++;
		};
		add_action( $con->prefix( 'after_pre_options_store' ), $countStores );
		try {
			$resolved = $loader->onLoadTextdomainMofile( WP_LANG_DIR.'/plugins/'.$domain.'-nl_NL.mo', $domain );

			$this->assertSame( '', $resolved, 'With no English file available, the override should load no file.' );
			$this->assertSame( 0, $stores, 'Choosing the file must not store options.' );
			$this->assertSame( [], $controller->getQueue(), 'The queue should not be saved while translations load.' );
			$this->assertNotFalse( has_action( 'shutdown', [ $loader, 'queueLocalesForDownload' ] ) );

			$loader->queueLocalesForDownload();
			$this->assertSame( [ 'en_GB' ], $controller->getQueue() );
		}
		finally {
			remove_action( $con->prefix( 'after_pre_options_store' ), $countStores );
			remove_action( 'shutdown', [ $loader, 'queueLocalesForDownload' ] );
			$con->opts->optSet( 'language_override', $originalOverride );
		}
	}

	public function testLocaleDownloadedLaterInRequestIsNotQueuedAgainAtShutdown() :void {
		$controller = $this->controller();
		$locale = 'ar';
		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );
		$this->addCfg( $controller, 'queue', [] );
		$this->addCfg( $controller, 'locales', [
			$locale => [
				'hash'      => \hash( 'sha256', 'ar-mo' ),
				'hash_type' => 'sha256',
			],
		] );

		$loader = new LoadTextDomain();
		$findDynamicMo = ( new \ReflectionClass( $loader ) )->getMethod( 'findDynamicMo' );
		$findDynamicMo->setAccessible( true );
		try {
			$this->assertNull( $findDynamicMo->invoke( $loader, 'ar_EG' ) );
			// The download cron runs later in the same request and installs the file.
			Services::WpFs()->putFileContent( $path, $this->buildValidMoContent( 'ar-mo' ) );
			$loader->queueLocalesForDownload();
		}
		finally {
			remove_action( 'shutdown', [ $loader, 'queueLocalesForDownload' ] );
			$this->clearLocaleMoFile( $path );
		}

		$this->assertSame( [], $controller->getQueue() );
	}
	public function testDownloadedTranslationIsAlsoWrittenAsPhpTranslationFile() :void {
		if ( !\class_exists( '\WP_Translation_File' ) ) {
			$this->markTestSkipped( 'WordPress before 6.5 has no PHP translation files.' );
		}
		$controller = $this->controller();
		$locale = 'de_DE';
		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );

		$moContent = $this->buildRealMoContent( 'Original', 'Übersetzt' );
		$this->seedQueueConfig( $controller, $locale, \hash( 'sha256', $moContent ), \time() );

		$httpStub = function ( $pre, $args, $url ) use ( &$moContent ) {
			return \str_contains( $url, '/translations/download' ) ? $this->httpResponse( $moContent ) : $pre;
		};
		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->processQueue( true );

			$phpPath = $this->phpPath( $path );
			$this->assertFileExists( $phpPath );
			$this->assertSame( 'Übersetzt', ( include $phpPath )[ 'messages' ][ 'Original' ] ?? null );
			$this->assertTrue( ( new IsExcludedPhpTranslationFile() )->check( $phpPath ), 'The malware scan must not flag it.' );

			// An updated translation replaces the file.
			$moContent = $this->buildRealMoContent( 'Original', 'Neu übersetzt' );
			$this->seedQueueConfig( $controller, $locale, \hash( 'sha256', $moContent ), \time() );
			$controller->processQueue( true );
			$this->assertSame( 'Neu übersetzt', ( include $phpPath )[ 'messages' ][ 'Original' ] ?? null );
			$this->assertFileDoesNotExist( $phpPath.'.tmp' );
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
			$this->clearLocaleMoFile( $path );
		}
	}

	public function testDailyCronWritesPhpTranslationFileForEarlierDownload() :void {
		if ( !\class_exists( '\WP_Translation_File' ) ) {
			$this->markTestSkipped( 'WordPress before 6.5 has no PHP translation files.' );
		}
		$controller = $this->controller();
		$locale = 'de_DE';
		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );

		$moContent = $this->buildRealMoContent( 'Original', 'Übersetzt' );
		Services::WpFs()->putFileContent( $path, $moContent );
		$this->addCfg( $controller, 'locales', [ $locale => [ 'hash' => \hash( 'sha256', $moContent ), 'hash_type' => 'sha256' ] ] );
		$this->addCfg( $controller, 'last_fetch_at', \time() );
		try {
			$controller->runDailyCron();
			$this->assertFileExists( $this->phpPath( $path ) );
		}
		finally {
			$this->clearLocaleMoFile( $path );
		}
	}

	public function testPhpTranslationFileFromPreviousDownloadIsRemovedWhenNewOneCannotBeWritten() :void {
		$controller = $this->controller();
		$locale = 'de_DE';
		$path = $this->ensureLocaleCachePathAvailable( $controller, $locale );
		$this->clearLocaleMoFile( $path );
		Services::WpFs()->putFileContent( $this->phpPath( $path ), "<?php return ['messages'=>['Original'=>'Old']];" );

		// Has the .mo magic number, so the download is accepted, but WordPress can't convert it.
		$moContent = $this->buildValidMoContent( 'not-convertible' );
		$this->seedQueueConfig( $controller, $locale, \hash( 'sha256', $moContent ), \time() );

		$httpStub = fn( $pre, $args, $url ) => \str_contains( $url, '/translations/download' ) ? $this->httpResponse( $moContent ) : $pre;
		add_filter( 'pre_http_request', $httpStub, 10, 3 );
		try {
			$controller->processQueue( true );
			$this->assertSame( \hash( 'sha256', $moContent ), \hash_file( 'sha256', $path ) );
			$this->assertFileDoesNotExist( $this->phpPath( $path ) );
		}
		finally {
			remove_filter( 'pre_http_request', $httpStub, 10 );
			$this->clearLocaleMoFile( $path );
		}
	}
}
