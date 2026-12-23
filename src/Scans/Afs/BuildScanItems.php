<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\WildCardOptions;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Common\ScanActionConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Helpers\StandardDirectoryIterator;
use FernleafSystems\Wordpress\Services\Services;

class BuildScanItems {
	use PluginControllerConsumer;
	use ScanActionConsumer;

	private const PROGRESS_TICK_EVERY = 1000;

	protected function preBuild() {
		$con = self::con();
		/** @var ScanActionVO $action */
		$action = $this->getScanActionVO();

		$pluginsDir = \dirname( $con->getRootDir() );
		$themesDir = \dirname( Services::WpThemes()->getCurrent()->get_stylesheet_directory() );

		$action->valid_files = [];
		$rootDirs = [];
		if ( \in_array( $action->scope_type, [ 'core', 'plugin', 'theme' ], true ) ) {
			$rootDirs = $this->buildScopedRootDirs( $action );
		}
		else {
			foreach (
				[
					ABSPATH                          => [
						'depth' => 1,
						'areas' => [
							'wproot',
							'malware_php',
						],
					],
					path_join( ABSPATH, WPINC )      => [
						'depth' => 0,
						'areas' => [
							'wp',
							'malware_php',
						],
					],
					path_join( ABSPATH, 'wp-admin' ) => [
						'depth' => 0,
						'areas' => [
							'wp',
							'malware_php',
						],
					],
					WP_CONTENT_DIR                   => [
						'depth' => 0,
						'areas' => [
							'wpcontent',
							'malware_php',
						],
					],
					$pluginsDir                      => [
						'depth' => 0,
						'areas' => [
							'plugins',
							'malware_php',
						],
					],
					$themesDir                       => [
						'depth' => 0,
						'areas' => [
							'themes',
							'malware_php',
						],
					],
				] as $dir => $attr
			) {
				if ( \count( \array_intersect( $attr[ 'areas' ], $con->comps->scans->AFS()
				                                                                   ->getFileScanAreas() ) ) > 0 ) {
					// we don't include the plugins and themes if WP Content Dir is already included.
					if ( !\in_array( $dir, [ $pluginsDir, $themesDir ] ) || !isset( $rootDirs[ WP_CONTENT_DIR ] ) ) {
						$rootDirs[ $dir ] = $attr[ 'depth' ];
					}
				}
			}
		}

		$action->scan_root_dirs = $rootDirs;

		$paths = $con->cfg->configuration->def( 'default_whitelist_paths' );
		if ( $con->isPremiumActive() ) {
			$paths = \array_merge( $con->opts->optGet( 'scan_path_exclusions' ), $paths );
		}
		$action->paths_whitelisted = \array_map(
			fn( $value ) => ( new WildCardOptions() )->buildFullRegexValue( $value, WildCardOptions::FILE_PATH_REL ),
			$paths
		);
		$maxFileSize = apply_filters( 'shield/file_scan_size_max', ScanActionVO::DEFAULT_MAX_FILE_SIZE );
		$action->max_file_size = ScanActionVO::normalizeMaxFileSize( $maxFileSize );
	}

	/**
	 * @throws \Exception When filesystem inventory cannot be completed.
	 */
	public function run(): array {
		$this->preBuild();

		/** @var ScanActionVO $action */
		$action = $this->getScanActionVO();
		$files = \array_filter(
			\array_unique( \array_map(
				static fn( string $path ) :string => Services::WpFs()->getCanonicalPath( $path ),
				\array_merge(
					$this->buildExplicitValidFiles(),
					$this->buildFilesFromDisk(),
					\in_array( $action->scope_type, [ 'core', 'full' ], true ) ? $this->buildFilesFromWpHashes() : []
				)
			) ),
			fn( $path ) => !$this->isWhitelistedPath( $path ),
		);

		\natsort( $files );

		return \array_map( '\base64_encode', \array_values( $files ) );
	}

	private function buildFilesFromWpHashes(): array {
		$files = [];

		$coreHashes = Services::CoreFileHashes();
		if ( $coreHashes->isReady() ) {
			$processed = 0;
			$fragments = \array_keys( $coreHashes->getHashes() );
			foreach ( $fragments as $fragment ) {
				$this->tickProgressEvery( ++$processed );
				// To reduce noise, we exclude plugins and themes (by default)
				if ( \strpos( $fragment, 'wp-content/' ) === false ) {
					$files[] = wp_normalize_path( path_join( ABSPATH, $fragment ) );
				}
			}
			if ( !empty( $fragments ) ) {
				$this->tickProgress();
			}
		}

		return $files;
	}

