<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Processing;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\ScanActionVO;
use FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Utilities\MalwarePatternFingerprint;
use FernleafSystems\Wordpress\Services\Services;

class FileScanOptimiser {

	use PluginControllerConsumer;

	private const CACHE_DIR = 'afs-file-optimiser';
	private const KNOWN_VALID = 'known-valid';
	private const MALWARE_CLEAN = 'malware-clean';
	private const KNOWN_VALID_SCHEMA_VERSION = 1;
	// Version 1 could cache a filename exclusion as a clean result for any copy of the same bytes.
	private const MALWARE_CLEAN_SCHEMA_VERSION = 2;

	public function canSkipKnownValidFile( string $path, ScanActionVO $action ) :bool {
		try {
			if ( !$this->isCacheUsable() || !$this->isAccessibleSupportedFile( $path, $action ) ) {
				return false;
			}

			$size = $this->fileSize( $path );
			if ( $size < 0 || $size >= $action->max_file_size ) {
				return false;
			}

			$assetTrustState = new AssetTrustState( $action );
			$recordContext = $this->detectRecordContext( $path, $assetTrustState );
			if ( !$recordContext instanceof TrustedFileContext ) {
				return false;
			}

			$sha256 = null;
			$contextKey = $recordContext->key();
			foreach ( $this->readRecords( $this->shardPath( self::KNOWN_VALID, $contextKey ), self::KNOWN_VALID ) as $record ) {
				if ( $record[ 'context_key' ] !== $contextKey || $record[ 'size' ] !== $size ) {
					continue;
				}

				$sha256 ??= $this->fileSha256( $path );
				if ( !\hash_equals( $record[ 'sha256' ], $sha256 ) ) {
					continue;
				}

				if ( $recordContext->assetType === 'core' ) {
					return true;
				}

				$currentTrustedContext = $assetTrustState->trustedFileContextForAssetPath( $path );
				return $currentTrustedContext instanceof TrustedFileContext
					   && \hash_equals( $contextKey, $currentTrustedContext->key() );
			}
		}
		catch ( \Throwable $e ) {
		}

		return false;
	}

	public function hasKnownValidFileRecords() :bool {
		$dir = $this->existingKnownValidRecordDir();
		if ( $dir === '' ) {
			return false;
		}

		try {
			foreach ( new \DirectoryIterator( $dir ) as $file ) {
				if ( $file->isFile() && $file->getExtension() === 'jsonl' && $file->isReadable() ) {
					return true;
				}
			}
		}
		catch ( \Throwable $e ) {
		}

		return false;
	}

	public function recordKnownValidFile( string $path, TrustedFileContext $context ) :void {
		if ( $this->isCacheUsable() && Services::WpFs()->isAccessibleFile( $path ) ) {
			$contextKey = $context->key();
			$this->appendUniqueRecord( self::KNOWN_VALID, $contextKey, [
				'schema_version' => self::KNOWN_VALID_SCHEMA_VERSION,
				'ts'             => Services::Request()->ts(),
				'context_key'    => $contextKey,
				'size'           => $this->fileSize( $path ),
				'sha256'         => $this->fileSha256( $path ),
			], [ 'context_key', 'size', 'sha256' ] );
		}
	}

	public function hasCleanMalwareVerdict( string $path, ScanActionVO $action ) :bool {
		$hasVerdict = false;
		if ( $this->isCacheUsable() && Services::WpFs()->isAccessibleFile( $path ) ) {
			$sha256 = $this->fileSha256( $path );
			$size = $this->fileSize( $path );
			$fingerprint = MalwarePatternFingerprint::fromScanAction( $action );
			foreach ( $this->readRecords( $this->shardPath( self::MALWARE_CLEAN, $sha256 ), self::MALWARE_CLEAN ) as $record ) {
				if ( $record[ 'sha256' ] === $sha256
					 && $record[ 'size' ] === $size
					 && \hash_equals( $record[ 'pattern_fingerprint' ], $fingerprint ) ) {
					$hasVerdict = true;
					break;
				}
			}
		}
		return $hasVerdict;
	}

	public function recordCleanMalwareVerdict( string $path, ScanActionVO $action ) :void {
		if ( $this->isCacheUsable() && Services::WpFs()->isAccessibleFile( $path ) ) {
			$sha256 = $this->fileSha256( $path );
			$this->appendUniqueRecord( self::MALWARE_CLEAN, $sha256, [
				'schema_version'       => self::MALWARE_CLEAN_SCHEMA_VERSION,
				'ts'                   => Services::Request()->ts(),
				'sha256'               => $sha256,
				'size'                 => $this->fileSize( $path ),
				'pattern_fingerprint'  => MalwarePatternFingerprint::fromScanAction( $action ),
			], [ 'sha256', 'size', 'pattern_fingerprint' ] );
		}
	}

