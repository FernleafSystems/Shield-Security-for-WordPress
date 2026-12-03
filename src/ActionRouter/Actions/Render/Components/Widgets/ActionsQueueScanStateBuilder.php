<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\{
	ActionsQueueScanAssetCardsBuilder,
	ScanResultsDisplayOptions,
	ScansResultsRailTabAvailability
};
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Ops\GetPendingFileLockDisplays;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Lib\FileLocker\Ops\LoadFileLocks;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\HackGuard\Scan\Results\Counts;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\Tool\WordpressReleaseChannel;

/**
 * @phpstan-type RailTabAvailability array{
 *   is_available:bool,
 *   show_in_actions_queue:bool,
 *   disabled_message:string,
 *   disabled_status:string
 * }
 * @phpstan-type ActionsQueueScanRowState 'clean'|'waiting'|'needs_attention'
 * @phpstan-type ActionsQueueScanRow array{
 *   key:string,
 *   zone:'scans',
 *   label:string,
 *   text:string,
 *   count:int,
 *   severity:string,
 *   state:ActionsQueueScanRowState,
 *   href:string,
 *   action:string,
 *   target:string
 * }
 * @phpstan-type ActionsQueueScanState array{
 *   rows:list<ActionsQueueScanRow>
 * }
 */
class ActionsQueueScanStateBuilder {

	use PluginControllerConsumer;

	private ?ScansResultsRailTabAvailability $tabAvailability = null;
	private ?Counts $displayCounts = null;
	private ?ActionsQueueScanAssetCardsBuilder $scanAssetCardsBuilder = null;
	private ?ScanResultsDisplayOptions $queueScanResultsOptions = null;

	/**
	 * Where each kind of scan stands, for every place that shows it: the attention list and its counts, and the
	 * Actions Queue's rows, failing or passing. A kind this site can scan has a row in one of three states: clean,
	 * waiting (File Locker before its first locks are made) or needs attention. A kind that isn't in the plan or is
	 * switched off, by ScansResultsRailTabAvailability, has no row. Critical files left unlocked have a row of their
	 * own, which needs attention, while no locked file has changed.
	 *
	 * Each row's count is how many things there are to put right, which every count of scan findings adds up:
	 * one for each malware result and each changed locked file, one for each plugin or theme with changed
	 * files, vulnerable or abandoned, and one for WordPress's files however many have changed. How many
	 * files lie behind a row is for its text and what it opens to say.
	 * @return ActionsQueueScanState
	 */
	public function build() :array {
		/** @var list<ActionsQueueScanRow> $rows */
		$rows = [];

		$this->appendWordpressState( $rows );
		$this->appendAssetState( $rows, 'plugins' );
		$this->appendAssetState( $rows, 'themes' );
		$this->appendVulnerabilityStates( $rows );
		$this->appendMalwareState( $rows );
		$this->appendFileLockerState( $rows );

		return [
			'rows' => $rows,
		];
	}

	/**
	 * The WP root and wp-content areas file their findings here too, so this kind is scanned when any of them is,
	 * its findings aren't called core files, and a clean row claims core files were checked only when they were.
	 * @param list<ActionsQueueScanRow> $rows
	 */
	private function appendWordpressState( array &$rows ) :void {
		if ( !$this->isKindAvailable( 'wordpress' ) ) {
			return;
		}

		$fileCount = $this->getDisplayCounts()->countWPFiles();
		if ( $fileCount > 0 ) {
			$text = \sprintf(
				/* translators: %s: number of files */
				_n( '%s file needs review.', '%s files need review.', $fileCount, 'wp-simple-firewall' ),
				$fileCount
			);
		}
		elseif ( self::con()->comps->scans->AFS()->isScanEnabledWpCore() ) {
			$text = __( 'All WordPress Core files appear to be clean and unmodified.', 'wp-simple-firewall' );
		}
		else {
			$text = __( 'Nothing found that needs review.', 'wp-simple-firewall' );
		}

		$rows[] = $this->buildScanRow(
			'wp_files',
			$this->scanSectionLabel( 'wordpress' ),
			\min( 1, $fileCount ),
			$text,
			( new WordpressReleaseChannel() )->isDevelopmentBuild()
				? __( 'Review', 'wp-simple-firewall' )
				: __( 'Repair', 'wp-simple-firewall' )
		);
	}

