<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles;

/**
 * A signed file that failed a check, with a stable reason code. Whatever was stored before stays in place.
 */
final class SignedFileRefused extends \RuntimeException {

	public function __construct( public readonly string $reason ) {
		parent::__construct( $reason );
	}
}
