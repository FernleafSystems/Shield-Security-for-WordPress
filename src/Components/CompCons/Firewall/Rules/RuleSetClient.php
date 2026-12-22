<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\Firewall\Rules;

/**
 * Asks the API for the rule set of this Shield's schema. No token, query string or site detail is sent, so every
 * site, free or Pro, asks for the same URL and Cloudflare answers from one cached copy.
 */
class RuleSetClient {

	public const BASE_URL = 'https://api.orlesecurity.com/api/apto/v1/client-rules';

	private const TIMEOUT = 15;

	/**
	 * @return string|null the response body when the API answers with a rule set; null for any other answer, which
	 *                     leaves the stored set as it is
	 */
	public function fetch( string $shieldVersion ) :?string {
		return $this->download( '/firewall/'.Schema::VERSION, $shieldVersion, Schema::MAX_BYTES );
	}

	public function fetchNoise( string $shieldVersion, int $limit ) :?string {
		return $this->download( '/noise/1', $shieldVersion, $limit );
	}

	private function download( string $path, string $shieldVersion, int $limit ) :?string {
		$response = wp_remote_get( self::BASE_URL.$path, [
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'user-agent'          => 'Shield/'.$shieldVersion,
			// One byte over the limit, so an oversized file is refused rather than silently cut short.
			'limit_response_size' => $limit + 1,
		] );
		if ( is_wp_error( $response ) || (int)wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return null;
		}
		$body = wp_remote_retrieve_body( $response );
		return \is_string( $body ) && $body !== '' && \strlen( $body ) <= $limit ? $body : null;
	}
}