	/**
	 * @param list<ActionsQueueScanRow> $rows
	 */
	private function appendAssetState( array &$rows, string $tabKey ) :void {
		if ( !$this->isKindAvailable( $tabKey ) ) {
			return;
		}

		$isPlugins = $tabKey === 'plugins';
		$count = \count( $this->getScanAssetCardsBuilder()->buildSummaryRecords(
			$isPlugins ? 'plugin' : 'theme',
			$this->getQueueScanResultsOptions()->activeOnly()
		) );

		if ( $count > 0 ) {
			$text = \sprintf(
				$isPlugins ?
					/* translators: %s: number of plugins */
					_n( '%s plugin needs review.', '%s plugins need review.', $count, 'wp-simple-firewall' ) :
					/* translators: %s: number of themes */
					_n( '%s theme needs review.', '%s themes need review.', $count, 'wp-simple-firewall' ),
				$count
			);
		}
		else {
			$text = $isPlugins
				? __( 'All plugin files appear to be valid.', 'wp-simple-firewall' )
				: __( 'All theme files appear to be valid.', 'wp-simple-firewall' );
		}

		$rows[] = $this->buildScanRow(
			$isPlugins ? 'plugin_files' : 'theme_files',
			$this->scanSectionLabel( $tabKey ),
			$count,
			$text,
			__( 'Repair', 'wp-simple-firewall' )
		);
	}

	/**
	 * @param list<ActionsQueueScanRow> $rows
	 */
	private function appendVulnerabilityStates( array &$rows ) :void {
		if ( $this->isKindAvailable( 'vulnerabilities' ) ) {
			$vulnerableAssetsCount = $this->getDisplayCounts()->countDistinctVulnerableAssets();
			$rows[] = $this->buildScanRow(
				'vulnerable_assets',
				$this->scanSectionLabel( 'vulnerabilities' ),
				$vulnerableAssetsCount,
				$vulnerableAssetsCount > 0
					? \sprintf(
						/* translators: %s: number of vulnerable assets */
						_n( '%s vulnerable asset detected.', '%s vulnerable assets detected.', $vulnerableAssetsCount, 'wp-simple-firewall' ),
						$vulnerableAssetsCount
					)
					: __( "There doesn't appear to be any plugins or themes with known vulnerabilities.", 'wp-simple-firewall' ),
				__( 'Update', 'wp-simple-firewall' )
			);
		}

		if ( $this->isKindAvailable( 'abandoned' ) ) {
			$abandonedAssetsCount = $this->getDisplayCounts()->countDistinctAbandonedAssets();
			$rows[] = $this->buildScanRow(
				'abandoned',
				$this->scanSectionLabel( 'abandoned' ),
				$abandonedAssetsCount,
				$abandonedAssetsCount > 0
					? \sprintf(
						/* translators: %s: number of abandoned assets */
						_n( '%s abandoned asset detected.', '%s abandoned assets detected.', $abandonedAssetsCount, 'wp-simple-firewall' ),
						$abandonedAssetsCount
					)
					: __( "There doesn't appear to be any abandoned assets on your site.", 'wp-simple-firewall' ),
				__( 'Update', 'wp-simple-firewall' )
			);
		}
	}

	/**
	 * @param list<ActionsQueueScanRow> $rows
	 */
	private function appendMalwareState( array &$rows ) :void {
		if ( !$this->isKindAvailable( 'malware' ) ) {
			return;
		}

		$count = $this->getDisplayCounts()->countMalware();
		$rows[] = $this->buildScanRow(
			'malware',
			$this->scanSectionLabel( 'malware' ),
			$count,
			$count > 0
				? \sprintf(
					/* translators: %s: number of malware issues */
					_n( '%s potential malware issue detected.', '%s potential malware issues detected.', $count, 'wp-simple-firewall' ),
					$count
				)
				: __( "There doesn't appear to be any PHP malware files on your site.", 'wp-simple-firewall' ),
			__( 'Review', 'wp-simple-firewall' )
		);
	}

