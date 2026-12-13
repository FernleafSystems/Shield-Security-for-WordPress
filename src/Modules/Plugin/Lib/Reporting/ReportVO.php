<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Reporting;

use FernleafSystems\Utilities\Data\Adapter\DynPropertiesClass;
use FernleafSystems\Wordpress\Plugin\Shield\DBs\Reports\Ops\Record;

/**
 * @phpstan-import-type AlertDigest from BuildAlertDigestContract
 * @phpstan-import-type InfoHeadlineContract from BuildInfoHeadlineContract
 *
 * @property string       $type
 * @property string       $interval
 * @property int          $start_at
 * @property int          $end_at
 * @property int          $previous_start_at
 * @property int          $previous_end_at
 * @property array        $areas
 * @property array        $areas_data
 * @property array{}|AlertDigest $alert_digest
 * @property array{}|InfoHeadlineContract $info_headline
 * @property string       $title
 * @property string       $content
 */
class ReportVO extends DynPropertiesClass {

	public ?Record $record = null;

	public function __get( string $key ) {
		$value = parent::__get( $key );
		switch ( $key ) {
			case 'title':
			case 'content':
				$value = \trim( \is_string( $value ) ? $value : '' );
				break;
			case 'start_at':
			case 'end_at':
			case 'previous_start_at':
			case 'previous_end_at':
				$value = (int)$value;
				break;
			case 'alert_digest':
			case 'info_headline':
			case 'areas_data':
			case 'areas':
				if ( !\is_array( $value ) ) {
					$value = [];
				}
				break;
			default:
				break;
		}
		return $value;
	}
}
