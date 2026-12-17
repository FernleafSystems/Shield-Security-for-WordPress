<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\Options;

use FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages\ConfigureGoalPanels;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\AlertPreferences;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Zones\Component;

/**
 * Turns a topic's panel layout into render data: each item gets its option's display data (name, summary,
 * value, choices, Pro availability) plus what its control needs, such as a slider's stops.
 */
class ConfigurePanelBuilder {

	use PluginControllerConsumer;

	/**
	 * @var array<string,list<array{text:string,severity:string}>>
	 */
	private array $issuesByOption = [];

	/**
	 * @return array{goal:string,topic:string}|null
	 */
	public static function parsePanelRef( string $ref ) :?array {
		$parts = \explode( ':', $ref );
		if ( \count( $parts ) !== 2 ) {
			return null;
		}
		[ $goal, $topic ] = $parts;
		return ConfigureGoalPanels::panel( $goal, $topic ) !== null ? [ 'goal' => $goal, 'topic' => $topic ] : null;
	}

	/**
	 * @param array<string,array<string,mixed>> $displayOptions option key => display data from BuildOptionsForDisplay
	 */
	public function build( string $goalKey, string $topicKey, array $displayOptions ) :array {
		$topic = ConfigureGoalPanels::panel( $goalKey, $topicKey ) ?? [ 'blocks' => [] ];
		$labels = ConfigureGoalPanels::labels();
		$issues = $this->topicIssues(
			\array_keys( $displayOptions ),
			\array_values( \array_unique( \array_merge( ConfigureGoalPanels::topicOptionKeys( $goalKey, $topicKey ), \array_keys( $displayOptions ) ) ) )
		);
		// Advanced options gathers odd settings from across the goal; problems none of them fix belong
		// with the topics they came from.
		if ( $topicKey === 'advanced' ) {
			$issues[ 'notices' ] = [];
		}
		$this->issuesByOption = $issues[ 'by_option' ];

		$blocks = [];
		foreach ( $topic[ 'blocks' ] as $block ) {
			$items = $this->buildItems( $block[ 'items' ], $displayOptions );
			if ( !empty( $items ) ) {
				// A filtered or partial options form must never claim to apply a complete profile.
				$picker = $goalKey === 'alerts' && \array_column( $items, 'key' ) === AlertPreferences::keys();
				$blocks[] = [
					'alerts'  => $picker ? $this->alertPicker( $items ) : null,
					// Advanced options head each group of settings with the topic it belongs to.
					'heading' => $labels[ 'headings' ][ $block[ 'heading' ] ?? '' ]
								 ?? $labels[ 'topics' ][ $block[ 'heading' ] ?? '' ][ 'label' ] ?? '',
					'items'   => $items,
				];
			}
		}

		return [
			'goal'    => $goalKey,
			'topic'   => $topicKey,
			'blocks'  => $blocks,
			'notices' => $issues[ 'notices' ],
		];
	}

