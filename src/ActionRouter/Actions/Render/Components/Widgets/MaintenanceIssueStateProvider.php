<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Widgets;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\ActionsQueueItemIcons;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Plugin\PluginNavs;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\MeterAnalysis\Component\Base as MeterComponentBase;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\MeterAnalysis\Component\ReportEmailChoice;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

/**
 * @phpstan-import-type ComponentGuidance from MeterComponentBase
 * @phpstan-type MaintenanceIssueState array{
 *   key:string,
 *   label:string,
 *   icon_class:string,
 *   description:string,
 *   count:int,
 *   ignored_count:int,
 *   drill_bucket:'critical'|'review',
 *   severity:string,
 *   href:string,
 *   action:string,
 *   target:string,
 *   supports_sub_items:bool,
 *   active_identifiers:list<string>,
 *   ignored_identifiers:list<string>
 * }
 */
class MaintenanceIssueStateProvider {

	use PluginControllerConsumer;

	public const OPT_KEY = 'ignored_maintenance_items';
	public const OPT_KEY_REPORTED_KINDS = 'maintenance_alert_items';
	public const SINGLETON_TOKEN = '__self__';
	/**
	 * The choices of the Review Next Items setting.
	 */
	public const KINDS_THAT_CAN_BE_LEFT_OUT = [
		'configuration',
		'wp_plugins_updates',
		'wp_themes_updates',
		'wp_plugins_inactive',
		'wp_themes_inactive',
	];

	/**
	 * @return array<string,array{
	 *   key:string,
	 *   label:string,
	 *   icon_class:string,
	 *   description:string,
	 *   count:int,
	 *   ignored_count:int,
	 *   drill_bucket:'critical'|'review',
	 *   severity:string,
	 *   href:string,
	 *   action:string,
	 *   target:string,
	 *   supports_sub_items:bool,
	 *   active_identifiers:list<string>,
	 *   ignored_identifiers:list<string>
	 * }>
	 */
	public function buildStates() :array {
		$states = [];
		// A kind that's been left out of Review next isn't reported at all, here or anywhere that reads these, so it
		// isn't assessed either.
		$contexts = $this->buildContexts( true );
		$ignoredByKey = $this->getNormalizedStoredIgnoredItems(
			$this->buildValidIdentifiersByKey( $contexts )
		);

		foreach ( $contexts as $context ) {
			$states[ $context[ 'key' ] ] = $this->buildStateFromContext(
				$context,
				$ignoredByKey[ $context[ 'key' ] ]
			);
		}

		return $states;
	}

	/**
	 * Plugin and theme housekeeping (updates waiting, inactive ones) never ends on a busy site, and a site may run with
	 * settings Configure calls out on purpose, so each of those kinds can be left out with the Review Next Items
	 * setting. Everything else is always reported.
	 */
	public function canBeLeftOut( string $key ) :bool {
		return \in_array( $key, self::KINDS_THAT_CAN_BE_LEFT_OUT, true );
	}

	private function isReported( string $key ) :bool {
		return !$this->canBeLeftOut( $key ) || \in_array( $key, $this->getReportedOptionalKinds(), true );
	}

	/**
	 * @return array<string,list<string>>
	 */
	public function currentIssueIdentifiersByKey() :array {
		$identifiers = [];
		foreach ( $this->maintenanceKeys() as $key ) {
			$identifiers[ $key ] = [];
		}

		foreach ( $this->buildContexts() as $context ) {
			$identifiers[ $context[ 'key' ] ] = $context[ 'issue_identifiers' ];
		}

		return $identifiers;
	}

	/**
	 * A to-do's check explained, for its drawer; null when the key isn't a to-do's.
	 * @return ComponentGuidance|null
	 */
	public function guidanceFor( string $key ) :?array {
		foreach ( $this->getDefinitions() as $definition ) {
			if ( $definition[ 'key' ] === $key ) {
				return ( new $definition[ 'component_class' ]() )->guidance();
			}
		}
		return null;
	}

	public function isKnownMaintenanceKey( string $key ) :bool {
		return \in_array( $key, $this->maintenanceKeys(), true );
	}