	private function buildFilesFromDisk(): array {
		/** @var ScanActionVO $action */
		$action = $this->getScanActionVO();

		$files = [];
		$processed = 0;
		foreach ( $action->scan_root_dirs as $scanDir => $depth ) {
			// Only malware scans need files in the content cache. Avoid queueing generated pages and assets.
			$cacheDir = $scanDir === WP_CONTENT_DIR ? wp_normalize_path( path_join( $scanDir, 'cache' ) ).'/' : null;
			$cacheExtensions = $cacheDir !== null && self::con()->comps->scans->AFS()->isEnabledMalwareScanPHP()
				? Scans\MalwareFile::SUPPORTED_EXTENSIONS : [];
			foreach ( StandardDirectoryIterator::create( $scanDir, (int)$depth, $action->file_exts ) as $item ) {
				/** @var \SplFileInfo $item */
				$this->tickProgressEvery( ++$processed );
				$path = wp_normalize_path( $item->getPathname() );
				if ( $cacheDir !== null && \str_starts_with( $path, $cacheDir )
					 && !\in_array( \strtolower( $item->getExtension() ), $cacheExtensions, true ) ) {
					continue;
				}
				if ( !$this->isAutoFilterFile( $item ) ) {
					$files[] = $path;
				}
			}
			$this->tickProgress();
		}
		return $files;
	}

	private function buildExplicitValidFiles(): array {
		$files = [];
		/** @var ScanActionVO $action */
		$action = $this->getScanActionVO();
		$processed = 0;
		foreach ( $action->valid_files as $path ) {
			$this->tickProgressEvery( ++$processed );
			if ( !Services::WpFs()->isAccessibleFile( $path ) ) {
				continue;
			}
			$file = new \SplFileInfo( $path );
			if ( !$this->isAutoFilterFile( $file ) ) {
				$files[] = wp_normalize_path( $path );
			}
		}
		if ( $processed > 0 ) {
			$this->tickProgress();
		}
		return $files;
	}

	private function tickProgressEvery( int $processed ) :void {
		if ( $processed > 0 && $processed % self::PROGRESS_TICK_EVERY === 0 ) {
			$this->tickProgress();
		}
	}

	private function tickProgress() :void {
		$this->getScanActionVO()->tickProgress();
	}

	private function buildScopedRootDirs( ScanActionVO $action ): array {
		if ( $action->scope_type === 'core' ) {
			$scanCon = self::con()->comps->scans->AFS();
			$rootDirs = [];
			if ( $scanCon->isScanEnabledWpRoot() ) {
				$rootDirs[ ABSPATH ] = 1;
			}
			if ( $scanCon->isScanEnabledWpCore() ) {
				$rootDirs[ path_join( ABSPATH, WPINC ) ] = 0;
				$rootDirs[ path_join( ABSPATH, 'wp-admin' ) ] = 0;
			}
			return $rootDirs;
		}

		if ( $action->scope_type === 'plugin' ) {
			$plugin = Services::WpPlugins()->getPluginAsVo( $action->scope_key, true );
			if ( !empty( $plugin ) ) {
				if ( \dirname( $plugin->file ) === '.' ) {
					$action->valid_files = [
						wp_normalize_path( path_join( WP_PLUGIN_DIR, $plugin->file ) ),
					];
					return [];
				}
				return [
					$plugin->getInstallDir() => 0,
				];
			}
		}
		elseif ( $action->scope_type === 'theme' ) {
			$theme = Services::WpThemes()->getThemeAsVo( $action->scope_key, true );
			if ( !empty( $theme ) ) {
				return [
					$theme->getInstallDir() => 0,
				];
			}
		}
		return [];
	}

	private function isAutoFilterFile( \SplFileInfo $file ): bool {
		/**
		 * Remove anything in wp-content as this is only relevant for Plugins/Themes/Malware
		 * and this is PRO-only anyway.
		 */
		return (
			       !self::con()->isPremiumActive()
			       && \strpos( wp_normalize_path( $file->getPathname() ), '/wp-content/' ) !== false
		       )
		       ||
		       ( self::con()->comps->opts_lookup->isScanAutoFilterResults() && $file->getSize() === 0 );
	}

	private function isWhitelistedPath( string $path ): bool {
		$whitelisted = false;

		/** @var ScanActionVO $action */
		$action = $this->getScanActionVO();
		foreach ( $action->paths_whitelisted as $wlPathRegEx ) {
			if ( \preg_match( $wlPathRegEx, $path ) ) {
				$whitelisted = true;
				break;
			}
		}
		return $whitelisted;
	}
}
