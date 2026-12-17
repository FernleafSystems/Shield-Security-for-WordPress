<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\SecurityAdmin\Lib\SecurityAdmin\SecurityAdminDisableActionBuilder;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Zone\Secadmin;

/**
 * @phpstan-import-type ConfigureLandingTile from ConfigureLandingRenderContracts
 * @phpstan-import-type ConfigureExpandActionData from ConfigureLandingRenderContracts
 * @phpstan-import-type DiagnosisCollapsedExpandAction from ConfigureLandingRenderContracts
 * @phpstan-import-type DiagnosisContract from ConfigureLandingRenderContracts
 * @phpstan-import-type DiagnosisExpandAction from ConfigureLandingRenderContracts
 * @phpstan-import-type DiagnosisFinding from ConfigureLandingRenderContracts
 * @phpstan-import-type DetailAction from StatusDetailGroupsBuilder
 * @phpstan-import-type DetailGroup from StatusDetailGroupsBuilder
 * @phpstan-import-type DetailGroupRow from StatusDetailGroupsBuilder
 * @phpstan-import-type SecAdminGoalLink from SecurityAdminDisableActionBuilder
 */
class ConfigureZoneDiagnosisBuilder {

	use PluginControllerConsumer;

	private const IMPACT_MAP = [
		'control'  => 'Security Admin protects access to the plugin itself, so weak settings here can undermine every other control.',
		'attacks'  => 'Firewall, bot and IP controls decide how suspicious visitors are identified, allowed, or blocked across the site.',
		'code'     => 'Scan coverage determines how quickly file changes, malware signals, and vulnerable assets are surfaced.',
		'login'    => 'Login protections reduce credential abuse, brute force attempts, and weak sign-in workflows.',
		'accounts' => 'Account controls reduce account misuse and tighten how privileged users can operate.',
		'spam'     => 'SPAM controls reduce low-value submissions before they become moderation or abuse problems.',
		'harden'   => 'Hardening and HTTP headers strengthen the browser-facing security posture around transport and content handling.',
		'shield'   => 'General controls shape site-wide defaults and supporting security behaviour that other areas depend on.',
		'integrations' => 'Integrations connect Shield with MainWP and the plugins on the site, so their forms and logins are protected too.',
		'alerts'   => 'Reports and alerts control how site security activity is surfaced to administrators.',
	];

	private ?SecurityAdminDisableActionBuilder $securityAdminDisableActionBuilder;

	public function __construct( ?SecurityAdminDisableActionBuilder $securityAdminDisableActionBuilder = null ) {
		$this->securityAdminDisableActionBuilder = $securityAdminDisableActionBuilder;
	}

	/**
	 * @param ConfigureLandingTile $zoneTile
	 * @return DiagnosisContract
	 */
	public function build( array $zoneTile ) :array {
		$zoneKey = $zoneTile[ 'key' ];
		$zoneLabel = $zoneTile[ 'label' ];
		$detailGroups = $zoneTile[ 'panel' ][ 'detail_groups' ];
		$separatedRows = $this->splitRowsBySeverity( $detailGroups );
		$problemRows = $separatedRows[ 'problem' ];
		$reviewRows = $separatedRows[ 'review' ];
		$healthyRows = $separatedRows[ 'healthy' ];
		$firstIssue = $problemRows[ 0 ] ?? null;
		$isReviewState = $zoneKey === 'general' || \count( $problemRows ) < 1;

		$previewText = $this->buildPreviewText( $zoneTile, $firstIssue, $zoneLabel, $isReviewState );
		$nextMove = $isReviewState
			? $this->buildReviewNextMove( $zoneTile )
			: $this->buildIssueNextMove( $firstIssue, $zoneLabel );
		$riskContext = $this->buildRiskContext( $zoneTile, $previewText, $isReviewState );
		$problemFindings = $this->buildFindingsForSection( $problemRows, $zoneKey );
		$reviewFindings = $this->buildFindingsForSection( $reviewRows, $zoneKey );
		$healthyFindings = $this->buildFindingsForSection( $healthyRows, $zoneKey );
		$zoneBadge = $isReviewState
			? $this->buildReviewBadge( $zoneTile )
			: $this->buildFindingsBadge( \count( $problemFindings ) );
		if ( \count( $problemFindings ) === 0
			&& \count( $reviewFindings ) === 0
			&& \count( $healthyFindings ) === 0 ) {
			$reviewFindings[] = $this->buildFallbackReviewFinding( $zoneBadge, $zoneTile[ 'stat_line' ] );
		}
		$header = OperatorChromeContract::normalizeHeader( [
			'breadcrumb_label'   => $zoneLabel,
			'title'              => $zoneLabel,
			'meta'               => $zoneTile[ 'status_label' ],
			'summary'            => $riskContext,
			'focus'              => $previewText,
			'next_step'          => $nextMove,
			'icon_class'         => $zoneTile[ 'icon_class' ],
			'badge'              => $zoneBadge,
			'badge_status'       => $zoneTile[ 'status' ],
			'color_key'          => $zoneTile[ 'status' ],
		] );

		$zoneSelection = [
			'key'        => $zoneKey,
			'label'      => $zoneLabel,
			'status'     => $zoneTile[ 'status' ],
			'icon_class' => $zoneTile[ 'icon_class' ],
			'header'     => $header,
		];

		return [
			'zone_key'                  => $zoneKey,
			'zone_label'                => $zoneLabel,
			'zone_icon_class'           => $zoneTile[ 'icon_class' ],
			'zone_status'               => $zoneTile[ 'status' ],
			'zone_status_label'         => $zoneTile[ 'status_label' ],
			'preview_text'              => $previewText,
			'risk_context'              => $riskContext,
			'problem_rows'              => $problemFindings,
			'review_rows'               => $reviewFindings,
			'healthy_rows'              => $healthyFindings,
			'header'                    => $header,
			'zone_selection'            => $zoneSelection,
			'zone_selection_json'       => OperatorChromeContract::encodeJson( $zoneSelection ),
			'goal_links'                => $this->buildGoalLinks( $zoneKey ),
		];
	}

