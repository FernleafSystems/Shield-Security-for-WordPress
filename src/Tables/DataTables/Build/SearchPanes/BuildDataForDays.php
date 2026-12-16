<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tables\DataTables\Build\SearchPanes;

use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

class BuildDataForDays {

	public const ZERO_DATE_FORMAT = 'never';
	/** must be this date format for parsing query */
	public const STANDARD_DATE_FORMAT = 'Y-m-d';

	public function buildFromOldestToNewest( int $oldest, ?int $newest = null ) :array {
		$days = [];

		$day = $newest ?? Services::Request()->ts();

		$dateFormat = Services::WpGeneral()->getOption( 'date_format' );
		do {
			$stdFormat = (string)\wp_date( 'Y-m-d', $day );
			$days[ $stdFormat ] = [
				'label' => (string)\wp_date( $dateFormat, $day ),
				'value' => $stdFormat,
			];
			$day = Timestamp::Shift( $day, '-1 day' );
		} while ( $day > $oldest );

		return $days;
	}

	public function build( array $timestamps ) :array {
		$days = [];
		$dateFormat = Services::WpGeneral()->getOption( 'date_format' );
		foreach ( \array_map( '\intval', $timestamps ) as $ts ) {
			if ( empty( $ts ) ) {
				$label = __( 'Never', 'wp-simple-firewall' );
				$stdFormat = self::ZERO_DATE_FORMAT;
			}
			else {
				$label = (string)\wp_date( $dateFormat, $ts );
				/** must be this date format for parsing query */
				$stdFormat = (string)\wp_date( self::STANDARD_DATE_FORMAT, $ts );
			}

			if ( !isset( $days[ $stdFormat ] ) ) {
				$days[ $stdFormat ] = [
					'label' => $label,
					'value' => $stdFormat,
				];
			}
		}
		return \array_values( $days );
	}
}