	private function alertPicker( array $items ) :array {
		$available = \array_column( \array_filter( $items, static fn( array $item ) => !$item[ 'option' ][ 'disabled' ] ), 'key' );
		$levels = [
			'essential' => [
				'name' => __( 'Essential', 'wp-simple-firewall' ),
				'description' => \in_array( 'instant_alert_filelocker', $available, true )
					? __( 'Malware, vulnerabilities and changes to protected files.', 'wp-simple-firewall' )
					: __( 'Malware and vulnerabilities.', 'wp-simple-firewall' ),
			],
			'recommended' => [
				'name' => __( 'Recommended', 'wp-simple-firewall' ),
				'description' => \in_array( 'instant_alert_admins', $available, true )
					? __( 'Adds hidden plugins, Shield deactivation and changes to files and admin accounts.', 'wp-simple-firewall' )
					: __( 'Adds hidden plugins, Shield deactivation and changes to WordPress, plugin and theme files.', 'wp-simple-firewall' ),
			],
			'comprehensive' => [
				'name' => __( 'Comprehensive', 'wp-simple-firewall' ),
				'description' => __( 'Also includes abandoned plugins and administrator logins.', 'wp-simple-firewall' ),
			],
		];
		$keys = [];
		foreach ( AlertPreferences::GROUPS as $level => $group ) {
			$keys = \array_merge( $keys, \array_intersect( $group, $available ) );
			$levels[ $level ][ 'keys' ] = \implode( ' ', $keys );
			$levels[ $level ][ 'count' ] = \sprintf(
				/* translators: %s: number of alert types */
				_n( '%s alert type', '%s alert types', \count( $keys ), 'wp-simple-firewall' ),
				\count( $keys )
			);
		}
		return [
			'levels'    => $levels,
			'default'   => __( 'Default', 'wp-simple-firewall' ),
			'current'   => __( 'Current profile', 'wp-simple-firewall' ),
			'custom'    => __( 'Custom', 'wp-simple-firewall' ),
			'back'      => __( 'Back to my alerts', 'wp-simple-firewall' ),
			'edit'      => __( 'Customise alerts', 'wp-simple-firewall' ),
			'done'      => _x( 'Done', 'Finish editing alerts', 'wp-simple-firewall' ),
			'active'    => __( 'Your selected alerts', 'wp-simple-firewall' ),
			'changes'   => __( 'What will change', 'wp-simple-firewall' ),
			'unchanged' => __( 'Staying on', 'wp-simple-firewall' ),
			'on'        => __( 'On', 'wp-simple-firewall' ),
			'off'       => __( 'Off', 'wp-simple-firewall' ),
			'disabled'  => __( 'Alerts turned off', 'wp-simple-firewall' ),
			'grouped'   => __( 'Shield sends one email for new findings from each scan. Only enabled scans can trigger alerts.', 'wp-simple-firewall' ),
			'warning'   => __( 'Not recommended. Each firewall block can trigger an email. During an attack, this could fill your inbox quickly.', 'wp-simple-firewall' ),
		];
	}

	/**
	 * Which setting each Critical or Important reason in a topic is shown on, as the topic's panel shows it.
	 * @return array<string,list<string>> option key, in panel order => the raised reasons shown on it
	 */
	public function raisedReasonsByOption( string $goalKey, string $topicKey ) :array {
		$optionKeys = ConfigureGoalPanels::topicOptionKeys( $goalKey, $topicKey );
		$byOption = $this->topicIssues( $optionKeys, $optionKeys )[ 'by_option' ];
		$raised = [];
		foreach ( $optionKeys as $key ) {
			$texts = \array_column( \array_filter(
				$byOption[ $key ] ?? [],
				static fn( array $issue ) :bool => $issue[ 'severity' ] !== 'info'
			), 'text' );
			if ( !empty( $texts ) ) {
				$raised[ $key ] = \array_values( $texts );
			}
		}
		return $raised;
	}

