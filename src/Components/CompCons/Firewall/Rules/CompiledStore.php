<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * Holds the compiled set a request reads, in Shield's cache directory, in the form that loads fastest where it runs:
 * - a PHP file that returns the set, which OPcache keeps in shared memory, so loading costs nothing;
 * - the same set serialized, for servers without OPcache, where compiling the PHP file would cost more.
 * Both files are named for their content, under a token nobody can guess, so OPcache never serves an old set even where
 * it doesn't check files for changes. Their common path is kept in the firewall state, so a request never searches for
 * them. Where there's no usable cache directory, the compiled set goes in an option WordPress doesn't autoload instead.
 */
class CompiledStore {

	use PluginControllerConsumer;

	/**
	 * The option, unprefixed, that holds the compiled set where there's no usable cache directory.
	 */
	public const OPTION = 'fw_rules_compiled';

	public function read() :?array {
		$base = $this->state()[ 'compiled_path' ] ?? '';
		try {
			if ( $base === '' ) {
				$compiled = NetworkOption::get( $this->optionKey() );
			}
			elseif ( self::opcacheOn() && \is_file( $base.'.php' ) ) {
				$compiled = include $base.'.php';
			}
			else {
				$serialized = \is_file( $base.'.ser' ) ? \file_get_contents( $base.'.ser' ) : false;
				$compiled = \is_string( $serialized ) ? \unserialize( $serialized, [ 'allowed_classes' => false ] ) : null;
			}
		}
		catch ( \Throwable $e ) {
			$compiled = null;
		}
		return \is_array( $compiled ) && ( $compiled[ 'format' ] ?? null ) === Compiler::FORMAT ? $compiled : null;
	}

	/**
	 * Writes the compiled set and sets its path in the firewall state. Storing the state is left to the caller,
	 * because a write can happen in the middle of saving Shield's options.
	 */
	public function write( array $compiled ) :void {
		$files = [
			'php' => "<?php defined( 'ABSPATH' ) || exit;\nreturn ".\var_export( $compiled, true ).";\n",
			'ser' => \serialize( $compiled ),
		];
		$state = $this->state();
		$previous = $state[ 'compiled_path' ] ?? '';

		$base = $this->basePath( $state, $files[ 'php' ] );
		foreach ( $files as $extension => $content ) {
			$path = $base.'.'.$extension;
			// The file on disk is compared, so a damaged file is always replaced.
			if ( $base !== '' && ( !\is_file( $path ) || \sha1_file( $path ) !== \sha1( $content ) ) ) {
				// Write to a temporary file and rename it into place, so a request never reads half a file.
				$tmp = $path.'.'.\uniqid( '', true ).'.tmp';
				if ( \file_put_contents( $tmp, $content ) !== \strlen( $content ) || !@\rename( $tmp, $path ) ) {
					@\unlink( $tmp );
					$base = '';
				}
			}
		}
		if ( $base === '' ) {
			NetworkOption::set( $this->optionKey(), $compiled );
		}
		else {
			NetworkOption::delete( $this->optionKey() );
		}
		if ( $previous !== $base ) {
			self::deleteFiles( $previous );
		}

		$state[ 'compiled_path' ] = $base;
		self::con()->opts->optSet( 'fw_rules_state', $state );
	}

	public function clear() :void {
		self::deleteFiles( $this->state()[ 'compiled_path' ] ?? '' );
		NetworkOption::delete( $this->optionKey() );
	}

	/**
	 * Whether OPcache caches the files this request includes.
	 */
	private static function opcacheOn() :bool {
		return (bool)\ini_get( 'opcache.enable' ) && ( \PHP_SAPI !== 'cli' || (bool)\ini_get( 'opcache.enable_cli' ) );
	}

	private static function deleteFiles( string $base ) :void {
		if ( $base !== '' ) {
			foreach ( [ 'php', 'ser' ] as $extension ) {
				if ( \is_file( $base.'.'.$extension ) ) {
					@\unlink( $base.'.'.$extension );
				}
			}
		}
	}

	/**
	 * The compiled files' path without their extension.
	 */
	private function basePath( array &$state, string $content ) :string {
		$dir = self::con()->cache_dir_handler->buildSubDir( 'firewall' );
		if ( $dir === '' ) {
			return '';
		}
		if ( empty( $state[ 'file_token' ] ) ) {
			$state[ 'file_token' ] = \wp_generate_password( 16, false );
		}
		return path_join( $dir, \sprintf( 'rules-%s-%s', $state[ 'file_token' ], \substr( \sha1( $content ), 0, 12 ) ) );
	}

	private function state() :array {
		return self::con()->opts->optGet( 'fw_rules_state' );
	}

	private function optionKey() :string {
		return self::con()->prefix( self::OPTION );
	}
}
