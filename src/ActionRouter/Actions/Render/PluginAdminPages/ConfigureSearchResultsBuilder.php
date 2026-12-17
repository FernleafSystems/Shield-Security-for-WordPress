<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Modules\StringsOptions;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Modules\StringsSections;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\BuildOptionsForDisplay;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\Search\SearchRanker;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Profiles\Levels;
use FernleafSystems\Wordpress\Services\Utilities\URL;

/**
 * What search can find in Configure: each setting, each topic of a goal, and each goal, with what the results list
 * needs to open it there. Ranking them is the search ranker's job.
 *
 * @phpstan-import-type ConfigureLandingViewData from ConfigureLandingRenderContracts
 * @phpstan-import-type ConfigureSearchResult from ConfigureLandingRenderContracts
 * @phpstan-import-type DiagnosisFinding from ConfigureLandingRenderContracts
 * @phpstan-import-type SearchDestination from SearchRanker
 */
class ConfigureSearchResultsBuilder {

	use PluginControllerConsumer;

	/**
	 * Instant alerts and bot-signal tracking carry the words of the topics they report on in their names.
	 */
	private const SECTION_WEIGHT_CLASSES = [
		'section_alerts'         => 'alert',
		'section_bot_behaviours' => 'signal',
	];

	private ConfigureLandingViewBuilder $landingViewBuilder;
	private ?array $configureLandingViewDataCache = null;

	public function __construct( ?ConfigureLandingViewBuilder $landingViewBuilder = null ) {
		$this->landingViewBuilder = $landingViewBuilder ?? new ConfigureLandingViewBuilder();
	}

	/**
	 * @return list<SearchDestination>
	 */
	public function destinations() :array {
		return \array_merge(
			$this->buildOptionDestinations(),
			$this->buildTopicDestinations(),
			$this->buildGoalDestinations(),
			[ $this->buildProtectionLevelDestination() ]
		);
	}

	/**
	 * Each setting's current value, beside it in the results, or that it's Pro only where the site's plan doesn't
	 * include it, as its value then is only its default. Read only for the results shown: reading a setting can
	 * correct its stored value, and a search mustn't change settings it doesn't show.
	 * @param list<SearchDestination> $destinations ranked
	 * @return list<SearchDestination>
	 */
	public function withCurrentValues( array $destinations ) :array {
		return \array_map( function ( array $destination ) :array {
			if ( $destination[ 'kind' ] === 'setting' ) {
				$destination[ 'configure' ][ 'value' ] = $destination[ 'configure' ][ 'is_pro_only' ]
					? BuildOptionsForDisplay::outsidePlanLabel()
					: $this->currentValueLabel( \substr( $destination[ 'id' ], \strlen( 'option:' ) ) );
			}
			return $destination;
		}, $destinations );
	}

	// Reports opens its own page. Only Configure results select a panel in place.
	private function selectionJson( array $diagnosis ) :string {
		return $diagnosis[ 'zone_key' ] === PageReportsLanding::SETTINGS_GOAL ? '' : $diagnosis[ 'zone_selection_json' ];
	}

	/**
	 * @return ConfigureLandingViewData
	 */
	private function getConfigureLandingViewData() :array {
		if ( $this->configureLandingViewDataCache === null ) {
			$this->configureLandingViewDataCache = $this->landingViewBuilder->build();
		}
		return $this->configureLandingViewDataCache;
	}

	/**
	 * @return list<SearchDestination>
	 */
	private function buildGoalDestinations() :array {
		$destinations = [];
		foreach ( $this->getConfigureLandingViewData()[ 'diagnoses' ] as $diagnosis ) {
			$summary = $this->requireZoneSummary( $diagnosis[ 'zone_key' ] );
			$destinations[] = $this->destination(
				'goal:'.$diagnosis[ 'zone_key' ],
				'goal',
				'normal',
				$diagnosis[ 'zone_label' ],
				'',
				$summary,
				'',
				[
					'summary'            => $summary,
					'path'               => '',
					'value'              => '',
					'is_pro_only'        => false,
					'selection_json'     => $this->selectionJson( $diagnosis ),
					'focus_request_json' => '',
					'href'               => self::con()->plugin_urls->configureHome( $diagnosis[ 'zone_key' ] ),
				]
			);
		}
		return $destinations;
	}

