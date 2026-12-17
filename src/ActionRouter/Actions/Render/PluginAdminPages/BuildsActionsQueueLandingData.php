<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\ActionData;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\MaintenanceAlertsTurnOff;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\PluginSetUiPreference;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\OffCanvas\ZoneComponentConfig;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets\MaintenanceIssueStateProvider;
use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\ScanResultsLagWarning;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\UiPreferences;
use FernleafSystems\Wordpress\Plugin\Shield\Components\CompCons\SiteQuery\BuildAttentionItems;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Component\Modules\ModuleScans;
use FernleafSystems\Wordpress\Services\Utilities\Time\Timestamp;

/**
 * @phpstan-import-type AttentionQuery from BuildAttentionItems
 * @phpstan-import-type AssessmentRowsByZone from ActionsQueueLandingAssessmentBuilder
 * @phpstan-import-type BucketData from ActionsQueueBucketsBuilder
 * @phpstan-import-type HealthyRow from ActionsQueueBucketsBuilder
 * @phpstan-import-type LandingViewData from ActionsQueueLandingViewBuilder
 */
trait BuildsActionsQueueLandingData {

	private ?array $actionsQueueAttentionQueryCache = null;
	private ?array $actionsQueueAssessmentRowsByZoneCache = null;
	private ?array $actionsQueueLandingViewDataCache = null;
	private ?array $actionsQueueBucketsCache = null;
	private ?array $actionsQueueHealthyRowsCache = null;

	/**
	 * @return AttentionQuery
	 */
	protected function getAttentionQuery() :array {
		if ( $this->actionsQueueAttentionQueryCache === null ) {
			$this->actionsQueueAttentionQueryCache = $this->buildAttentionQuery();
		}

		return $this->actionsQueueAttentionQueryCache;
	}

	/**
	 * @return AttentionQuery
	 */
	protected function buildAttentionQuery() :array {
		return self::con()->comps->site_query->attention();
	}

	/**
	 * @return AssessmentRowsByZone
	 */
	protected function getAssessmentRowsByZone() :array {
		if ( $this->actionsQueueAssessmentRowsByZoneCache === null ) {
			$this->actionsQueueAssessmentRowsByZoneCache = $this->buildAssessmentRowsByZone();
		}

		return $this->actionsQueueAssessmentRowsByZoneCache;
	}

	/**
	 * @return AssessmentRowsByZone
	 */
	protected function buildAssessmentRowsByZone() :array {
		return ( new ActionsQueueLandingAssessmentBuilder() )->build();
	}

	protected function buildSummarySubtext() :string {
		$warning = ( new ScanResultsLagWarning() )->getText();
		if ( $warning !== '' ) {
			return $warning;
		}

		$latestScanAt = (int)\max( self::con()->comps->site_query->latestCompletedScanTimestamps() );

		return $latestScanAt > 0
			? \sprintf(
				/* translators: %s: how long ago the last scan finished, such as "2 hours ago". */
				__( 'Last scan: %s', 'wp-simple-firewall' ),
				Timestamp::Relative( $latestScanAt )
			)
			: '';
	}

	/**
	 * @return LandingViewData
	 */
	protected function getLandingViewData() :array {
		if ( $this->actionsQueueLandingViewDataCache === null ) {
			$this->actionsQueueLandingViewDataCache = ( new ActionsQueueLandingViewBuilder() )
				->build( $this->getAttentionQuery(), $this->getAssessmentRowsByZone(), $this->buildSummarySubtext() );
		}

		return $this->actionsQueueLandingViewDataCache;
	}

	/**
	 * @return list<BucketData>
	 */
	protected function getBucketsData() :array {
		if ( $this->actionsQueueBucketsCache === null ) {
			$this->actionsQueueBucketsCache = ( new ActionsQueueBucketsBuilder() )
				->build( $this->getAttentionQuery(), $this->getAssessmentRowsByZone() );
		}

		return $this->actionsQueueBucketsCache;
	}

