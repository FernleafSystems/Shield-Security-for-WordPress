<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Events;

/**
 * Counts this request's stat events, and any counts added through the `shield/event_stats` action (such as the firewall
 * rules' per-rule counters, which aren't events), and writes them in one insert at the end of the request.
 */
class StatsWriter extends EventsListener {

	public const ACTION_ADD = 'shield/event_stats';

	/**
	 * @var int[] - key: event; value: count
	 */
	private array $stats = [];

	protected function init() {
		add_action( self::ACTION_ADD, fn( $keys ) => $this->addCounts( \is_array( $keys ) ? $keys : [] ) );
	}

	/**
	 * Adds one to each key, to be written with this request's other stats.
	 */
	public function addCounts( array $keys ) :void {
		foreach ( $keys as $key ) {
			if ( \is_string( $key ) && $key !== '' ) {
				$this->stats[ $key ] = 1 + ( $this->stats[ $key ] ?? 0 );
			}
		}
	}

	protected function captureEvent( string $evt, array $meta = [], array $def = [] ) {
		if ( !empty( $def[ 'stat' ] ) ) {
			$this->stats[ $evt ] = 1 + ( $this->stats[ $evt ] ?? 0 );
		}
	}

	protected function onShutdown() {
		if ( $this->isCommit() ) {
			self::con()->db_con->events->commitEvents( $this->stats );
			$this->stats = [];
		}
	}

	public function isCommit() :bool {
		$con = self::con();
		// Checked before the table, as readying it would create it again once the plugin has been deleted.
		return !empty( $this->stats ) && !$con->plugin_deleting && !$con->is_my_upgrade
			   && $con->db_con->events->isReady();
	}
}