	/**
	 * Configure's Protection level tab, found by its levels' names too.
	 * @return SearchDestination
	 */
	private function buildProtectionLevelDestination() :array {
		$profiles = self::con()->comps->security_profiles;
		return [
			'id'           => 'page:protection_level',
			'kind'         => 'page',
			'weight_class' => 'normal',
			'label'        => __( 'Protection level', 'wp-simple-firewall' ),
			'context'      => '',
			'summary'      => '',
			'body'         => \implode( ' ', \array_map(
				fn( string $level ) :string => $profiles->meta( $level )[ 'title' ],
				Levels::Enum()
			) ),
			'configure'    => null,
			'link'         => [
				'href'        => self::con()->plugin_urls->protectionLevel(),
				'is_external' => false,
			],
		];
	}

	/**
	 * A goal's topics are its rows in Configure. A topic opens with its row expanded.
	 * @return list<SearchDestination>
	 */
	private function buildTopicDestinations() :array {
		$destinations = [];
		foreach ( $this->getConfigureLandingViewData()[ 'diagnoses' ] as $diagnosis ) {
			foreach ( $this->getDiagnosisRowsInSearchOrder( $diagnosis ) as $row ) {
				if ( !$row[ 'expand_action' ][ 'is_expandable' ] ) {
					continue;
				}
				$focusQueryArgs = [
					'row_key'     => $row[ 'key' ],
					'config_item' => '',
				];
				$destinations[] = $this->destination(
					'topic:'.$diagnosis[ 'zone_key' ].':'.$row[ 'key' ],
					'topic',
					'normal',
					$row[ 'title' ],
					$diagnosis[ 'zone_label' ],
					$row[ 'summary' ],
					'',
					[
						'summary'            => $row[ 'summary' ],
						'path'               => $diagnosis[ 'zone_label' ],
						'value'              => '',
						'is_pro_only'        => false,
						'selection_json'     => $this->selectionJson( $diagnosis ),
						'focus_request_json' => OperatorChromeContract::encodeJson( $focusQueryArgs ),
						'href'               => URL::Build(
							self::con()->plugin_urls->configureHome( $diagnosis[ 'zone_key' ] ),
							$focusQueryArgs
						),
					]
				);
			}
		}
		return $destinations;
	}

