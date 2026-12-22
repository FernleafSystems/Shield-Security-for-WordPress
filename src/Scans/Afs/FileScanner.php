<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\Malware\Ops\Record as MalwareRecord;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Malware\Ops\StorageFailure;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Text\SafeDisplayText;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Utilities\{
	IsExcludedPhpTranslationFile,
	IsExpectedShieldCacheIndexFile,
	IsFileContentExcluded
};
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\Hashes\{
	AssetFileContext,
	Exceptions\AmbiguousAssetFileException,
	HashVerificationResult
};
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Processing\{
	AssetTrustState,
	TrustedFileContext
};
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Common\ScanActionConsumer;
use FernleafSystems\Wordpress\Services\Services;

class FileScanner {

	use PluginControllerConsumer;
	use ScanActionConsumer;

	private ?Malware\NoiseRules $noiseRules;

	public function __construct( ?Malware\NoiseRules $noiseRules = null ) {
		$this->noiseRules = $noiseRules;
	}

	/**
	 * @throws \Exception When the file cannot be reliably classified.
	 */
	public function scan( string $fullPath ) :?ResultItem {
		$scanCon = self::con()->comps->scans->AFS();
		/** @var ScanActionVO $action */
		$action = $this->getScanActionVO();

		$item = null;

		$fileExcluded = $this->isFileExcludedFromScans( $fullPath );

		$validFile = false;
		$skipMalwareScan = false;
		$trustedFileContext = null;
		$assetContext = null;
		$assetContextResolved = false;
		$assetOwnershipAmbiguous = false;
		$assetVerification = null;
		$malwareScanClean = false;
		$optimiser = new Processing\FileScanOptimiser();
		$assetTrustState = new AssetTrustState( $action );
		$resolveAssetContext = function () use (
			$fullPath,
			$assetTrustState,
			&$assetContext,
			&$assetContextResolved,
			&$assetOwnershipAmbiguous
		) :?AssetFileContext {
			if ( !$assetContextResolved ) {
				try {
					$assetContext = $assetTrustState->resolveAssetContext( $fullPath );
				}
				catch ( AmbiguousAssetFileException $e ) {
					$assetContext = null;
					$assetOwnershipAmbiguous = true;
				}
				$assetContextResolved = true;
			}
			return $assetContext;
		};
		try {
			if ( $fileExcluded ) {
				$validFile = true;
			}
			if ( !$validFile && $scanCon->isEnabled() && ( new Scans\WpCoreFile( $fullPath ) )
					->setScanActionVO( $action )
					->isFileValid() ) {
				$validFile = true;
				$skipMalwareScan = true;
				$trustedFileContext = $this->buildCoreTrustedFileContext( $fullPath );
			}
			if ( !$validFile && $scanCon->isEnabled() && ( new Scans\WpCoreUnrecognisedFile( $fullPath ) )
					->setScanActionVO( $action )
					->isFileValid() ) {
				$validFile = true;
			}
			if ( !$validFile && $scanCon->isScanEnabledWpRoot() && ( new Scans\WpRootUnidentified( $fullPath ) )
					->setScanActionVO( $action )
					->isFileValid() ) {
				$validFile = true;
			}
			if ( !$validFile && $scanCon->isScanEnabledPlugins() ) {
				$assetContext = $resolveAssetContext();
				if ( $assetOwnershipAmbiguous ) {
					$validFile = true;
				}
				elseif ( $assetContext instanceof AssetFileContext && $assetContext->assetType === 'plugin' ) {
					$pluginScan = ( new Scans\PluginFile( $fullPath ) )
						->setAssetContext( $assetContext )
						->setAssetTrustState( $assetTrustState )
						->setScanActionVO( $action );
					if ( $pluginScan->isFileValid() ) {
						$validFile = true;
						$assetVerification = $pluginScan->getHashVerificationResult();
						if ( $assetVerification instanceof HashVerificationResult ) {
							$skipMalwareScan = $assetVerification->trustedSource;
							if ( $skipMalwareScan ) {
								$trustedFileContext = $assetTrustState->trustedFileContextFromVerification( $assetVerification );
							}
						}
					}
				}
			}
			if ( !$validFile && $scanCon->isScanEnabledThemes() ) {
				$assetContext = $resolveAssetContext();
				if ( $assetOwnershipAmbiguous ) {
					$validFile = true;
				}
				elseif ( $assetContext instanceof AssetFileContext && $assetContext->assetType === 'theme' ) {
					$themeScan = ( new Scans\ThemeFile( $fullPath ) )
						->setAssetContext( $assetContext )
						->setAssetTrustState( $assetTrustState )
						->setScanActionVO( $action );
					if ( $themeScan->isFileValid() ) {
						$validFile = true;
						$assetVerification = $themeScan->getHashVerificationResult();
						if ( $assetVerification instanceof HashVerificationResult ) {
							$skipMalwareScan = $assetVerification->trustedSource;
							if ( $skipMalwareScan ) {
								$trustedFileContext = $assetTrustState->trustedFileContextFromVerification( $assetVerification );
							}
						}
					}
				}
			}
			if ( !$validFile && $scanCon->isScanEnabledWpContent() ) {
				$assetContext = $resolveAssetContext();
				if ( $assetOwnershipAmbiguous || $assetContext instanceof AssetFileContext ) {
					$validFile = true;
				}
				elseif ( ( new Scans\WpContentUnidentified( $fullPath ) )
					->setScanActionVO( $action )
					->isFileValid() ) {
					$validFile = true;
				}
			}
		}
		catch ( Exceptions\WpCoreFileMissingException $me ) {
			$item = $this->getResultItem( $fullPath );
			$item->is_in_core = true;
			$item->is_missing = true;
		}
		catch ( Exceptions\WpCoreFileChecksumFailException $cfe ) {
			$item = $this->getResultItem( $fullPath );
			$item->is_in_core = true;
			$item->is_checksumfail = true;
		}
		catch ( Exceptions\WpCoreFileUnrecognisedException $ufe ) {
			$item = $this->getResultItem( $fullPath );
			$item->is_in_core = true;
			$item->is_unrecognised = true;
		}
		catch ( Exceptions\PluginFileUnrecognisedException $e ) {
			$item = $this->getResultItem( $fullPath );
			$item->is_in_plugin = true;
			$item->is_unrecognised = true;
			$item->ptg_slug = $e->getScanFileData()[ 'slug' ];
			$item->asset_version = $e->getScanFileData()[ 'asset_version' ];
			$item->comparison_basis = $e->getScanFileData()[ 'comparison_basis' ];
		}
		catch ( Exceptions\PluginFileChecksumFailException $e ) {
			$item = $this->getResultItem( $fullPath );
			$item->is_in_plugin = true;
			$item->is_checksumfail = true;
			$item->ptg_slug = $e->getScanFileData()[ 'slug' ];
			$item->asset_version = $e->getScanFileData()[ 'asset_version' ];
			$item->comparison_basis = $e->getScanFileData()[ 'comparison_basis' ];
		}
		catch ( Exceptions\ThemeFileUnrecognisedException $e ) {
			$item = $this->getResultItem( $fullPath );
			$item->is_in_theme = true;
			$item->is_unrecognised = true;
			$item->ptg_slug = $e->getScanFileData()[ 'slug' ];
			$item->asset_version = $e->getScanFileData()[ 'asset_version' ];
			$item->comparison_basis = $e->getScanFileData()[ 'comparison_basis' ];
		}
		catch ( Exceptions\ThemeFileChecksumFailException $e ) {
			$item = $this->getResultItem( $fullPath );
			$item->is_in_theme = true;
			$item->is_checksumfail = true;
			$item->ptg_slug = $e->getScanFileData()[ 'slug' ];
			$item->asset_version = $e->getScanFileData()[ 'asset_version' ];
			$item->comparison_basis = $e->getScanFileData()[ 'comparison_basis' ];
		}
		catch ( Exceptions\WpRootFileUnidentifiedException $e ) {
			$item = $this->getResultItem( $fullPath );
			$item->is_in_core = true;
			$item->is_in_wproot = true;
			$item->is_unidentified = true;
		}
		catch ( Exceptions\WpContentFileUnidentifiedException $e ) {
			$item = $this->getResultItem( $fullPath );
			$item->is_in_core = true;
			$item->is_in_wpcontent = true;
			$item->is_unidentified = true;
		}
		catch ( \InvalidArgumentException $e ) {
			$this->rethrowUnlessFileVanished( $e, $fullPath );
			return null;
		}
		$canRunMalwareScan = !$fileExcluded
							  && $scanCon->isEnabledMalwareScanPHP()
							  && ( empty( $item ) || !$item->is_missing );
		if ( !$skipMalwareScan && $canRunMalwareScan && empty( $item ) && !( $assetVerification instanceof HashVerificationResult )
			 && ( !$scanCon->isScanEnabledPlugins() || !$scanCon->isScanEnabledThemes() ) ) {
			$assetContext = $resolveAssetContext();
			if ( !$assetOwnershipAmbiguous
				 && $assetContext instanceof AssetFileContext
				 && ( ( $assetContext->assetType === 'plugin' && !$scanCon->isScanEnabledPlugins() )
					  || ( $assetContext->assetType === 'theme' && !$scanCon->isScanEnabledThemes() ) ) ) {
				try {
					$assetVerification = $assetTrustState->verifyAssetContext( $fullPath, $assetContext );
					if ( $assetVerification instanceof HashVerificationResult && $assetVerification->trustedSource ) {
						$skipMalwareScan = true;
						$trustedFileContext = $assetTrustState->trustedFileContextFromVerification( $assetVerification );
					}
				}
				catch ( \Exception $e ) {
				}
			}
		}
		if ( !$skipMalwareScan && $canRunMalwareScan && $optimiser->hasCleanMalwareVerdict( $fullPath, $action ) ) {
			$skipMalwareScan = true;
		}

		if ( !$skipMalwareScan && $canRunMalwareScan ) {
			try {
				$malwareScan = new Scans\MalwareFile( $fullPath, $this->noiseRules );
				// Never reuse a skipped scan, a noise match or a config-specific exception as clean.
				$malwareScanClean = $malwareScan->setScanActionVO( $action )->isFileValid() && !$malwareScan->isPathSpecific();
			}
			catch ( Exceptions\MalwareFileException $mfe ) {
				if ( $item === null ) {
					$item = $this->getResultItem( $fullPath );
					if ( $assetContext instanceof AssetFileContext ) {
						if ( $assetContext->assetType === 'plugin' ) {
							$item->is_in_plugin = true;
							$item->ptg_slug = $assetContext->assetKey;
							$item->asset_version = $assetContext->assetVersion;
						}
						elseif ( $assetContext->assetType === 'theme' ) {
							$item->is_in_theme = true;
							$item->ptg_slug = $assetContext->assetKey;
							$item->asset_version = $assetContext->assetVersion;
						}
					}
				}
				$item->is_mal = true;

				if ( !isset( $mfe->getScanFileData()[ 'mal_sig' ] ) ) {
					throw new \Exception( 'Cannot proceed without a malware signature' );
				}
				$item->auto_filter = false;
				$malRecord = $this->saveSample( $item, $mfe->getScanFileData()[ 'mal_sig' ] );
				if ( $malRecord !== null ) {
					$item->malware_record_id = $malRecord->id;
					$this->applyCleanMalwareVerdict( $item, $malRecord );
				}
			}
			catch ( \InvalidArgumentException $e ) {
				$this->rethrowUnlessFileVanished( $e, $fullPath );
			}
		}

		if ( !empty( $item ) ) {
			\clearstatcache( true, $fullPath );
			if ( Services::WpFs()->isAccessibleFile( $fullPath ) ) {
				$item->checksum_sha256 = \hash_file( 'sha256', $fullPath );
			}
		}

		if ( empty( $item ) && $trustedFileContext instanceof TrustedFileContext ) {
			$optimiser->recordKnownValidFile( $fullPath, $trustedFileContext );
		}
		if ( $malwareScanClean ) {
			$optimiser->recordCleanMalwareVerdict( $fullPath, $action );
		}

		return $item;
	}