	/**
	 * Choosing a report email is the only way to end the report email hold, so it can't be ignored.
	 */
	public function canBeIgnored( string $key ) :bool {
		return $this->isKnownMaintenanceKey( $key ) && $key !== ReportEmailChoice::SLUG;
	}

	public function supportsSubItems( string $key ) :bool {
		return \in_array( $key, [
			'wp_plugins_updates',
			'wp_themes_updates',
			'wp_plugins_inactive',
			'wp_themes_inactive',
		], true );
	}

	/**
	 * @return list<string> the kinds that can be left out and are currently reported
	 */
	protected function getReportedOptionalKinds() :array {
		return self::con()->opts->optGet( self::OPT_KEY_REPORTED_KINDS );
	}

	/**
	 * @param array<string,list<string>> $ignoredItems
	 * @param array<string,list<string>>|null $validIdentifiersByKey
	 * @return array<string,list<string>>
	 */
	public function normalizeIgnoredItems( array $ignoredItems, ?array $validIdentifiersByKey = null ) :array {
		$normalized = $this->defaultIgnoredItems();

		foreach ( \array_keys( $normalized ) as $key ) {
			$values = $ignoredItems[ $key ] ?? [];
			if ( !\is_array( $values ) ) {
				$values = [];
			}

			$values = \array_values( \array_unique( \array_filter( $values ) ) );

			if ( $validIdentifiersByKey !== null ) {
				$values = \array_values( \array_intersect( $values, $validIdentifiersByKey[ $key ] ?? [] ) );
			}

			\natsort( $values );
			$normalized[ $key ] = \array_values( $values );
		}

		return $normalized;
	}

	/**
	 * @return array<string,list<string>>
	 */
	public function defaultIgnoredItems() :array {
		return \array_fill_keys( $this->maintenanceKeys(), [] );
	}

	/**
	 * @param array<string,list<string>>|null $validIdentifiersByKey
	 * @return array<string,list<string>>
	 */
	public function getNormalizedStoredIgnoredItems( ?array $validIdentifiersByKey = null ) :array {
		return $this->normalizeIgnoredItems(
			$this->getStoredIgnoredItems(),
			$validIdentifiersByKey
		);
	}

	/**
	 * Every kind by default, so ignoring one keeps what's been ignored for those left out until they're back.
	 * @return list<array{
	 *   key:string,
	 *   component:array<string,mixed>,
	 *   issue_identifiers:list<string>,
	 *   drill_bucket:'critical'|'review',
	 *   supports_sub_items:bool
	 * }>
	 */
	protected function buildContexts( bool $reportedOnly = false ) :array {
		$contexts = [];

		foreach ( $this->getDefinitions() as $definition ) {
			if ( $reportedOnly && !$this->isReported( $definition[ 'key' ] ) ) {
				continue;
			}
			$context = $this->buildContext( $definition );
			if ( $context !== null ) {
				$contexts[] = $context;
			}
		}

		return $contexts;
	}

	/**
	 * @param array{
	 *   key:string,
	 *   zone:string,
	 *   component_class:class-string<MeterComponentBase>,
	 *   availability_strategy:string,
	 *   drill_bucket:'critical'|'review'
	 * } $definition
	 * @return array{
	 *   key:string,
	 *   component:array<string,mixed>,
	 *   issue_identifiers:list<string>,
	 *   drill_bucket:'critical'|'review',
	 *   supports_sub_items:bool
	 * }|null
	 */
	protected function buildContext( array $definition ) :?array {
		$component = $this->buildComponent( $definition[ 'component_class' ] );
		if ( !$component[ 'is_applicable' ] ) {
			return null;
		}

		$key = $definition[ 'key' ];
		return [
			'key'                => $key,
			'component'          => $component,
			'issue_identifiers'  => $this->issueIdentifiersForKey( $key, $component ),
			// A to-do that's critical right now is in Fix now, whichever lane it's usually in.
			'drill_bucket'       => $component[ 'is_critical' ] ? 'critical' : $definition[ 'drill_bucket' ],
			'supports_sub_items' => $this->supportsSubItems( $key ),
		];
	}