	/**
	 * @return list<HealthyRow>
	 */
	protected function getHealthyRowsData() :array {
		if ( $this->actionsQueueHealthyRowsCache === null ) {
			$this->actionsQueueHealthyRowsCache = ( new ActionsQueueBucketsBuilder() )
				->buildHealthyRows( $this->getAssessmentRowsByZone() );
		}

		return $this->actionsQueueHealthyRowsCache;
	}

	protected function hasDrilldownContent() :bool {
		return !empty( \array_filter(
			$this->getBucketsData(),
			static fn( array $bucket ) :bool => $bucket[ 'is_interactive' ]
		) );
	}

	/**
	 * The landing shows each lane's groups in place, so a group opens its results directly
	 * rather than through a separate lane page.
	 */
	protected function renderBucketsLayer() :string {
		$groupsBuilder = new ActionsQueueGroupsBuilder();
		$bucketGroups = [];
		foreach ( $this->getBucketsData() as $bucket ) {
			if ( $bucket[ 'is_interactive' ] ) {
				$bucketGroups[ $bucket[ 'key' ] ] = $groupsBuilder->build(
					$bucket[ 'key' ],
					$this->getAttentionQuery(),
					$this->getAssessmentRowsByZone()
				);
			}
		}

		$sections = ( new ActionsQueueLandingSectionsBuilder() )->build(
			$this->getBucketsData(),
			$bucketGroups,
			$this->getHealthyRowsData(),
			( new ActionsQueueGroupDefinitions() )->reviewMaintenanceAggregateGroupKeys()
		);

		return self::con()->comps->render
			->setTemplate( '/wpadmin/components/actions_queue/layer_buckets.twig' )
			->setData( [
				'sections'      => $sections,
				'view'          => ( new UiPreferences() )->get( UiPreferences::ACTIONS_QUEUE_VIEW ),
				'set_view_action_json' => ActionData::BuildJson( PluginSetUiPreference::class ),
				'alert_switches' => $this->buildMaintenanceAlertSwitches(),
				// Opens the Review Next Items setting beside the queue, which refreshes once it's saved.
				'review_config_action' => [
					'zone_component_action' => ZoneComponentConfig::SLUG,
					'zone_component_slug'   => ModuleScans::Slug(),
					'option_keys'           => MaintenanceIssueStateProvider::OPT_KEY_REPORTED_KINDS,
					'configure_panel'       => 'code:advanced',
				],
				'hrefs'         => [
					'scan_run' => self::con()->plugin_urls->scansRun(),
				],
				'strings'       => [
					'run_scans_tab' => __( 'Run scans', 'wp-simple-firewall' ),
					'view_label'    => __( 'Layout', 'wp-simple-firewall' ),
					'view_sections' => __( 'Sections', 'wp-simple-firewall' ),
					'view_tabs'     => __( 'Tabs', 'wp-simple-firewall' ),
					'review_config'  => __( 'Choose what Review next includes', 'wp-simple-firewall' ),
					'alerts'         => __( 'Alerts', 'wp-simple-firewall' ),
					'alerts_off'     => __( 'Off', 'wp-simple-firewall' ),
					'alerts_on'      => __( 'On', 'wp-simple-firewall' ),
					'alerts_turn_off' => __( 'Turn off alerts', 'wp-simple-firewall' ),
					'pro_pill'       => __( 'Shield Pro', 'wp-simple-firewall' ),
					'turned_off_pill' => __( 'Turned off', 'wp-simple-firewall' ),
					'compare_plans'  => __( 'Compare plans', 'wp-simple-firewall' ),
					'turn_on'        => __( 'Turn on', 'wp-simple-firewall' ),
					'review'         => _x( 'Review', 'Inspect a finding (action)', 'wp-simple-firewall' ),
					'more_info'      => __( 'More info', 'wp-simple-firewall' ),
					/* translators: %s: name of a link, such as "Manage Vulnerable Plugins" */
					'opens_new_tab'  => __( '%s (opens in a new tab)', 'wp-simple-firewall' ),
					'ignore_all'     => __( 'Ignore all', 'wp-simple-firewall' ),
					'stop_ignoring_all' => __( 'Stop ignoring all', 'wp-simple-firewall' ),
					/* translators: %s: how many of a group's items are ignored */
					'ignored_count'  => __( '(%s ignored)', 'wp-simple-firewall' ),
					/* translators: %s: how many items are ignored */
					'ignored_toggle' => __( '%s ignored', 'wp-simple-firewall' ),
				],
			] )
			->render();
	}