	/**
	 * Changed locked files need attention. Without any, File Locker is waiting while its first locks are still being
	 * made, and clean once they are. Critical files left unlocked are for review, but changes to locked files come
	 * first.
	 * @param list<ActionsQueueScanRow> $rows
	 */
	private function appendFileLockerState( array &$rows ) :void {
		$changedCount = 0;
		if ( $this->isKindAvailable( 'file_locker' ) ) {
			$changedCount = $this->getProblemFileLockerCount();
			$pendingCount = $changedCount === 0 ? $this->getPendingFileLockerCount() : 0;
			if ( $changedCount > 0 ) {
				$text = \sprintf(
					/* translators: %s: number of locked files */
					_n( '%s locked file needs review.', '%s locked files need review.', $changedCount, 'wp-simple-firewall' ),
					$changedCount
				);
			}
			elseif ( $pendingCount > 0 ) {
				$text = $this->describePendingFileLockerCount( $pendingCount );
			}
			else {
				$text = __( "Locked files don't appear to have any changes that need review.", 'wp-simple-firewall' );
			}
			$rows[] = $this->buildScanRow(
				'file_locker',
				$this->scanSectionLabel( 'file_locker' ),
				$changedCount,
				$text,
				__( 'Review', 'wp-simple-firewall' ),
				$pendingCount > 0
			);
		}

		$unlocked = $changedCount === 0 ? $this->getTabAvailabilityBuilder()->fileLockerReviewState() : null;
		if ( $unlocked !== null ) {
			$rows[] = [
				'key'      => 'file_locker_unlocked',
				'zone'     => 'scans',
				'label'    => $this->scanSectionLabel( 'file_locker' ),
				'text'     => $unlocked[ 'message' ],
				'count'    => $unlocked[ 'not_locked_count' ],
				'severity' => 'warning',
				'state'    => 'needs_attention',
				'href'     => self::con()->plugin_urls->actionsQueueScans(),
				'action'   => __( 'Review', 'wp-simple-firewall' ),
				'target'   => '',
			];
		}
	}

	/**
	 * A kind with anything to put right is critical: every scan finding belongs in the Actions Queue's critical
	 * bucket. Otherwise it's clean, or waiting.
	 * @return ActionsQueueScanRow
	 */
	private function buildScanRow(
		string $key,
		string $label,
		int $count,
		string $text,
		string $action,
		bool $isWaiting = false
	) :array {
		if ( $count > 0 ) {
			$state = 'needs_attention';
		}
		else {
			$state = $isWaiting ? 'waiting' : 'clean';
		}
		return [
			'key'      => $key,
			'zone'     => 'scans',
			'label'    => $label,
			'text'     => $text,
			'count'    => $count,
			'severity' => $count > 0 ? 'critical' : 'good',
			'state'    => $state,
			'href'     => self::con()->plugin_urls->actionsQueueScans(),
			'action'   => $action,
			'target'   => '',
		];
	}

	/**
	 * Whether this site scans for a kind and lists it in the Actions Queue: in the plan, and switched on.
	 */
	private function isKindAvailable( string $tabKey ) :bool {
		$availability = $this->getTabAvailability( $tabKey );
		return $availability[ 'is_available' ] && $availability[ 'show_in_actions_queue' ];
	}

	protected function getProblemFileLockerCount() :int {
		return \count( ( new LoadFileLocks() )->withProblems() );
	}

	protected function getPendingFileLockerCount() :int {
		return $this->pendingFileLockDisplays()->count();
	}

	protected function describePendingFileLockerCount( int $pendingCount ) :string {
		return $this->pendingFileLockDisplays()->describeCount( $pendingCount );
	}

	/**
	 * @return RailTabAvailability
	 */
	private function getTabAvailability( string $tabKey ) :array {
		return $this->getTabAvailabilityBuilder()->build( $tabKey );
	}

	private function getTabAvailabilityBuilder() :ScansResultsRailTabAvailability {
		if ( $this->tabAvailability === null ) {
			$this->tabAvailability = new ScansResultsRailTabAvailability();
		}

		return $this->tabAvailability;
	}

	private function getDisplayCounts() :Counts {
		if ( $this->displayCounts === null ) {
			$this->displayCounts = self::con()->comps->scans->getScanResultsCount();
		}

		return $this->displayCounts;
	}

	private function getScanAssetCardsBuilder() :ActionsQueueScanAssetCardsBuilder {
		if ( $this->scanAssetCardsBuilder === null ) {
			$this->scanAssetCardsBuilder = new ActionsQueueScanAssetCardsBuilder();
		}

		return $this->scanAssetCardsBuilder;
	}

	private function getQueueScanResultsOptions() :ScanResultsDisplayOptions {
		if ( $this->queueScanResultsOptions === null ) {
			$this->queueScanResultsOptions = new ScanResultsDisplayOptions();
		}

		return $this->queueScanResultsOptions;
	}

	private function scanSectionLabel( string $tabKey ) :string {
		return PluginNavs::actionsQueueScanDefinitions()[ $tabKey ][ 'label' ];
	}

	private function pendingFileLockDisplays() :GetPendingFileLockDisplays {
		return new GetPendingFileLockDisplays();
	}
}