	/**
	 * @param array{
	 *   key:string,
	 *   component:array<string,mixed>,
	 *   issue_identifiers:list<string>,
	 *   drill_bucket:'critical'|'review',
	 *   supports_sub_items:bool
	 * } $context
	 * @param list<string> $ignoredIdentifiers
	 * @return array{
	 *   key:string,
	 *   label:string,
	 *   icon_class:string,
	 *   description:string,
	 *   count:int,
	 *   ignored_count:int,
	 *   drill_bucket:'critical'|'review',
	 *   severity:string,
	 *   href:string,
	 *   action:string,
	 *   target:string,
	 *   supports_sub_items:bool,
	 *   active_identifiers:list<string>,
	 *   ignored_identifiers:list<string>
	 * }
	 */
	protected function buildStateFromContext( array $context, array $ignoredIdentifiers ) :array {
		$component = $context[ 'component' ];
		$activeIdentifiers = \array_values( \array_diff( $context[ 'issue_identifiers' ], $ignoredIdentifiers ) );
		$activeCount = \count( $activeIdentifiers );
		$ignoredCount = \count( $ignoredIdentifiers );
		$drillBucket = $context[ 'drill_bucket' ];
		$severity = $drillBucket === 'critical' ? 'critical' : 'warning';

		if ( $activeCount > 0 ) {
			$description = $this->buildActiveDescription(
				$context[ 'key' ],
				$activeCount,
				$ignoredCount,
				$component
			);
		}
		elseif ( $ignoredCount > 0 ) {
			$severity = 'good';
			$description = $this->buildIgnoredDescription(
				$ignoredCount,
				$context[ 'supports_sub_items' ]
			);
		}
		else {
			$severity = 'good';
			$description = $component[ 'desc_protected' ];
		}

		$action = \trim( $component[ 'fix' ] );

		return [
			'key'                 => $context[ 'key' ],
			'label'               => $component[ 'title' ],
			'icon_class'          => $this->iconClassForKey( $context[ 'key' ] ),
			'description'         => $description,
			'count'               => $activeCount,
			'ignored_count'       => $ignoredCount,
			'drill_bucket'        => $drillBucket,
			'severity'            => $severity,
			'href'                => $component[ 'href_full' ],
			'action'              => $action === '' ? __( 'Fix', 'wp-simple-firewall' ) : $action,
			'target'              => $component[ 'href_full_target_blank' ] ? '_blank' : '',
			'supports_sub_items'  => $context[ 'supports_sub_items' ],
			'active_identifiers'  => $activeIdentifiers,
			'ignored_identifiers' => $ignoredIdentifiers,
		];
	}

	/**
	 * @param class-string<MeterComponentBase> $componentClass
	 * @return array<string,mixed>
	 */
	protected function buildComponent( string $componentClass ) :array {
		return ( new $componentClass() )->build( MeterComponentBase::CHANNEL_ACTION );
	}

	/**
	 * @return list<array{
	 *   key:string,
	 *   zone:string,
	 *   component_class:class-string<MeterComponentBase>,
	 *   availability_strategy:string,
	 *   drill_bucket:'critical'|'review'
	 * }>
	 */
	protected function getDefinitions() :array {
		return \array_values( \array_filter(
			PluginNavs::actionsLandingAssessmentDefinitions(),
			static fn( array $definition ) :bool => $definition[ 'zone' ] === 'maintenance'
		) );
	}

	/**
	 * @return array<string,list<string>>
	 */
	protected function getStoredIgnoredItems() :array {
		$stored = self::con()->opts->optGet( self::OPT_KEY );
		return \is_array( $stored ) ? $stored : [];
	}

	/**
	 * @param array<string,mixed> $component
	 * @return list<string>
	 */
	protected function issueIdentifiersForKey( string $key, array $component ) :array {
		if ( $component[ 'is_protected' ] ) {
			return [];
		}

		switch ( $key ) {
			case 'wp_plugins_updates':
				return \array_keys( Services::WpPlugins()->getUpdates() );

			case 'wp_themes_updates':
				return \array_keys( Services::WpThemes()->getUpdates() );

			case 'wp_plugins_inactive':
				return \array_values( \array_diff(
					\array_keys( Services::WpPlugins()->getPlugins() ),
					Services::WpPlugins()->getActivePlugins()
				) );

			case 'wp_themes_inactive':
				return \array_values( \array_diff(
					\array_keys( Services::WpThemes()->getThemes() ),
					$this->activeThemeStylesheets()
				) );

			default:
				return [ self::SINGLETON_TOKEN ];
		}
	}