	/**
	 * @return list<SecAdminGoalLink>
	 */
	private function buildGoalLinks( string $zoneKey ) :array {
		$goals = PluginNavs::configureLegacyZoneGoals();
		// Security Admin's settings live in the "Control who changes your site" goal.
		if ( $zoneKey === $goals[ Secadmin::Slug() ] ) {
			return $this->getSecurityAdminDisableActionBuilder()->buildConfigureGoalLinks();
		}
		// The firewall's settings live in the attacks goal; its rules have a page of their own.
		if ( $zoneKey === $goals[ 'firewall' ] ) {
			return [
				[
					'label'      => __( 'Manage firewall rules', 'wp-simple-firewall' ),
					'href'       => self::con()->plugin_urls->firewallRules(),
					'icon_class' => 'bi bi-bricks',
					'confirm'    => '',
				],
			];
		}
		return [];
	}

	private function getSecurityAdminDisableActionBuilder() :SecurityAdminDisableActionBuilder {
		return $this->securityAdminDisableActionBuilder ??= new SecurityAdminDisableActionBuilder();
	}

	/**
	 * @param list<DetailGroup> $detailGroups
	 * @return array{problem:list<DetailGroupRow>,review:list<DetailGroupRow>,healthy:list<DetailGroupRow>}
	 */
	private function splitRowsBySeverity( array $detailGroups ) :array {
		$issueRows = [];
		$reviewRows = [];
		$healthyRows = [];
		foreach ( $detailGroups as $group ) {
			if ( \in_array( $group[ 'status' ], [ 'critical', 'warning' ], true ) ) {
				foreach ( $group[ 'rows' ] as $row ) {
					$issueRows[] = $row;
				}
			}
			elseif ( $group[ 'status' ] === 'good' ) {
				foreach ( $group[ 'rows' ] as $row ) {
					$healthyRows[] = $row;
				}
			}
			else {
				foreach ( $group[ 'rows' ] as $row ) {
					$reviewRows[] = $row;
				}
			}
		}
		return [
			'problem' => $issueRows,
			'review'  => $reviewRows,
			'healthy' => $healthyRows,
		];
	}

	/**
	 * @param DetailGroupRow $row
	 * @return DiagnosisFinding
	 */
	private function buildFinding( array $row, string $zoneKey ) :array {
		$rowKey = $this->requireRowKey( $row );

		return [
			'key'               => $rowKey,
			'title'             => $row[ 'title' ],
			'summary'           => $this->primarySummary( $row ),
			'status'            => $row[ 'status' ],
			'status_label'      => $row[ 'status_label' ],
			'status_icon_class' => $row[ 'status_icon_class' ],
			'explanations'      => $row[ 'explanations' ],
			'expand_action'     => $this->buildExpandAction(
				$row[ 'action' ],
				$row[ 'is_expandable' ],
				$this->buildExpandId( $zoneKey, $rowKey ),
				$row[ 'title' ]
			),
		];
	}

