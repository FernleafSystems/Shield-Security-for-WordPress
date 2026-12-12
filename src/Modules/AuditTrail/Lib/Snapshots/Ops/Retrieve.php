<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\AuditTrail\Lib\Snapshots\Ops;

use FernleafSystems\Wordpress\Plugin\Shield\DBs\Snapshots\Ops as SnapshotsDB;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Services\Services;

class Retrieve {

	use PluginControllerConsumer;

	/**
	 * @deprecated 22.5.3 - snapshots are checked by slug with slugs(); kept for code loaded before an in-place update.
	 */
	public function count() :int {
		return self::con()
			->db_con
			->activity_snapshots
			->getQuerySelector()
			->count();
	}

	/**
	 * @return string[]
	 */
	public function slugs() :array {
		// Written out: the query builder orders by created_at, which MySQL rejects with DISTINCT under ONLY_FULL_GROUP_BY.
		$rows = Services::WpDb()->selectCustom( \sprintf( 'SELECT DISTINCT `slug` FROM `%s`;',
			self::con()->db_con->activity_snapshots->getTableSchema()->table ) );
		return \is_array( $rows ) ? \array_map( fn( array $row ) => (string)$row[ 'slug' ], $rows ) : [];
	}

	/**
	 * Only one snapshot is kept for each slug, so any older one found is deleted. Of two saved in the same second, the
	 * later insert is kept.
	 */
	public function bySlug( string $slug ) :?SnapshotsDB\Record {
		/** @var SnapshotsDB\Select $selector */
		$selector = self::con()
			->db_con
			->activity_snapshots
			->getQuerySelector()
			->setNoOrderBy();

		$latest = null;
		$toDelete = [];
		foreach ( $selector->filterBySlug( $slug )->queryWithResult() as $record ) {
			/** @var SnapshotsDB\Record $record */
			if ( $latest === null
				 || $record->created_at > $latest->created_at
				 || ( $record->created_at === $latest->created_at && $record->id > $latest->id ) ) {
				if ( $latest !== null ) {
					$toDelete[] = $latest->id;
				}
				$latest = $record;
			}
			else {
				$toDelete[] = $record->id;
			}
		}

		if ( !empty( $toDelete ) ) {
			self::con()
				->db_con
				->activity_snapshots
				->getQueryDeleter()
				->addWhereIn( 'id', $toDelete )
				->query();
		}

		return $latest;
	}

	/**
	 * @return SnapshotsDB\Record[]
	 * @deprecated 22.5.3 - snapshots load one at a time with bySlug(); kept for code loaded before an in-place update.
	 */
	public function all() :array {
		/** @var SnapshotsDB\Record[] $snaps */
		$snaps = [];
		$selector = self::con()
			->db_con
			->activity_snapshots
			->getQuerySelector()
			->setNoOrderBy();

		$toDelete = [];
		foreach ( $selector->queryWithResult() as $record ) {
			/** @var SnapshotsDB\Record $record */
			if ( isset( $snaps[ $record->slug ] ) && $snaps[ $record->slug ]->created_at > $record->created_at ) {
				$toDelete[] = $record->id;
				continue;
			}
			$snaps[ $record->slug ] = $record;
		}

		// This shouldn't be necessary, but we build this in here defensively, just in case snapshots start to cumulate
		if ( !empty( $toDelete ) ) {
			self::con()
				->db_con
				->activity_snapshots
				->getQueryDeleter()
				->addWhereIn( 'id', $toDelete )
				->query();
		}

		return $snaps;
	}
}