	/**
	 * @param list<array{
	 *   key:string,
	 *   component:array<string,mixed>,
	 *   issue_identifiers:list<string>,
	 *   supports_sub_items:bool
	 * }> $contexts
	 * @return array<string,list<string>>
	 */
	private function buildValidIdentifiersByKey( array $contexts ) :array {
		$validIdentifiersByKey = [];
		foreach ( $this->maintenanceKeys() as $key ) {
			$validIdentifiersByKey[ $key ] = [];
		}
		foreach ( $contexts as $context ) {
			$validIdentifiersByKey[ $context[ 'key' ] ] = $context[ 'issue_identifiers' ];
		}
		return $validIdentifiersByKey;
	}

	/**
	 * @return list<string>
	 */
	private function maintenanceKeys() :array {
		return \array_map(
			static fn( array $definition ) :string => $definition[ 'key' ],
			$this->getDefinitions()
		);
	}

	/**
	 * @param array<string,mixed> $component
	 */
	private function buildActiveDescription( string $key, int $activeCount, int $ignoredCount, array $component ) :string {
		switch ( $key ) {
			case 'wp_plugins_updates':
				$description = \sprintf(
					/* translators: %s: number of plugin updates */
					_n(
						'There is %s plugin update waiting to be applied.',
						'There are %s plugin updates waiting to be applied.',
						$activeCount,
						'wp-simple-firewall'
					),
					$activeCount
				);
				break;

			case 'wp_themes_updates':
				$description = \sprintf(
					/* translators: %s: number of theme updates */
					_n(
						'There is %s theme update waiting to be applied.',
						'There are %s theme updates waiting to be applied.',
						$activeCount,
						'wp-simple-firewall'
					),
					$activeCount
				);
				break;

			case 'wp_plugins_inactive':
				$description = \sprintf(
					/* translators: %s: number of unused plugins */
					_n(
						'There is %s unused plugin that should be uninstalled.',
						'There are %s unused plugins that should be uninstalled.',
						$activeCount,
						'wp-simple-firewall'
					),
					$activeCount
				);
				break;

			case 'wp_themes_inactive':
				$description = \sprintf(
					/* translators: %s: number of inactive themes */
					_n(
						'There is %s inactive theme. WordPress recommends keeping one as a fallback and removing the rest.',
						'There are %s inactive themes. WordPress recommends keeping one as a fallback and removing the rest.',
						$activeCount,
						'wp-simple-firewall'
					),
					$activeCount
				);
				break;

			default:
				$description = $component[ 'desc_unprotected' ];
				break;
		}

		if ( $ignoredCount > 0 ) {
			$description = \trim( $description.' '.$this->buildIgnoredDescription( $ignoredCount, true ) );
		}

		return $description;
	}

	private function buildIgnoredDescription( int $ignoredCount, bool $supportsSubItems ) :string {
		return $supportsSubItems
			? \sprintf(
				/* translators: %s: number of ignored items */
				_n(
					'%s item is currently ignored.',
					'%s items are currently ignored.',
					$ignoredCount,
					'wp-simple-firewall'
				),
				$ignoredCount
			)
			: __( 'This to-do is currently ignored.', 'wp-simple-firewall' );
	}

	/**
	 * @return list<string>
	 */
	private function activeThemeStylesheets() :array {
		$stylesheets = [];
		$current = Services::WpThemes()->getCurrent();
		if ( \is_object( $current ) && \method_exists( $current, 'get_stylesheet' ) ) {
			$stylesheets[] = $current->get_stylesheet();
		}

		$currentParent = Services::WpThemes()->getCurrentParent();
		if ( \is_object( $currentParent ) && \method_exists( $currentParent, 'get_stylesheet' ) ) {
			$stylesheets[] = $currentParent->get_stylesheet();
		}

		return \array_values( \array_unique( \array_filter( $stylesheets ) ) );
	}

	public function iconClassForKey( string $key ) :string {
		return ( new ActionsQueueItemIcons() )->iconClassForKey( $key );
	}
}
