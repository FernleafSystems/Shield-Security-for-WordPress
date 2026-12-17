<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\DBs\BotSignal\Ops;

use FernleafSystems\Wordpress\Services\Services;

class Handler extends \FernleafSystems\Wordpress\Plugin\Core\Databases\Base\Handler {

	private bool $hasLegacySchema = false;

	protected function run() {
		parent::run();

		// Keep local bot protection working if only the retired upload column couldn't be removed.
		if ( !parent::isReady() && $this->tableExists() ) {
			$schema = $this->getTableSchema();
			$actual = Services::WpDb()->getColumnsForTable( $schema->table, 'strtolower' );
			$required = $schema->getColumnNames();
			$this->hasLegacySchema = empty( \array_diff( $required, $actual ) )
									 && \array_values( \array_diff( $actual, $required ) ) === [ 'snsent_at' ];
			if ( $this->hasLegacySchema ) {
				static::GetTableReadyCache()->setReady( $schema );
			}
		}
	}

	public function isReady() :bool {
		return parent::isReady() || $this->hasLegacySchema;
	}

	public function reset() {
		$this->hasLegacySchema = false;
		parent::reset();
	}
}