	/**
	 * Why each setting needs attention, from the statuses of the components behind the topic. An explanation
	 * that names the setting which fixes it is shown on that setting; any others are shown at the top of
	 * the panel. Explanations fixed by a setting in another topic are left to that topic. Each reason is shown at
	 * its own level: its component's, Critical or Important, unless the reason is raised no higher; and plainly,
	 * as info, when it's only said. A form showing some of a topic's settings places each reason where the whole topic
	 * does, so a reason isn't moved onto a setting just because the form leaves out the component's others.
	 * @param list<string> $optionKeys the settings shown
	 * @param list<string> $topicKeys  every setting in the topic, those shown included
	 * @return array{
	 *   by_option:array<string,list<array{text:string,severity:'critical'|'warning'|'info'}>>,
	 *   notices:list<array{text:string,severity:'critical'|'warning'|'info'}>
	 * }
	 */
	private function topicIssues( array $optionKeys, array $topicKeys ) :array {
		$options = self::con()->cfg->configuration->options;
		$slugs = [];
		foreach ( $optionKeys as $optionKey ) {
			foreach ( $options[ $optionKey ][ 'zone_comp_slugs' ] ?? [] as $slug ) {
				if ( \strpos( (string)$slug, 'module_' ) !== 0 && !\in_array( $slug, $slugs, true ) ) {
					$slugs[] = (string)$slug;
				}
			}
		}

		$byOption = [];
		$notices = [];
		$seen = [];
		foreach ( $slugs as $slug ) {
			try {
				$rows = self::con()->comps->zones->getZoneComponent( $slug )->configureRows();
			}
			catch ( \Exception $e ) {
				continue;
			}
			foreach ( $rows as $row ) {
				if ( empty( \array_intersect( $row[ 'config_scope' ][ 'option_keys' ], $optionKeys ) ) ) {
					continue;
				}
				// Explanations record the setting that fixes them as they're built, so read the lookup afterwards.
				$fixLookup = Component\Base::explanationFixLookup();
				foreach ( $row[ 'explanations' ] as $explanation ) {
					$text = \trim( (string)$explanation );
					if ( $text === '' || isset( $seen[ $text ] ) ) {
						continue;
					}
					$seen[ $text ] = true;
					$fixedBy = $fixLookup[ $text ] ?? $this->soleSettingFor( $row, $topicKeys );
					$issue = [
						'text'     => $text,
						'severity' => Component\Base::explanationSeverity( $text, $row[ 'enabled_status' ] ),
					];
					if ( $fixedBy === '' ) {
						$notices[] = $issue;
					}
					elseif ( \in_array( $fixedBy, $optionKeys, true ) ) {
						$byOption[ $fixedBy ][] = $issue;
					}
				}
			}
		}

		return [ 'by_option' => $byOption, 'notices' => $notices ];
	}

	/**
	 * A reason that doesn't name the setting that fixes it still belongs with its component's setting, when that
	 * component has just the one setting in the topic.
	 * @param array{config_scope:array{option_keys:list<string>}} $row
	 * @param list<string> $topicKeys
	 */
	private function soleSettingFor( array $row, array $topicKeys ) :string {
		$here = \array_values( \array_intersect( $row[ 'config_scope' ][ 'option_keys' ], $topicKeys ) );
		return \count( $here ) === 1 ? $here[ 0 ] : '';
	}