	/**
	 * The switch in the heading of each kind of plugin and theme housekeeping. Turning it off, once confirmed,
	 * leaves that kind out of Review next (the Review Next Items setting); the setting turns it back on. Configuration
	 * is listed under a heading of its own, with Ignore on its row, so it's left out only from the setting.
	 * @return array<string,array{action_json:string,confirm:string}>
	 */
	private function buildMaintenanceAlertSwitches() :array {
		$confirmations = [
			'wp_plugins_updates'  => __( 'Are you sure you want to turn off alerts for plugin updates?', 'wp-simple-firewall' ),
			'wp_themes_updates'   => __( 'Are you sure you want to turn off alerts for theme updates?', 'wp-simple-firewall' ),
			'wp_plugins_inactive' => __( 'Are you sure you want to turn off alerts for inactive plugins?', 'wp-simple-firewall' ),
			'wp_themes_inactive'  => __( 'Are you sure you want to turn off alerts for inactive themes?', 'wp-simple-firewall' ),
		];
		$wayBack = __( 'They will no longer be counted or reported. You can turn them back on in the Configure section, under Scans.', 'wp-simple-firewall' );

		$switches = [];
		foreach ( $confirmations as $kind => $confirmation ) {
			$switches[ $kind ] = [
				'action_json' => ActionData::BuildJson( MaintenanceAlertsTurnOff::class, true, [
					'maintenance_key' => $kind,
				] ),
				'confirm'     => $confirmation.' '.$wayBack,
			];
		}
		return $switches;
	}

	protected function buildActionsQueueOperatorRootStep() :array {
		$viewData = $this->getLandingViewData();
		$summary = $viewData[ 'summary' ];
		$statusOverview = $viewData[ 'status_overview' ];
		$totalItems = (int)( $summary[ 'total_items' ] ?? 0 );

		return [
			'breadcrumb_label' => __( 'Actions Queue', 'wp-simple-firewall' ),
			'title'            => __( 'Actions Queue', 'wp-simple-firewall' ),
			'summary'          => $statusOverview[ 'summary_text' ],
			'focus'            => $statusOverview[ 'subtext' ],
			'next_step'        => $this->hasDrilldownContent()
				? __( 'Open a group below to see its results and act on them.', 'wp-simple-firewall' )
				: __( 'Nothing requires your action right now.', 'wp-simple-firewall' ),
			'icon_class'       => $summary[ 'icon_class' ],
			'badge'            => $summary[ 'has_items' ]
				? \sprintf(
					/* translators: %s: number of items */
					_n( '%s item', '%s items', $totalItems, 'wp-simple-firewall' ),
					$totalItems
				)
				: __( 'All Clear', 'wp-simple-firewall' ),
			'badge_status'     => $summary[ 'severity' ],
			// The queue's chip in the breadcrumb is drawn after the queue's most severe item, as its sidebar item is.
			'color_key'        => $summary[ 'severity' ],
		];
	}

	protected function buildActionsQueueOperatorRootStepJson() :string {
		return OperatorChromeContract::encodeJson(
			OperatorChromeContract::normalizeStep( $this->buildActionsQueueOperatorRootStep() )
		);
	}
}
