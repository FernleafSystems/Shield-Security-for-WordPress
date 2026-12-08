<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Utilities\SignedFiles;

/**
 * An envelope whose signature verified under a trusted key: the payload bytes exactly as they were signed.
 */
final class VerifiedEnvelope {

	public function __construct(
		public readonly string $keyId,
		public readonly int $epoch,
		public readonly string $payload
	) {
	}
}