	/**
	 * @param list<DetailGroupRow> $rows
	 * @return list<DiagnosisFinding>
	 */
	private function buildFindingsForSection( array $rows, string $zoneKey ) :array {
		return \array_values( \array_map(
			fn( array $row ) :array => $this->buildFinding( $row, $zoneKey ),
			$rows
		) );
	}

	/**
	 * @return DiagnosisFinding
	 */
	private function buildFallbackReviewFinding(
		string $title,
		string $summary
	) :array {
		return [
			'key'               => 'review_fallback',
			'title'             => $title,
			'summary'           => $summary,
			'status'            => 'neutral',
			'status_label'      => _x( 'Review', 'Review needed (status)', 'wp-simple-firewall' ),
			'status_icon_class' => 'bi bi-info-circle-fill',
			'explanations'      => [],
			'expand_action'     => $this->buildCollapsedExpandAction(),
		];
	}

	/**
	 * @param array{}|DetailAction $action
	 * @return DiagnosisExpandAction
	 */
	private function buildExpandAction( array $action, bool $isExpandable, string $expandId, string $rowTitle ) :array {
		if ( !$isExpandable ) {
			return $this->buildCollapsedExpandAction();
		}

		if ( $action === [] ) {
			throw new \LogicException( 'Expandable configure diagnosis rows require action data.' );
		}
		if ( $expandId === '' ) {
			throw new \LogicException( 'Expandable configure diagnosis rows require a non-empty expand ID.' );
		}

		$dataAttributes = $action[ 'data' ];
		$this->assertConfigureExpandActionData( $dataAttributes );

		return [
			'id'              => $expandId,
			'is_expandable'   => true,
			'label'           => $action[ 'label' ],
			'title'           => $action[ 'title' ],
			'accessible_label' => $this->buildExpandAccessibleLabel( $action[ 'label' ], $rowTitle ),
			'data_attributes' => $dataAttributes,
		];
	}

