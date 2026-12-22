<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs\Scans;

use FernleafSystems\Wordpress\Services\Services;

class LocateNeedles {

	private ?string $content;

	private ?string $path;

	public function raw( string $needle, ?int $ignoredOffset = null ) :bool {
		$content = $this->getContent();
		$position = \strpos( $content, $needle );
		return $position !== false && ( $position !== $ignoredOffset || \strpos( $content, $needle, $position + 1 ) !== false );
	}

	public function iRaw( string $needle ) :bool {
		return stripos( $this->getContent(), $needle ) !== false;
	}

	public function regex( string $needle ) :bool {
		return \preg_match( '/('.$needle.')/i', $this->getContent() ) > 0;
	}

	public function getContent() :string {
		return $this->content ??= (string)Services::WpFs()->getFileContent( $this->getPath() );
	}

	public function getPath() :?string {
		return $this->path;
	}

	/**
	 * @throws \InvalidArgumentException
	 * @throws \Exception
	 */
	public function setPath( string $path ) :self {
		if ( !Services::WpFs()->isAccessibleFile( $path ) ) {
			throw new \InvalidArgumentException( "File doesn't exist" );
		}
		if ( !\is_readable( $path ) ) {
			throw new \Exception( "File isn't readable: ".$path ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: caught by ProcessQueueItem, which writes it to the error log and records it as a scan error; not shown directly.
		}
		$this->reset();
		$this->path = $path;
		return $this;
	}

	protected function reset() :self {
		$this->content = null;
		$this->path = null;
		return $this;
	}
}