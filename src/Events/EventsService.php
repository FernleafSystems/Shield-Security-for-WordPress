<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Events;

use FernleafSystems\Wordpress\Plugin\Shield\Logging\NormaliseLogLevel;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;

class EventsService {

	use PluginControllerConsumer;

	/**
	 * @var array[]
	 */
	private array $events;

	public function eventExists( string $eventKey ) :bool {
		return !empty( $this->getEventDef( $eventKey ) );
	}

	public function fireEvent( string $event, array $meta = [] ) {
		try {
			if ( !$this->eventExists( $event ) ) {
				/* translators: %s: event name */
				throw new \Exception( sprintf( __( 'Event %s does not exist.', 'wp-simple-firewall' ), $event ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: thrown inside fireEvent()'s own try block, which swallows it; never shown.
			}
			do_action(
				'shield/event',
				$event,
				$this->verifyAuditParams( $event, $meta ),
				$this->getEventDef( $event )
			);
		}
		catch ( \Exception $e ) {
		}
	}

	/**
	 * @throws \Exception
	 */
	private function verifyAuditParams( string $event, array $meta ) :array {
		$def = $this->getEventDef( $event )[ 'audit_params' ] ?? [];

		if ( empty( $def ) && !empty( $meta[ 'audit_params' ] ) ) {
			/* translators: %s: event name */
			ErrorLog::write( sprintf( __( 'WARNING: Event (%s) receives params but none are defined.', 'wp-simple-firewall' ), $event ) );
		}
		elseif ( !empty( $def ) ) {

			// Built-in user events can still describe an unresolved account (for example, a failed reset).
			if ( \in_array( 'subject_user_id', $def, true ) && !\str_starts_with( $event, 'custom_' ) ) {
				$subject = $meta[ 'audit_params' ][ 'subject_user_id' ] ?? null;
				if ( !\is_int( $subject ) || $subject <= 0 ) {
					unset( $meta[ 'audit_params' ][ 'subject_user_id' ] );
					$def = \array_diff( $def, [ 'subject_user_id' ] );
				}
			}

			$metaParams = \array_keys( $meta[ 'audit_params' ] ?? [] );
			$missingParams = \array_diff( $def, $metaParams );
			if ( !empty( $missingParams ) ) {
				/* translators: %1$s: event, %2$s: missing parameters */
				throw new \Exception( sprintf( __( 'Event (%1$s) definition has audit parameters that are not present: %2$s', 'wp-simple-firewall' ), $event, \implode( ', ', $missingParams ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: verifyAuditParams() is only called by fireEvent(), which swallows it; never shown.
			}

			$allowedParams = \array_merge( $def, [ 'snapshot_discovery' ] );
			$extraMetaParams = \array_diff( $metaParams, $allowedParams );
			if ( !empty( $extraMetaParams ) ) {
				// Previously we threw an exception. Now we just clean out the unwanted params.
				$meta[ 'audit_params' ] = \array_intersect_key( $meta[ 'audit_params' ], \array_flip( $allowedParams ) );
			}
		}
		return $meta;
	}

	/**
	 * @return array[]
	 */
	public function getEvents() :array {
		if ( !isset( $this->events ) ) {
			$built = $this->buildEvents( self::con()->cfg->configuration->events );
			$filtered = apply_filters( 'shield/events/definitions', $built );
			$events = \is_array( $filtered ) ? $filtered : $built;
			foreach ( $events as $eventKey => $event ) {
				$isValidEvent = \is_string( $eventKey )
					&& \is_array( $event )
					&& ( $event[ 'key' ] ?? null ) === $eventKey
					&& ( !\array_key_exists( 'level', $event ) || \is_string( $event[ 'level' ] ) )
					&& ( !\array_key_exists( 'audit_params', $event ) || (
						\is_array( $event[ 'audit_params' ] )
						&& \count( \array_filter( $event[ 'audit_params' ], '\is_string' ) ) === \count( $event[ 'audit_params' ] )
					) );
				if ( $isValidEvent && \str_starts_with( $eventKey, 'custom_' ) ) {
					$strings = $event[ 'strings' ] ?? null;
					$isValidEvent = \is_array( $strings )
						&& ( !isset( $strings[ 'name' ] ) || \is_string( $strings[ 'name' ] ) )
						&& ( !isset( $strings[ 'audit' ] ) || (
							\is_array( $strings[ 'audit' ] )
							&& \count( \array_filter( $strings[ 'audit' ], '\is_string' ) ) === \count( $strings[ 'audit' ] )
						) );
				}
				if ( !$isValidEvent ) {
					if ( isset( $built[ $eventKey ] ) ) {
						$events[ $eventKey ] = $built[ $eventKey ];
					}
					else {
						unset( $events[ $eventKey ] );
					}
				}
			}
			$this->events = $this->normaliseEventLevels( $events );
		}
		if ( empty( $this->events ) ) {
			/* translators: %s: plugin name */
			ErrorLog::write( sprintf( __( '%s event definitions are empty or not in the correct format.', 'wp-simple-firewall' ), self::con()->labels->Name ) );
		}

		try {
			// must come after $this->events is defined.
			$custom = $this->buildCustomEvents();
		}
		catch ( \Exception $e ) {
			$custom = [];
		}

		return \array_merge( $this->events, $custom );
	}

	/**
	 * @throws \Exception
	 */
	private function buildCustomEvents() :array {
		$custom = [];

		if ( self::con()->isPremiumActive() ) {

			$events = apply_filters( 'shield/events/custom_definitions', [] );
			if ( !\is_array( $events ) ) {
				throw new \Exception( __( "Custom events must be provided as an array. Please ensure the filter returns only an array.", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: buildCustomEvents() is only called by getEvents(), which catches it and drops the custom events; never shown.
			}

			$events = \array_filter( $events );
			foreach ( $events as $evtKey => $evtDef ) {
				if ( !\is_array( $evtDef ) ) {
					throw new \Exception( __( "All custom event definitions must be provided as arrays.", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: buildCustomEvents() is only called by getEvents(), which catches it and drops the custom events; never shown.
				}
				if ( \is_numeric( $evtKey ) || !\preg_match( '#^custom_[a-z_]{1,43}$#', $evtKey ) ) {
					throw new \Exception( __( "All custom event keys must be strings, lowercase, length 10-50, prefixed with 'custom_', and contain only letters and underscores.", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: buildCustomEvents() is only called by getEvents(), which catches it and drops the custom events; never shown.
				}
				if ( !isset( $evtDef[ 'strings' ] ) || !\is_array( $evtDef[ 'strings' ] ) ) {
					throw new \Exception( __( "All custom events must supply an array of strings with key 'strings'.", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: buildCustomEvents() is only called by getEvents(), which catches it and drops the custom events; never shown.
				}
				if ( empty( $evtDef[ 'strings' ][ 'name' ] ) || !\is_string( $evtDef[ 'strings' ][ 'name' ] ) ) {
					throw new \Exception( __( "All custom events must supply a 'name' as a string within the 'strings' array.", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: buildCustomEvents() is only called by getEvents(), which catches it and drops the custom events; never shown.
				}
				if ( empty( $evtDef[ 'strings' ][ 'audit' ] ) || !\is_array( $evtDef[ 'strings' ][ 'audit' ] ) ) {
					throw new \Exception( __( "All custom events must supply an array of strings with key 'audit' to be displayed in the Activity Log to describe the event.", 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: buildCustomEvents() is only called by getEvents(), which catches it and drops the custom events; never shown.
				}

				// Clean out the audit strings to ensure type consistency later.
				$events[ $evtKey ][ 'strings' ][ 'audit' ] = \array_filter( $evtDef[ 'strings' ][ 'audit' ], function ( $auditString ) {
					return !empty( $auditString ) && \is_string( $auditString );
				} );
			}

			$custom = $this->buildEvents( $events );
		}

		return $custom;
	}

	public function getEventDef( string $eventKey ) :?array {
		return $this->getEvents()[ $eventKey ] ?? null;
	}

	public function getEventName( string $event ) :string {
		return $this->getEventStrings( $event )[ 'name' ] ?? '';
	}

	public function getEventAuditStrings( string $event ) :array {
		return $this->getEventStrings( $event )[ 'audit' ] ?? [];
	}

	public function getEventStrings( string $evt ) :array {
		return $this->eventExists( $evt ) ?
			( \str_starts_with( $evt, 'custom_' ) ? $this->getEventDef( $evt )[ 'strings' ] : ( new EventStrings() )->for( $evt ) )
			: [];
	}

	/**
	 * @return string[]
	 */
	public function getEventNames() :array {
		return \array_map( fn( $evt ) => $this->getEventName( $evt[ 'key' ] ), $this->getEvents() );
	}

	private function buildEvents( array $events ) :array {
		$defaults = [
			'level'              => 'notice', // events default at "notice" level
			'stat'               => true,
			'audit'              => true,
			'recent'             => false, // whether to show in the recent events logs
			'offense'            => false, // whether to mark offense against IP
			'suppress_offense'   => false, // events that normally trigger offense can be forcefully suppressed
			'audit_multiple'     => false, // allow multiple audit entries in the same request
			'audit_countable'    => false, // allow shortcut to audit trail to allow events to be counted
			'snapshot_discovery' => false, // event is captured through snapshot discovery
			'audit_params'       => [],
			'data'               => [], // a general container for general event-specific-related data
		];
		foreach ( $events as $eventKey => $evt ) {
			$events[ $eventKey ] = \array_merge( $defaults, $evt );
			$events[ $eventKey ][ 'level' ] = NormaliseLogLevel::forEvent( (string)( $events[ $eventKey ][ 'level' ] ?? '' ) );
			$events[ $eventKey ][ 'key' ] = $eventKey;
		}
		return $events;
	}

	private function normaliseEventLevels( array $events ) :array {
		foreach ( $events as $eventKey => $event ) {
			if ( \is_array( $event ) ) {
				$events[ $eventKey ][ 'level' ] = NormaliseLogLevel::forEvent( (string)( $event[ 'level' ] ?? '' ) );
			}
		}
		return $events;
	}
}