	// Detection has already succeeded. Losing the optional sample must never hide the finding
	// or discard the rest of the batch. The next scan will try to save it again.
	private function saveSample( ResultItem $item, string $signature ) :?MalwareRecord {
		try {
			return ( new Processing\CreateLocalMalwareRecords() )->run( $item->path_fragment, $signature );
		}
		catch ( \Throwable $e ) {
			// Only StorageFailure messages are safe to log. Other exceptions can contain file data.
			$failure = $e instanceof StorageFailure ? $e : new StorageFailure(
				\sprintf( 'Could not save malware sample for %s (%s).', SafeDisplayText::inline( $item->path_fragment ), \get_class( $e ) )
			);
			$item->malware_record_id = 0;
			$item->malware_storage_error = $failure->reason;
			ErrorLog::write( 'Shield scan: '.$failure->getMessage() );
			return null;
		}
	}

	/**
	 * A file MALai has cleared still matches its signature on every scan, and must not reappear as malware because of
	 * that. The malware flag stays set wherever a recheck is due, because the recheck only selects flagged results.
	 */
	private function applyCleanMalwareVerdict( ResultItem $item, MalwareRecord $record ) :void {
		if ( ( new Processing\MalwareStatus() )->isDefinitivelyClean( $record->malai_status ) ) {
			if ( !$item->hasNonMalwareFinding() ) {
				$item->auto_filter = true;
			}
			elseif ( !( new Processing\RetrieveMalwareMalaiStatus() )->isRecheckRequired( $record ) ) {
				$item->is_mal = false;
			}
		}
	}