	public function clearCleanMalwareVerdictCache() :void {
		$root = $this->cacheRoot();
		if ( $root === '' ) {
			return;
		}

		$dir = \path_join( $root, self::MALWARE_CLEAN );
		if ( !\is_dir( $dir ) ) {
			return;
		}
		foreach ( new \DirectoryIterator( $dir ) as $file ) {
			if ( $file->isFile() && $file->getExtension() === 'jsonl' ) {
				wp_delete_file( $file->getPathname() );
			}
		}
	}

	public function cleanStaleHashesOlderThan( int $ts ) :void {
		$root = $this->cacheRoot();
		if ( $root === '' || !\is_dir( $root ) ) {
			return;
		}

		foreach ( [ self::KNOWN_VALID, self::MALWARE_CLEAN ] as $type ) {
			$dir = \path_join( $root, $type );
			if ( !\is_dir( $dir ) ) {
				continue;
			}
			foreach ( new \DirectoryIterator( $dir ) as $file ) {
				if ( $file->isFile() && $file->getExtension() === 'jsonl' ) {
					$this->rewriteFreshRecords( $file->getPathname(), $type, $ts );
				}
			}
		}
	}

	private function detectRecordContext( string $path, AssetTrustState $assetTrustState ) :?TrustedFileContext {
		try {
			$scanCon = self::con()->comps->scans->AFS();
			if ( $scanCon->isEnabled() && Services::CoreFileHashes()->isCoreFile( $path ) ) {
				return new TrustedFileContext(
					'core',
					'core',
					Services::WpGeneral()->getVersion(),
					Services::WpFs()->getPathRelativeToAbsPath( $path )
				);
			}

			$assetContext = $assetTrustState->resolveAssetContext( $path );
			return $assetContext === null ? null : new TrustedFileContext(
				$assetContext->assetType,
				$assetContext->assetKey,
				$assetContext->assetVersion,
				$assetContext->relativePath
			);
		}
		catch ( \Throwable $e ) {
			return null;
		}
	}

	private function isAccessibleSupportedFile( string $path, ScanActionVO $action ) :bool {
		$ext = \strtolower( (string)\pathinfo( $path, \PATHINFO_EXTENSION ) );
		return $ext !== ''
			   && \in_array( $ext, $action->file_exts, true )
			   && Services::WpFs()->isAccessibleFile( $path );
	}

	private function isCacheUsable() :bool {
		return $this->cacheRoot() !== '';
	}

	private function cacheRoot() :string {
		try {
			if ( !self::con()->cache_dir_handler->exists() ) {
				return '';
			}
			$dir = self::con()->cache_dir_handler->buildSubDir( self::CACHE_DIR );
		}
		catch ( \Throwable $e ) {
			$dir = '';
		}
		return $dir !== '' && \is_dir( $dir ) && \is_writable( $dir ) ? $dir : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The cache is written with direct PHP calls, so direct writability decides whether it's usable.
	}

	private function existingOptimiserCacheRoot() :string {
		try {
			$cacheDirHandler = self::con()->cache_dir_handler;
			if ( !\is_object( $cacheDirHandler ) || !\method_exists( $cacheDirHandler, 'locateExistingDir' ) ) {
				return '';
			}
			$root = $cacheDirHandler->locateExistingDir();
			$dir = \is_string( $root ) && $root !== '' ? \path_join( $root, self::CACHE_DIR ) : '';
		}
		catch ( \Throwable $e ) {
			$dir = '';
		}
		return $dir !== '' && \is_dir( $dir ) && \is_writable( $dir ) ? $dir : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The cache is written with direct PHP calls, so direct writability decides whether it's usable.
	}

	private function existingKnownValidRecordDir() :string {
		$root = $this->existingOptimiserCacheRoot();
		if ( $root === '' ) {
			return '';
		}

		$dir = \path_join( $root, self::KNOWN_VALID );
		return \is_dir( $dir ) && \is_readable( $dir ) ? $dir : '';
	}

