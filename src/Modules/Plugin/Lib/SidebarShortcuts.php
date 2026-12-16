<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * Site-wide destination IDs. Keep the two lists independent so a master can never overwrite a local choice,
 * and a site that is also a master only shares its own shortcuts.
 */
class SidebarShortcuts {

	use PluginControllerConsumer;

	private const LOCAL = 'sidebar_shortcuts';
	private const SYNCED = 'sidebar_shortcuts_synced';

	/** @return list<string> */
	public function local() :array {
		return $this->read( self::LOCAL );
	}

	/** @return list<string> */
	public function synced() :array {
		return $this->read( self::SYNCED );
	}

	/** @return list<string> */
	private function read( string $key ) :array {
		$ids = \get_option( self::con()->prefix( $key ), [] );
		return \is_array( $ids ) ? \array_values( \array_filter( $ids, 'is_string' ) ) : [];
	}

	/**
	 * IDs are resolved against this site's menu when displayed. Never import links, labels or actions.
	 */
	public function replaceSynced( array $ids ) :void {
		$valid = [];
		foreach ( $ids as $id ) {
			if ( \is_string( $id ) && \preg_match( '/^[a-z][a-z0-9_:]{0,63}$/D', $id ) ) {
				$valid[ $id ] = $id;
			}
		}
		$key = self::con()->prefix( self::SYNCED );
		if ( empty( $valid ) ) {
			\delete_option( $key );
		}
		else {
			\update_option( $key, \array_values( $valid ), false );
		}
	}

	public function deleteAll() :void {
		\delete_option( self::con()->prefix( self::LOCAL ) );
		\delete_option( self::con()->prefix( self::SYNCED ) );
	}

	/** @param array<string,array> $destinations */
	public function change( string $op, string $id, array $destinations ) :bool {
		if ( !isset( $destinations[ $id ] ) || \in_array( $id, $this->synced(), true ) ) {
			return false;
		}
		$local = $this->local();
		$exists = \in_array( $id, $local, true );
		if ( $op === 'add' && !$exists ) {
			$local[] = $id;
		}
		elseif ( $op === 'remove' && $exists ) {
			$local = \array_values( \array_diff( $local, [ $id ] ) );
		}
		else {
			return false;
		}
		return \update_option( self::con()->prefix( self::LOCAL ), $local, false );
	}
}