	/**
	 * A file that's deleted after the scan's file list was built, such as a temp or cache file, has nothing left to
	 * classify. An invalid argument for a file that's still present is a real failure, so the scan still fails closed.
	 *
	 * @throws \InvalidArgumentException
	 */
	private function rethrowUnlessFileVanished( \InvalidArgumentException $e, string $fullPath ) :void {
		\clearstatcache( true, $fullPath );
		if ( Services::WpFs()->isAccessibleFile( $fullPath ) ) {
			throw $e;
		}
	}

	private function buildCoreTrustedFileContext( string $fullPath ) :TrustedFileContext {
		return new TrustedFileContext(
			'core',
			'core',
			Services::WpGeneral()->getVersion(),
			Services::WpFs()->getPathRelativeToAbsPath( $fullPath )
		);
	}

	private function getResultItem( string $fullPath ) :ResultItem {
		/** @var ResultItem $item */
		$item = self::con()->comps->scans->AFS()->getNewResultItem();
		$item->path_full = wp_normalize_path( $fullPath );
		$item->path_fragment = Services::WpFs()->getPathRelativeToAbsPath( $item->path_full );
		return $item;
	}

	private function isFileExcludedFromScans( string $fullPath ) :bool {
		return ( new IsFileContentExcluded() )->check( $fullPath )
			   || ( new IsExcludedPhpTranslationFile() )->check( $fullPath )
			   || ( new IsExpectedShieldCacheIndexFile() )->check( $fullPath );
	}
}