	private function buildItems( array $layoutItems, array $displayOptions ) :array {
		$items = [];
		foreach ( $layoutItems as $layoutItem ) {
			$option = $displayOptions[ $layoutItem[ 'key' ] ] ?? null;
			if ( !\is_array( $option ) ) {
				continue;
			}
			// A switch outside the site's plan isn't running anything, whatever its default, so it's drawn off.
			if ( $option[ 'unavailable' ] && $option[ 'type' ] === 'checkbox' ) {
				$option[ 'value' ] = 'N';
			}
			$control = $layoutItem[ 'control' ];
			if ( $option[ 'unavailable' ] && $control === 'switch' ) {
				$option[ 'value' ] = 'disabled';
			}
			if ( $control === 'segmented' && !$this->segmentsFitOneLine( $option ) ) {
				$control = 'radios';
			}
			$item = [
				'key'      => $layoutItem[ 'key' ],
				'control'  => $control,
				'option'   => $option,
				// Choices that need room sit beneath their name; everything else sits beside it.
				'stacked'  => \in_array( $control, [ 'chips', 'roles' ], true )
							  || ( $layoutItem[ 'control' ] === 'field' && $option[ 'type' ] === 'array' )
							  || !empty( $layoutItem[ 'prefix' ] ),
				'children' => $this->buildItems( $layoutItem[ 'children' ] ?? [], $displayOptions ),
				// A field can show the start of the address it completes, such as the site's own.
				'prefix'   => ( $layoutItem[ 'prefix' ] ?? '' ) === 'home' ? \trailingslashit( \home_url() ) : '',
				'is_on'    => $this->isOn( $control, $option ),
				'issues'   => $this->issuesByOption[ $layoutItem[ 'key' ] ] ?? [],
				'details'  => $this->details( $option ),
			];

			$item[ 'issues_id' ] = empty( $item[ 'issues' ] ) ? '' : 'Issues-'.$option[ 'key' ];
			$descriptions = $item[ 'issues_id' ] === '' ? [] : [ $item[ 'issues_id' ] ];
			switch ( $control ) {
				case 'slider':
					$item = \array_merge( $item, $this->sliderData( $option, $layoutItem[ 'stops' ] ?? [], (bool)( $layoutItem[ 'zero_disables' ] ?? false ) ) );
					if ( $item[ 'slider_note' ] !== null ) {
						$descriptions[] = $item[ 'slider_note' ][ 'id' ];
					}
					break;
				case 'switch':
					$item[ 'on_value' ] = (string)\current( \array_diff( \array_keys( $option[ 'value_options' ] ), [ 'disabled' ] ) );
					break;
				case 'roles':
					$item[ 'roles' ] = $this->roleChoices( $layoutItem[ 'key' ] );
					break;
				default:
					break;
			}

			$item[ 'described_by' ] = \implode( ' ', $descriptions );
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * More about a setting, shown when asked for: its description, unless that only repeats the summary beside
	 * it. The lines are printed as HTML and keep only the markup they use, so their translations, and values such as
	 * paths and role names, can't add anything else. No id or data attributes: Shield's scripts act on those.
	 * @return list<string>
	 */
	private function details( array $option ) :array {
		$allowed = [
			'a'      => [ 'href' => true, 'target' => true, 'title' => true, 'class' => true ],
			'br'     => [],
			'code'   => [],
			'em'     => [],
			'li'     => [],
			'p'      => [ 'class' => true ],
			'span'   => [ 'class' => true, 'style' => true ],
			'strong' => [],
			'ul'     => [ 'style' => true ],
		];
		$lines = \array_values( \array_filter(
			\array_map( static fn( $line ) :string => \trim( wp_kses( (string)$line, $allowed ) ), $option[ 'description' ] ),
			static fn( string $line ) :bool => $line !== ''
		) );
		$plain = static fn( string $text ) :string => \strtolower( \trim( \wp_strip_all_tags( $text ), " .\t\n\r" ) );
		return $plain( \implode( ' ', $lines ) ) === $plain( (string)$option[ 'summary' ] ) ? [] : $lines;
	}

	/**
	 * A segmented control only reads well on one line within the control column (about 330px), so
	 * choices that would wrap are shown as a list instead.
	 */
	private function segmentsFitOneLine( array $option ) :bool {
		$width = 0;
		foreach ( $option[ 'value_options' ] as $choice ) {
			// Roughly 7px a character at the control's size, plus each segment's padding and border.
			$width += \strlen( wp_strip_all_tags( \html_entity_decode( (string)$choice[ 'name' ] ) ) ) * 7 + 26;
		}
		return $width <= 330;
	}

	/**
	 * Whether a switch is on, so the settings beneath it can show as not yet in effect.
	 */
	private function isOn( string $control, array $option ) :bool {
		if ( $control === 'toggle' ) {
			return $option[ 'value' ] === 'Y';
		}
		if ( $control === 'switch' ) {
			return $option[ 'value' ] !== 'disabled';
		}
		if ( $control === 'slider' && $option[ 'type' ] === 'integer' ) {
			return (int)$option[ 'value' ] > 0;
		}
		return true;
	}

	/**
	 * A select's choices in spec order, or an integer's chosen stops with the current value added if it
	 * isn't one of them, so saving never changes a value the user didn't touch. Where 0 turns the setting
	 * off rather than meaning nothing at all, its stop says so.
	 * @return array{
	 *   stops:list<array{value:string,label:string,is_available:bool}>,
	 *   current_index:int,
	 *   slider_note:array{id:string,severity:'info',text:string}|null
	 * }
	 */
	private function sliderData( array $option, array $integerStops, bool $zeroDisables = false ) :array {
		$stops = [];
		if ( $option[ 'type' ] === 'select' ) {
			foreach ( $option[ 'value_options' ] as $value => $choice ) {
				$stops[] = [
					'value'        => (string)$value,
					'label'        => wp_strip_all_tags( \html_entity_decode( (string)$choice[ 'name' ] ) ),
					'is_available' => (bool)$choice[ 'is_available' ],
				];
			}
		}
		else {
			$values = \array_map( 'intval', $integerStops );
			$current = (int)$option[ 'value' ];
			if ( !\in_array( $current, $values, true ) ) {
				$values[] = $current;
				\sort( $values );
			}
			$unit = (string)( self::con()->cfg->configuration->options[ $option[ 'key' ] ][ 'unit' ] ?? '' );
			foreach ( $values as $value ) {
				$stops[] = [
					'value'        => (string)$value,
					'label'        => $value === 0 && $zeroDisables
						? __( '0 (disabled)', 'wp-simple-firewall' )
						: $this->integerLabel( $value, $unit ),
					'is_available' => true,
				];
			}
		}

		$currentIndex = 0;
		foreach ( $stops as $index => $stop ) {
			if ( $stop[ 'value' ] === (string)$option[ 'value' ] ) {
				$currentIndex = $index;
			}
		}

		$note = $option[ 'key' ] === 'track_fakewebcrawler' ? ( new Component\BotActions() )->crawlerDnsNote() : '';
		return [
			'stops'         => $stops,
			'current_index' => $currentIndex,
			'slider_note'   => $note === '' ? null : [
				'id'       => 'Note-'.$option[ 'key' ],
				'severity' => 'info',
				'text'     => $note,
			],
		];
	}

	private function integerLabel( int $value, string $unit ) :string {
		if ( $value === 0 ) {
			return __( 'Off', 'wp-simple-firewall' );
		}
		$units = [
			/* translators: %s: number of seconds */
			'seconds'  => _n( '%s second', '%s seconds', $value, 'wp-simple-firewall' ),
			/* translators: %s: number of minutes */
			'minutes'  => _n( '%s minute', '%s minutes', $value, 'wp-simple-firewall' ),
			/* translators: %s: number of hours */
			'hours'    => _n( '%s hour', '%s hours', $value, 'wp-simple-firewall' ),
			/* translators: %s: number of days */
			'days'     => _n( '%s day', '%s days', $value, 'wp-simple-firewall' ),
			/* translators: %s: number of comments */
			'comments' => _n( '%s comment', '%s comments', $value, 'wp-simple-firewall' ),
			/* translators: %s: number of offenses */
			'offenses' => _n( '%s offense', '%s offenses', $value, 'wp-simple-firewall' ),
			/* translators: %s: number of requests */
			'requests' => _n( '%s request', '%s requests', $value, 'wp-simple-firewall' ),
		];
		return sprintf( $units[ $unit ] ?? '%s', number_format_i18n( $value ) );
	}

	/**
	 * Editable WordPress roles, plus any saved role no longer registered so saving keeps it.
	 * Labels are escaped here: the chips template prints a label as HTML, as it does for choices from the spec.
	 * Every role can be chosen, so each carries the same availability a choice from the spec does.
	 * @return list<array{value:string,name:string,is_on:bool,is_available:true,unavailable_title:''}>
	 */
	private function roleChoices( string $optionKey ) :array {
		$selected = \array_map( 'strval', (array)self::con()->opts->optGet( $optionKey ) );
		$names = \function_exists( 'wp_roles' ) ? wp_roles()->get_names() : [];
		$choices = [];
		foreach ( $names as $role => $name ) {
			$choices[] = [
				'value'             => (string)$role,
				'name'              => esc_html( translate_user_role( $name ) ),
				'is_on'             => \in_array( (string)$role, $selected, true ),
				'is_available'      => true,
				'unavailable_title' => '',
			];
		}
		foreach ( \array_diff( $selected, \array_keys( $names ) ) as $role ) {
			$choices[] = [
				'value'             => $role,
				'name'              => esc_html( $role ),
				'is_on'             => true,
				'is_available'      => true,
				'unavailable_title' => '',
			];
		}
		return $choices;
	}
}