	private function shardPath( string $type, string $key ) :string {
		$root = $this->cacheRoot();
		if ( $root === '' || !\preg_match( '#^[a-z0-9\-]+$#i', $type ) ) {
			return '';
		}
		$dir = \path_join( $root, $type );
		$FS = Services::WpFs();
		if ( !$FS->isDir( $dir ) ) {
			$FS->mkdir( $dir );
		}
		if ( !$FS->isDir( $dir ) ) {
			return '';
		}
		return \path_join( $dir, \substr( $key, 0, 2 ).'.jsonl' );
	}

	/**
	 * @return array<int, array{schema_version:int, ts:int, context_key?:string, size:int, sha256:string, pattern_fingerprint?:string}>
	 */
	private function readRecords( string $path, string $type ) :array {
		if ( $path === '' || !\is_readable( $path ) ) {
			return [];
		}

		$records = [];
		foreach ( \file( $path, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES ) ?: [] as $line ) {
			$record = \json_decode( $line, true );
			if ( \is_array( $record ) ) {
				$normalised = $this->normaliseRecord( $record, $type );
				if ( \is_array( $normalised ) ) {
					$records[] = $normalised;
				}
			}
		}
		return $records;
	}

	/**
	 * @return array{schema_version:int, ts:int, context_key?:string, size:int, sha256:string, pattern_fingerprint?:string}|null
	 */
	private function normaliseRecord( array $record, string $type ) :?array {
		$schemaVersion = $record[ 'schema_version' ] ?? null;
		$ts = $record[ 'ts' ] ?? null;
		$size = $record[ 'size' ] ?? null;
		$sha256 = $record[ 'sha256' ] ?? null;
		$expectedVersion = $type === self::MALWARE_CLEAN ? self::MALWARE_CLEAN_SCHEMA_VERSION : self::KNOWN_VALID_SCHEMA_VERSION;
		if ( $schemaVersion !== $expectedVersion
			 || !\is_numeric( $ts ) || !\is_numeric( $size ) || !\is_string( $sha256 )
			 || !\preg_match( '#^[a-f0-9]{64}$#', $sha256 ) ) {
			return null;
		}
		$normalised = [
			'schema_version'       => $schemaVersion,
			'ts'                   => (int)$ts,
			'size'                 => (int)$size,
			'sha256'               => $sha256,
		];

		if ( $type === self::KNOWN_VALID ) {
			$contextKey = $record[ 'context_key' ] ?? null;
			if ( !\is_string( $contextKey ) || $contextKey === '' ) {
				return null;
			}
			$normalised[ 'context_key' ] = $contextKey;
		}
		elseif ( $type === self::MALWARE_CLEAN ) {
			$fingerprint = $record[ 'pattern_fingerprint' ] ?? null;
			if ( !\is_string( $fingerprint ) || !\preg_match( '#^[a-f0-9]{64}$#', $fingerprint ) ) {
				return null;
			}
			$normalised[ 'pattern_fingerprint' ] = $fingerprint;
		}
		else {
			return null;
		}

		return $normalised;
	}

	private function appendUniqueRecord( string $type, string $shardKey, array $record, array $uniqueKeys ) :void {
		$path = $this->shardPath( $type, $shardKey );
		if ( $path === '' ) {
			return;
		}

		foreach ( $this->readRecords( $path, $type ) as $existing ) {
			$matches = true;
			foreach ( $uniqueKeys as $key ) {
				if ( $existing[ $key ] !== $record[ $key ] ) {
					$matches = false;
					break;
				}
			}
			if ( $matches ) {
				return;
			}
		}

		\file_put_contents(
			$path,
			(string)\wp_json_encode( $record )."\n",
			\FILE_APPEND | \LOCK_EX
		);
	}

	private function rewriteFreshRecords( string $path, string $type, int $ts ) :void {
		$records = \array_filter(
			$this->readRecords( $path, $type ),
			fn( array $record ) :bool => $record[ 'ts' ] > $ts
		);
		$tmp = $path.'.tmp';
		$lines = \array_map(
			static fn( array $record ) :string => (string)\wp_json_encode( $record ),
			$records
		);
		if ( \file_put_contents( $tmp, \implode( "\n", $lines ).( empty( $lines ) ? '' : "\n" ), \LOCK_EX ) !== false ) {
			@\rename( $tmp, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replace, so readers never see a partly written cache file. WP_Filesystem::move() deletes the destination first when overwriting.
		}
		else {
			wp_delete_file( $tmp );
		}
	}

	private function fileSize( string $path ) :int {
		$size = @\filesize( $path );
		return \is_int( $size ) ? $size : -1;
	}

	private function fileSha256( string $path ) :string {
		$hash = @\hash_file( 'sha256', $path );
		return \is_string( $hash ) ? $hash : '';
	}
}
