<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Scans\Afs;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\Malware\Ops\Record;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Retrieve\WpContentFindings;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * @property string $path_full
 * @property string $path_fragment  - filesystem-service canonical file item ID
 * @property bool   $is_in_core
 * @property bool   $is_in_plugin
 * @property bool   $is_in_theme
 * @property bool   $is_in_wproot
 * @property bool   $is_in_wpcontent
 * @property bool   $is_checksumfail
 * @property bool   $is_unrecognised
 * @property bool   $is_unidentified
 * @property bool   $is_missing
 * @property bool   $is_mal
 * @property int    $malware_record_id
 * @property int    $malware_detected_at
 * @property string $malware_storage_error
 * @property string $ptg_slug
 * @property string $asset_version
 * @property string $comparison_basis
 * @property string $checksum_sha256
 */
class ResultItem extends \FernleafSystems\Wordpress\Plugin\Shield\Scans\Base\FileResultItem {

	use PluginControllerConsumer;

	private ?Record $record = null;

	private bool $recordLoaded = false;

	/**
	 * The independent file finding for the table and the file overview. Keep the raw
	 * discovery flag for rescans, even while a malware assessment owns the result.
	 * @return 'unrecognised'|'missing'|'modified'|'unidentified'|''
	 */
	public function getFileFinding() :string {
		if ( $this->is_unrecognised ) {
			return 'unrecognised';
		}
		if ( $this->is_missing ) {
			return 'missing';
		}
		if ( $this->is_checksumfail ) {
			return 'modified';
		}
		if ( $this->is_mal && WpContentFindings::isDiscovery( $this->getRawData() ) ) {
			return '';
		}
		return $this->is_unidentified ? 'unidentified' : '';
	}

	public function getStatuses() :array {
		$statuses = [];
		$finding = $this->getFileFinding();
		if ( $finding !== 'unrecognised' && $this->is_mal && !MalwareFinding::isPredictedClean( $this ) ) {
			$statuses[] = 'malware';
		}
		elseif ( $finding !== '' ) {
			$statuses[] = $finding;
		}
		elseif ( $this->is_mal ) {
			$statuses[] = 'predicted_clean';
		}

		if ( $this->VO->isRepaired() ) {
			$statuses[] = 'repaired';
		}
		elseif ( $this->VO->isDeleted() ) {
			$statuses[] = 'deleted';
		}

		if ( $this->VO->ignored_at > 0 ) {
			$statuses[] = 'ignored';
		}

		return empty( $statuses ) ? [ 'unknown' ] : $statuses;
	}

	public function getStatusForHuman() :array {
		return \array_intersect_key( [
			'unrecognised'    => __( 'Unrecognised', 'wp-simple-firewall' ),
			'malware'         => __( 'Potential Malware', 'wp-simple-firewall' ),
			'predicted_clean' => __( 'Predicted clean', 'wp-simple-firewall' ),
			'missing'         => __( 'Missing', 'wp-simple-firewall' ),
			'modified'        => __( 'Modified', 'wp-simple-firewall' ),
			'unidentified'    => __( 'Unidentified', 'wp-simple-firewall' ),
			'repaired'        => __( 'Repaired', 'wp-simple-firewall' ),
			'deleted'         => __( 'Deleted', 'wp-simple-firewall' ),
			'ignored'         => __( 'Ignored', 'wp-simple-firewall' ),
			'unknown'         => __( 'Unknown', 'wp-simple-firewall' ),
		], \array_flip( $this->getStatuses() ) );
	}

	public function hasNonMalwareFinding() :bool {
		foreach ( MalwareFinding::NON_MALWARE_FINDINGS as $key ) {
			if ( $this->{$key} ) {
				return true;
			}
		}
		return false;
	}

	public function getMalwareRecord() :?Record {
		if ( !$this->recordLoaded ) {
			$this->recordLoaded = true;
			$this->record = null;
			if ( $this->malware_record_id > 0 ) {
				$id = (int)$this->malware_record_id;
				$this->record = self::con()->db_con->malware->getQuerySelector()->forResults( [ $id ] )[ $id ] ?? null;
			}
		}
		return $this->record;
	}

	public function setMalwareRecord( ?Record $record ) :self {
		$this->record = $record;
		$this->recordLoaded = true;
		return $this;
	}

	public function __get( string $key ) {
		$value = parent::__get( $key );

		switch ( $key ) {
			case 'path_full':
				if ( empty( $value ) ) {
					$pathFragment = (string)$this->path_fragment;
					$value = Services::WpFs()->isAbsPath( $pathFragment )
						? $pathFragment
						: path_join( wp_normalize_path( ABSPATH ), $pathFragment );
				}
				break;
			case 'mal_sig':
				$value = \base64_decode( $value );
				break;
			default:
				break;
		}

		if ( \preg_match( '/^is_/i', $key ) ) {
			$value = (bool)$value;
		}

		return $value;
	}

	public function __set( string $key, $value ) {
		switch ( $key ) {
			case 'mal_sig':
				$value = \base64_encode( $value );
				break;
			default:
				break;
		}

		if ( \preg_match( '/^is_/i', $key ) ) {
			$value = (bool)$value;
		}

		parent::__set( $key, $value );
	}
}
