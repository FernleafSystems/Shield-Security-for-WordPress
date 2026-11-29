<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

use FernleafSystems\Wordpress\Plugin\Shield\Zones\Common\EnumEnabledStatus;

class FileScanning extends Base {

	public function title() :string {
		return __( 'WordPress File Scanning', 'wp-simple-firewall' );
	}

	public function subtitle() :string {
		return __( 'Regularly scan the WordPress filesystem for infections, suspicious code, or unexpected changes.', 'wp-simple-firewall' );
	}

	public function attentionGuidance() :array {
		if ( !$this->fileScanningStates()[ 'afs_enabled' ] ) {
			$action = __( 'Turn on automatic file scanning', 'wp-simple-firewall' );
		}
		elseif ( $this->isTempFolderMissing() ) {
			$action = __( 'Get plugin and theme file scanning working', 'wp-simple-firewall' );
		}
		else {
			$action = __( 'Scan WordPress core, plugin and theme files', 'wp-simple-firewall' );
		}
		return [
			'action' => $action,
			'why'    => __( 'File scanning finds files that have been changed or added, such as malicious code slipped into a plugin. Without it, a hacked file can go unnoticed.', 'wp-simple-firewall' ),
		];
	}

	/**
	 * Plugin and theme files are compared using copies kept in a temporary folder. The fix is a setting in another
	 * topic, so this is said about the file scanning panel as a whole. It only matters to a site whose plan scans
	 * them and that has chosen to: without the folder, scanning them reads as off.
	 */
	private function isTempFolderMissing() :bool {
		$con = self::con();
		return !$con->cache_dir_handler->exists()
			   && $con->caps->canScanPluginsThemesLocal()
			   && !empty( \array_intersect( [ 'plugins', 'themes' ], $con->comps->scans->AFS()->getFileScanAreas() ) );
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
		elseif ( $this->isTempFolderMissing() ) {
			$status[ 'level' ] = EnumEnabledStatus::OKAY;
			$status[ 'exp' ][] = sprintf(
				/* translators: %s: plugin name */
				__( "Plugin and theme files can't be scanned because %s couldn't create a temporary folder.", 'wp-simple-firewall' ),
				self::con()->labels->Name
			);
		}
		if ( $states[ 'afs_enabled' ] ) {
			if ( empty( \array_filter( \array_intersect_key(
				$states[ 'scan_controls' ],
				\array_filter(
					$this->scanControlDefinitions(),
					static fn( array $definition ) :bool => !empty( $definition[ 'is_primary' ] )
				)
			) ) ) ) {
				$status[ 'level' ] = empty( \array_filter( $states[ 'scan_controls' ] ) )
					? EnumEnabledStatus::BAD
					: EnumEnabledStatus::OKAY;
				$status[ 'exp' ][] = $this->explanationFixedBy( __( 'No primary WordPress file coverage is enabled.', 'wp-simple-firewall' ), 'file_scan_areas' );
			}
			elseif ( !empty( $this->unscannedAreasInPlan( $states[ 'scan_controls' ] ) ) ) {
				$status[ 'exp' ][] = $this->saidOnly( $this->explanationFixedBy( __( "It's recommended to scan all areas.", 'wp-simple-firewall' ), 'file_scan_areas' ) );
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
	 *   scan_controls:array<string,bool>,
	 *   repair_controls:array<string,bool>
	 * }
	 */
	private function fileScanningStates() :array {
		$afs = self::con()->comps->scans->AFS();
		$scanAreas = $afs->getFileScanAreas();
		$afsEnabled = $this->resolveBooleanMethod( $afs, 'isEnabled', false );

		$scanControls = [];
		foreach ( $this->scanControlDefinitions() as $areaKey => $definition ) {
			$scanControls[ $areaKey ] = $this->resolveBooleanMethod(
				$afs,
				$definition[ 'method' ],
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
			'scan_controls'    => $scanControls,
			'repair_controls'  => $repairControls,
		];
	}

	/**
	 * The areas this site's plan lets it scan that aren't being scanned.
	 * @param array<string,bool> $scanControls
	 * @return list<string>
	 */
	private function unscannedAreasInPlan( array $scanControls ) :array {
		$opts = self::con()->opts;
		return \array_values( \array_filter(
			\array_keys( $this->scanControlDefinitions() ),
			static fn( string $areaKey ) :bool => !$scanControls[ $areaKey ]
												  && $opts->optValueHasAccess( 'file_scan_areas', $areaKey )
		) );
	}

	/**
	 * @return array<string,array{
	 *   is_primary:bool,
	 *   method:string
	 * }>
	 */
	private function scanControlDefinitions() :array {
		return [
			'malware_php' => [
				'is_primary' => true,
				'method'     => 'isEnabledMalwareScanPHP',
			],
			'wp' => [
				'is_primary' => true,
				'method'     => 'isScanEnabledWpCore',
			],
			'plugins' => [
				'is_primary' => true,
				'method'     => 'isScanEnabledPlugins',
			],
			'themes' => [
				'is_primary' => true,
				'method'     => 'isScanEnabledThemes',
			],
			'wpcontent' => [
				'is_primary' => false,
				'method'     => 'isScanEnabledWpContent',
			],
			'wproot' => [
				'is_primary' => false,
				'method'     => 'isScanEnabledWpRoot',
			],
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