	/**
	 * @param array<string,string> $dataAttributes
	 * @phpstan-assert ConfigureExpandActionData $dataAttributes
	 */
	private function assertConfigureExpandActionData( array $dataAttributes ) :void {
		foreach ( [ 'zone_component_action', 'zone_component_slug', 'option_keys', 'configure_panel' ] as $attribute ) {
			if ( empty( $dataAttributes[ $attribute ] ) ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-contract check on plugin-defined rows: never shown by Shield (AJAX actions log it and answer generically).
				throw new \LogicException(
					\sprintf( 'Expandable configure diagnosis rows require action data %s.', $attribute )
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}
	}

	/**
	 * @return DiagnosisCollapsedExpandAction
	 */
	private function buildCollapsedExpandAction() :array {
		return [
			'id'              => '',
			'is_expandable'   => false,
			'label'           => '',
			'title'           => '',
			'accessible_label' => '',
			'data_attributes' => [],
		];
	}

	/**
	 * @return non-empty-string
	 */
	private function buildExpandAccessibleLabel( string $label, string $rowTitle ) :string {
		$label = \trim( $label );
		$rowTitle = \trim( $rowTitle );

		$accessibleLabel = $label !== '' && $rowTitle !== ''
			? \sprintf(
				/* translators: %1$s: label, such as a setting group, column heading or "File", %2$s: corresponding title or file path. */
				__( '%1$s: %2$s', 'wp-simple-firewall' ),
				$label,
				$rowTitle
			)
			: ( $label !== '' ? $label : $rowTitle );
		if ( $accessibleLabel === '' ) {
			throw new \LogicException( 'Expandable configure diagnosis rows require a non-empty accessible label.' );
		}

		return $accessibleLabel;
	}

	private function buildExpandId( string $zoneKey, string $rowKey ) :string {
		return \sprintf(
			'configure-diagnosis-%s-%s',
			$this->normalizeExpandIdSegment( $zoneKey ),
			$this->normalizeExpandIdSegment( $rowKey )
		);
	}

	/**
	 * @param DetailGroupRow $row
	 * @return non-empty-string
	 */
	private function requireRowKey( array $row ) :string {
		$rowKey = $row[ 'key' ];
		if ( $rowKey === '' ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-contract check on plugin-defined rows: never shown by Shield (AJAX actions log it and answer generically).
			throw new \LogicException(
				'Configure diagnosis rows require a non-empty producer-owned row key: '.$row[ 'title' ]
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $rowKey;
	}

	private function normalizeExpandIdSegment( string $value ) :string {
		return (string)( \preg_replace( '/[^a-z0-9_-]+/', '-', \strtolower( \trim( $value ) ) ) ?? '' );
	}

	/**
	 * @param ConfigureLandingTile $zoneTile
	 * @param DetailGroupRow|null $firstIssue
	 */
	private function buildPreviewText(
		array $zoneTile,
		?array $firstIssue,
		string $zoneLabel,
		bool $isReviewState
	) :string {
		if ( $zoneTile[ 'key' ] === 'login' ) {
			return __( 'Protect the WordPress login and verify user logins with two-factor authentication.', 'wp-simple-firewall' );
		}

		return $isReviewState
			? $this->buildReviewPreviewText( $zoneTile )
			: $this->buildIssuePreviewText( $firstIssue, $zoneLabel );
	}

	/**
	 * @param DetailGroupRow|null $row
	 */
	private function buildIssuePreviewText( ?array $row, string $zoneLabel ) :string {
		if ( $row === null ) {
			/* translators: %s: name of the settings area */
			return sprintf( __( 'Review the current %s findings.', 'wp-simple-firewall' ), $zoneLabel );
		}

		return $this->fallbackText(
			$this->primarySummary( $row ),
			/* translators: %s: title of the setting */
			sprintf( __( '%s needs attention.', 'wp-simple-firewall' ), $row[ 'title' ] )
		);
	}

	/**
	 * @param DetailGroupRow|null $row
	 */
	private function buildIssueNextMove( ?array $row, string $zoneLabel ) :string {
		if ( $row === null ) {
			return sprintf(
				/* translators: %s: name of the settings area */
				__( 'Review the settings below and confirm the current %s configuration.', 'wp-simple-firewall' ),
				$zoneLabel
			);
		}

		return sprintf(
			/* translators: %s: title of the setting */
			__( 'Review %s below next.', 'wp-simple-firewall' ),
			$row[ 'title' ]
		);
	}

	/**
	 * @param ConfigureLandingTile $zoneTile
	 */
	private function buildReviewPreviewText( array $zoneTile ) :string {
		if ( $zoneTile[ 'key' ] === 'general' ) {
			return __( 'Review the site-wide controls that support the rest of Shield.', 'wp-simple-firewall' );
		}

		return sprintf(
			/* translators: %s: name of the settings area */
			__( '%s currently shows no active findings.', 'wp-simple-firewall' ),
			$zoneTile[ 'label' ]
		);
	}

	/**
	 * @param ConfigureLandingTile $zoneTile
	 */
	private function buildReviewNextMove( array $zoneTile ) :string {
		if ( $zoneTile[ 'key' ] === 'general' ) {
			return __( 'Review these settings below and confirm the general controls still match how the site should operate.', 'wp-simple-firewall' );
		}

		return sprintf(
			/* translators: %s: name of the settings area */
			__( 'Review the settings below to confirm %s still matches the site.', 'wp-simple-firewall' ),
			$zoneTile[ 'label' ]
		);
	}

	/**
	 * @param ConfigureLandingTile $zoneTile
	 */
	private function buildRiskContext( array $zoneTile, string $previewText, bool $isReviewState ) :string {
		$impact = self::IMPACT_MAP[ $zoneTile[ 'key' ] ] ?? '';
		return \trim( $impact.' '.( $isReviewState ? $zoneTile[ 'stat_line' ] : $previewText ) );
	}

	/**
	 * @param ConfigureLandingTile $zoneTile
	 */
	private function buildReviewBadge( array $zoneTile ) :string {
		return $zoneTile[ 'key' ] === 'general'
			? _x( 'Review', 'Review needed (status)', 'wp-simple-firewall' )
			: $zoneTile[ 'status_label' ];
	}

	private function buildFindingsBadge( int $findingsCount ) :string {
		return sprintf(
			/* translators: %s: number of findings */
			_n( '%s finding', '%s findings', $findingsCount, 'wp-simple-firewall' ),
			$findingsCount
		);
	}


	/**
	 * @param DetailGroupRow $row
	 */
	private function primarySummary( array $row ) :string {
		return $this->fallbackText(
			$row[ 'summary' ],
			$row[ 'explanations' ][ 0 ] ?? '',
			$row[ 'title' ]
		);
	}

	private function fallbackText( string ...$options ) :string {
		foreach ( $options as $option ) {
			$option = \trim( $option );
			if ( $option !== '' ) {
				return $option;
			}
		}
		return '';
	}

}