	private function requireZoneSummary( string $zoneKey ) :string {
		$tile = $this->getConfigureLandingViewData()[ 'tile_lookup' ][ $zoneKey ] ?? null;
		if ( !\is_array( $tile ) ) {
			throw new \LogicException( 'Configure search zone results require a landing tile for every diagnosis: '.$zoneKey ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: LogicException for a broken zone definition; the AJAX capture logs it and shows a generic message.
		}

		$summary = \trim( (string)( $tile[ 'summary' ] ?? '' ) );
		if ( $summary === '' ) {
			throw new \LogicException( 'Configure search zone results require a non-empty tile summary: '.$zoneKey ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: LogicException for a broken zone definition; the AJAX capture logs it and shows a generic message.
		}

		return $summary;
	}

	/**
	 * @return list<SearchDestination>
	 */
	private function buildOptionDestinations() :array {
		$destinations = [];
		$stringsOptions = new StringsOptions();
		$stringsSections = new StringsSections();
		$nested = $this->nestedOptionKeys();

		foreach ( $this->buildOptionFocusLookup() as $optionKey => $focusTarget ) {
			try {
				$optionStrings = $stringsOptions->getFor( $optionKey );
			}
			catch ( \Exception $e ) {
				continue;
			}

			$section = self::con()->opts->optDef( $optionKey )[ 'section' ];
			$sectionStrings = $stringsSections->getFor( $section );
			$description = $optionStrings[ 'description' ];
			$focusQueryArgs = [
				'row_key'     => $focusTarget[ 'row_key' ],
				'config_item' => $optionKey,
			];

			$destinations[] = $this->destination(
				'option:'.$optionKey,
				'setting',
				self::SECTION_WEIGHT_CLASSES[ $section ] ?? ( isset( $nested[ $optionKey ] ) ? 'nested' : 'normal' ),
				(string)$optionStrings[ 'name' ],
				$focusTarget[ 'row_title' ],
				(string)( $optionStrings[ 'summary' ] ?? '' ),
				\implode( ' ', \array_merge(
					\is_array( $description ) ? $description : [ (string)$description ],
					[ $focusTarget[ 'zone_label' ], $sectionStrings[ 'title' ], $sectionStrings[ 'title_short' ] ],
					$sectionStrings[ 'summary' ]
				) ),
				[
					'summary'            => $this->buildOptionSummary( $focusTarget[ 'row_title' ], $optionStrings ),
					'path'               => \implode( ' › ', \array_filter( [ $focusTarget[ 'zone_label' ], \trim( $focusTarget[ 'row_title' ] ) ] ) ),
					'value'              => '',
					'is_pro_only'        => !self::con()->opts->optHasAccess( $optionKey ),
					'selection_json'     => $focusTarget[ 'selection_json' ],
					'focus_request_json' => OperatorChromeContract::encodeJson( $focusQueryArgs ),
					'href'               => URL::Build(
						self::con()->plugin_urls->configureHome( $focusTarget[ 'zone_key' ] ),
						$focusQueryArgs
					),
				]
			);
		}

		return $destinations;
	}

	/**
	 * The settings that sit beneath another in their topic, and those a goal keeps under Advanced options because
	 * few sites need to change them.
	 * @return array<string,true>
	 */
	private function nestedOptionKeys() :array {
		$nested = [];
		foreach ( ConfigureGoalPanels::goals() as $goal ) {
			foreach ( $goal[ 'topics' ] as $topicKey => $topic ) {
				foreach ( $topic[ 'blocks' ] as $block ) {
					foreach ( $block[ 'items' ] as $item ) {
						$keys = $topicKey === 'advanced'
							? ConfigureGoalPanels::flattenItemKeys( [ $item ] )
							: ConfigureGoalPanels::flattenItemKeys( $item[ 'children' ] ?? [] );
						$nested += \array_fill_keys( $keys, true );
					}
				}
			}
		}
		return $nested;
	}

	/**
	 * @param ConfigureSearchResult $configure
	 * @return SearchDestination
	 */
	private function destination(
		string $id,
		string $kind,
		string $weightClass,
		string $label,
		string $context,
		string $summary,
		string $body,
		array $configure
	) :array {
		return [
			'id'           => $id,
			'kind'         => $kind,
			'weight_class' => $weightClass,
			'label'        => $label,
			'context'      => $context,
			'summary'      => $summary,
			'body'         => $body,
			'configure'    => $configure,
			'link'         => null,
		];
	}

	private function buildOptionSummary( string $rowTitle, array $optionStrings ) :string {
		$summary = \trim( (string)( $optionStrings[ 'summary' ] ?? '' ) );
		if ( $summary !== '' && \strcasecmp( $summary, (string)( $optionStrings[ 'name' ] ?? '' ) ) !== 0 ) {
			return $summary;
		}

		$description = $optionStrings[ 'description' ] ?? [];
		$descriptionSummary = \trim( \is_array( $description ) ? (string)( $description[ 0 ] ?? '' ) : (string)$description );
		return $descriptionSummary !== ''
			? $descriptionSummary
			: \trim( $rowTitle );
	}

	/**
	 * A short reading of the option's current setting, shown beside the result so the user can see
	 * where it stands before opening it. Secrets and long values are left out.
	 */
	private function currentValueLabel( string $optionKey ) :string {
		$def = self::con()->opts->optDef( $optionKey );
		if ( !empty( $def[ 'sensitive' ] ) ) {
			return '';
		}
		$value = self::con()->opts->optGet( $optionKey );
		switch ( (string)( $def[ 'type' ] ?? '' ) ) {
			case 'checkbox':
				return $value === 'Y' ? __( 'On', 'wp-simple-firewall' ) : __( 'Off', 'wp-simple-firewall' );
			case 'select':
				foreach ( $def[ 'value_options' ] ?? [] as $valueOption ) {
					if ( (string)( $valueOption[ 'value_key' ] ?? '' ) === (string)$value ) {
						return (string)( $valueOption[ 'text' ] ?? '' );
					}
				}
				return '';
			case 'multiple_select':
			case 'array':
				return \is_array( $value ) && !empty( $value )
					? \sprintf(
						/* translators: %s: number of selected items */
						_n( '%s selected', '%s selected', \count( $value ), 'wp-simple-firewall' ),
						\count( $value )
					)
					: '';
			case 'text':
			case 'email':
			case 'integer':
				$text = \is_scalar( $value ) ? \trim( (string)$value ) : '';
				return \strlen( $text ) > 32 ? \substr( $text, 0, 31 ).'…' : $text;
			default:
				return '';
		}
	}

	/**
	 * @return array<string,array{
	 *   zone_key:string,
	 *   row_key:string,
	 *   zone_label:string,
	 *   row_title:string,
	 *   selection_json:string,
	 *   priority:int
	 * }>
	 */
	private function buildOptionFocusLookup() :array {
		$lookup = [];
		$eligibleOptionKeys = $this->getEligibleOptionKeys();

		foreach ( $this->getConfigureLandingViewData()[ 'diagnoses' ] as $diagnosis ) {
			foreach ( $this->getDiagnosisRowsInSearchOrder( $diagnosis ) as $row ) {
				$expandAction = $row[ 'expand_action' ];
				if ( !$expandAction[ 'is_expandable' ] ) {
					continue;
				}

				$dataAttributes = $expandAction[ 'data_attributes' ];
				$rowKey = $row[ 'key' ];
				$optionKeys = $this->normalizeCsvString( $dataAttributes[ 'option_keys' ] );
				$configItem = $dataAttributes[ 'config_item' ] ?? '';

				$this->assignOptionTargets(
					$lookup,
					$this->extractOptionKeysForRow( $eligibleOptionKeys, $optionKeys, $configItem ),
					$diagnosis,
					$row,
					$rowKey
				);
			}
		}

		return $lookup;
	}

	/**
	 * @return list<DiagnosisFinding>
	 */
	private function getDiagnosisRowsInSearchOrder( array $diagnosis ) :array {
		return \array_merge(
			$diagnosis[ 'problem_rows' ],
			$diagnosis[ 'review_rows' ],
			$diagnosis[ 'healthy_rows' ]
		);
	}

	/**
	 * @param array<string,bool> $eligibleOptionKeys
	 * @return array<string,int>
	 */
	private function extractOptionKeysForRow(
		array $eligibleOptionKeys,
		string $optionKeys,
		string $configItem
	) :array {
		$candidates = [];

		if ( $configItem !== '' && isset( $eligibleOptionKeys[ $configItem ] ) ) {
			$candidates[ $configItem ] = 4;
		}

		foreach ( $this->extractCsvValues( $optionKeys ) as $optionKey ) {
			if ( isset( $eligibleOptionKeys[ $optionKey ] ) && !isset( $candidates[ $optionKey ] ) ) {
				$candidates[ $optionKey ] = 3;
			}
		}

		return $candidates;
	}

	private function assignOptionTargets(
		array &$lookup,
		array $optionPriorities,
		array $diagnosis,
		array $row,
		string $rowKey
	) :void {
		foreach ( $optionPriorities as $optionKey => $priority ) {
			$existingPriority = $lookup[ $optionKey ][ 'priority' ] ?? -1;
			if ( $existingPriority > $priority ) {
				continue;
			}
			if ( $existingPriority === $priority ) {
				continue;
			}

			$lookup[ $optionKey ] = [
				'zone_key'   => $diagnosis[ 'zone_key' ],
				'zone_label' => $diagnosis[ 'zone_label' ],
				'row_key'    => $rowKey,
				'row_title'  => $row[ 'title' ],
				'selection_json' => $this->selectionJson( $diagnosis ),
				'priority'   => $priority,
			];
		}
	}

	/**
	 * @return array<string,bool>
	 */
	private function getEligibleOptionKeys() :array {
		$optionKeys = \array_keys( \array_filter(
			self::con()->cfg->configuration->options,
			static fn( array $optDef ) :bool => !\in_array( $optDef[ 'section' ] ?? '', [ 'section_hidden', 'section_deprecated' ], true )
		) );

		return \array_fill_keys( $optionKeys, true );
	}

	private function normalizeCsvString( string $value ) :string {
		return \implode( ',', $this->extractCsvValues( $value ) );
	}

	/**
	 * @return list<string>
	 */
	private function extractCsvValues( string $value ) :array {
		$values = \array_filter( \array_map(
			static fn( string $item ) :string => $item,
			\explode( ',', $value )
		) );

		return \array_values( \array_unique( $values ) );
	}
}
