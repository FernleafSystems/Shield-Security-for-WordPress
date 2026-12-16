<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\FileScanAreas;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class FileScanning extends Base {

	public function title() :string {
		return __( 'WordPress File Scanning', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Regularly scan the WordPress filesystem for infections, suspicious code, or unexpected changes.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		$afs = self::con()->comps->scans->AFS();
		if ( !$afs->isEnabled() ) {
			$action = __( 'Turn on automatic file scanning', 'wp-simple-firewall' );
		}
		else {
			$selected = $afs->getFileScanAreas();
			$action = $this->isTempFolderMissing( $selected )
				? __( 'Restore the temporary folder for file scanning', 'wp-simple-firewall' )
				: $this->scanRecommendation( $selected );
		}
		return [
			'action' => $action,
			'why'    => __( 'File scanning helps you spot unexpected changes to your site. Without it, a hacked file can go unnoticed.', 'wp-simple-firewall' ),
		];
	}

	/**
	 * Plugin and theme files are compared using copies kept in a temporary folder. The fix is a setting in another
	 * topic, so this is said about the file scanning panel as a whole. It only matters to a site whose plan scans
	 * them and that has chosen to: without the folder, scanning them reads as off.
	 * @param list<string> $selected
	 */
	private function isTempFolderMissing( array $selected ) :bool {
		return !empty( \array_intersect( [ 'plugins', 'themes' ], $selected ) ) && !self::con()->cache_dir_handler->exists();
	}

	/**
	 * Scanning off, or scanning nothing at all, is Critical. Scanning without any of the main areas is Important,
	 * as is plugin and theme scanning failing because the temporary folder can't be made: a failure, not a choice.
	 * Which other areas are scanned or repaired is only said.
	 */
	protected function status() :array {
		$states = $this->fileScanningStates();
		$status = parent::status();
		$status[ 'level' ] = EnumEnabledStatus::GOOD;

		if ( !$states[ 'afs_enabled' ] ) {
			$status[ 'level' ] = EnumEnabledStatus::BAD;
			$status[ 'exp' ][] = $this->explanationFixedBy( __( 'Automatic file scanning is disabled.', 'wp-simple-firewall' ), 'enable_core_file_integrity_scan' );
		}
		elseif ( $this->isTempFolderMissing( $states[ 'selected' ] ) ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = sprintf(
				/* translators: %s: plugin name */
				__( "Plugin and theme files can't be scanned because %s couldn't create a temporary folder.", 'wp-simple-firewall' ),
				self::con()->labels->Name
			);
		}
		if ( $states[ 'afs_enabled' ] ) {
			$active = \array_keys( \array_filter( $states[ 'scan_controls' ] ) );
			if ( empty( \array_intersect( FileScanAreas::PRIMARY, $active ) ) ) {
				$status[ 'level' ] = empty( $active ) ? EnumEnabledStatus::BAD : EnumEnabledStatus::OKAY;
				$status[ 'exp' ][] = $this->explanationFixedBy( __( 'No primary WordPress file coverage is enabled.', 'wp-simple-firewall' ), 'file_scan_areas' );
			}
			else {
				$recommendation = $this->scanRecommendation( $states[ 'selected' ] );
				if ( $recommendation !== '' ) {
					$status[ 'exp' ][] = $this->saidOnly( $this->explanationFixedBy( $recommendation, 'file_scan_areas' ) );
				}
			}
		}

		foreach ( $this->repairControlDefinitions() as $areaKey => $definition ) {
			if ( empty( $states[ 'repair_controls' ][ $areaKey ] ) ) {
				$status[ 'exp' ][] = $this->saidOnly( $this->explanationFixedBy( $definition[ 'disabled_message' ], 'file_repair_areas' ) );
			}
		}

		return $status;
	}

	/**
	 * @return array{
	 *   afs_enabled:bool,
	 *   selected:list<string>,
	 *   scan_controls:array<string,bool>,
	 *   repair_controls:array<string,bool>
	 * }
	 */
	private function fileScanningStates() :array {
		$afs = self::con()->comps->scans->AFS();
		$scanAreas = $afs->getFileScanAreas();
		$afsEnabled = $this->resolveBooleanMethod( $afs, 'isEnabled', false );

		$scanControls = [];
		foreach ( $this->scanControlDefinitions() as $areaKey => $method ) {
			$scanControls[ $areaKey ] = $this->resolveBooleanMethod(
				$afs,
				$method,
				$afsEnabled && \in_array( $areaKey, $scanAreas, true )
			);
		}

		$repairControls = [];
		foreach ( $this->repairControlDefinitions() as $areaKey => $definition ) {
			$repairControls[ $areaKey ] = $this->resolveBooleanMethod(
				$afs,
				$definition[ 'method' ],
				!empty( $scanControls[ $definition[ 'scan_area' ] ] )
				&& \in_array( $areaKey, $this->selectedRepairAreas(), true )
			);
		}

		return [
			'afs_enabled'      => $afsEnabled,
			'selected'         => $scanAreas,
			'scan_controls'    => $scanControls,
			'repair_controls'  => $repairControls,
		];
	}

	/**
	 * Only recommend primary checks this site can enable. Discovery is always optional.
	 * @param list<string> $selected
	 */
	private function scanRecommendation( array $selected ) :string {
		$missing = $this->missingPrimaryAreas( $selected );
		if ( empty( $missing ) ) {
			return '';
		}
		$labels = FileScanAreas::labels();
		return \sprintf(
			/* translators: %s: list of file scans available on this plan */
			__( 'Enable scanning for %s.', 'wp-simple-firewall' ),
			wp_sprintf( '%l', \array_map( static fn( string $area ) :string => $labels[ $area ], $missing ) )
		);
	}

	/**
	 * @param list<string> $selected
	 * @return list<string>
	 */
	private function missingPrimaryAreas( array $selected ) :array {
		$opts = self::con()->opts;
		return \array_values( \array_filter(
			\array_diff( FileScanAreas::PRIMARY, $selected ),
			static fn( string $area ) :bool => $opts->optValueHasAccess( 'file_scan_areas', $area )
		) );
	}

	/** @return array<string,string> */
	private function scanControlDefinitions() :array {
		return [
			'malware_php' => 'isEnabledMalwareScanPHP',
			'wp'          => 'isScanEnabledWpCore',
			'plugins'     => 'isScanEnabledPlugins',
			'themes'      => 'isScanEnabledThemes',
			'wpcontent'   => 'isScanEnabledWpContent',
			'wproot'      => 'isScanEnabledWpRoot',
		];
	}

	/**
	 * @return array<string,array{
	 *   scan_area:string,
	 *   method:string,
	 *   disabled_message:string
	 * }>
	 */
	private function repairControlDefinitions() :array {
		return [
			'wp' => [
				'scan_area'        => 'wp',
				'method'           => 'isRepairFileWP',
				'disabled_message' => __( "WordPress core file auto-repair isn't enabled.", 'wp-simple-firewall' ),
			],
			'plugin' => [
				'scan_area'        => 'plugins',
				'method'           => 'isRepairFilePlugin',
				'disabled_message' => __( "Plugin file auto-repair isn't enabled.", 'wp-simple-firewall' ),
			],
			'theme' => [
				'scan_area'        => 'themes',
				'method'           => 'isRepairFileTheme',
				'disabled_message' => __( "Theme file auto-repair isn't enabled.", 'wp-simple-firewall' ),
			],
		];
	}

	/**
	 * @return list<string>
	 */
	private function selectedRepairAreas() :array {
		$areas = self::con()->opts->optGet( 'file_repair_areas' );
		return \is_array( $areas ) ? \array_values( \array_filter( $areas, 'is_string' ) ) : [];
	}
}
