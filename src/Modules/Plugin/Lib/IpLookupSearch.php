<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

class IpLookupSearch {

	use PluginControllerConsumer;

	private const MAX_TERMS = 5;

	/**
	 * @return string[]
	 */
	public function findMatchingIps( string $terms, int $limit = 0 ) :array {
		$ipTerms = \array_filter(
			\array_map( '\trim', \explode( ' ', $terms ) ),
			static function ( string $term ) :bool {
				return \preg_match( '#^[\d.]{3,}$#i', $term ) === 1
					   // Hex without a ":" is looked up as a whole address in binary, so only an IPv4 (8) or IPv6
					   // (32) count of hex digits can match; anything else ("2fa", "cafe") is a word.
					   || \preg_match( '#^(?=.{3,})[\da-f]*:[\da-f:]*$#i', $term ) === 1
					   || \preg_match( '#^([\da-f]{8}|[\da-f]{32})$#i', $term ) === 1;
			}
		);

		if ( empty( $ipTerms ) ) {
			return [];
		}
		// Each term is a search of its own; a few is as many as anyone looks for at once.
		$ipTerms = \array_slice( \array_unique( $ipTerms ), 0, self::MAX_TERMS );

		$matchedIps = [];
		$dbhIPs = self::con()->db_con->ips;
		$table = $dbhIPs->getTableSchema()->table;
		$limit = \max( 0, $limit );

		foreach ( $ipTerms as $ipTerm ) {
			if ( $limit > 0 && \count( $matchedIps ) >= $limit ) {
				break;
			}

			$selector = $dbhIPs->getQuerySelector();
			if ( $limit > 0 ) {
				$selector->setLimit( \max( 1, $limit - \count( $matchedIps ) ) );
			}

			if ( \preg_match( '#[.:]#', $ipTerm ) === 1 || \ctype_digit( $ipTerm ) ) {
				$selector->addRawWhere( [
					\sprintf( 'INET6_NTOA(`%s`.`ip`)', $table ),
					'LIKE',
					"'%$ipTerm%'"
				] );
			}
			else {
				$selector->addRawWhere( [
					\sprintf( '`%s`.`ip`', $table ),
					'=',
					"X'$ipTerm'"
				] );
			}

			$ips = $selector->queryWithResult();
			foreach ( \is_array( $ips ) ? $ips : [] as $ipRecord ) {
				if ( \is_string( $ipRecord->ip ?? null ) && $ipRecord->ip !== '' ) {
					$matchedIps[ $ipRecord->ip ] = true;
				}
			}
		}

		$results = \array_keys( $matchedIps );
		\natsort( $results );
		$results = \array_values( $results );
		return $limit > 0
			? \array_slice( $results, 0, $limit )
			: $results;
	}
}
