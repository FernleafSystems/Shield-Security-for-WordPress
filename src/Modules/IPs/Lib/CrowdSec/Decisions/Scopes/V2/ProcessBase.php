<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Decisions\Scopes\V2;

use FernleafSystems\Utilities\Data\Adapter\DynPropertiesClass;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\IPs\Lib\CrowdSec\Exceptions\DecisionsStreamDataIntegrityFailedException;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

/**
 * @property int   $minimum_expires_at
 * @property float $timer_start
 */
abstract class ProcessBase extends DynPropertiesClass {
	use PluginControllerConsumer;

	public const SCOPE = '';

	private const EMPTY_COUNTS = [
		'received'   => 0,
		'rejected'   => 0,
		'duplicates' => 0,
		'existing'   => 0,
		'renewed'    => 0,
		'inserted'   => 0,
		'removed'    => 0,
	];

	protected array $newDecisions = [];

	protected array $deletedDecisions = [];

	protected array $counts = self::EMPTY_COUNTS;

	/**
	 * @return mixed
	 */
	public function __get( string $key ) {

		$value = parent::__get( $key );

		switch ( $key ) {
			case 'minimum_expires_at':
				$value = (int)\max( 0, $value );
				break;
			default:
				break;
		}

		return $value;
	}

	/**
	 * @throws DecisionsStreamDataIntegrityFailedException
	 * @throws \RuntimeException
	 */
	public function run( array $stream ) :array {
		// Even an empty feed has decision keys. The client also returns [] for some HTTP errors.
		if ( !\array_key_exists( 'new', $stream ) && !\array_key_exists( 'deleted', $stream ) ) {
			throw new DecisionsStreamDataIntegrityFailedException( 'Unrecognised decisions stream.' );
		}
		if ( isset( $stream[ 'new' ] ) && !\is_array( $stream[ 'new' ] ) ) {
			throw new DecisionsStreamDataIntegrityFailedException( "Decisions Stream 'new' data wasn't of the correct format: array" );
		}
		if ( isset( $stream[ 'deleted' ] ) && !\is_array( $stream[ 'deleted' ] ) ) {
			throw new DecisionsStreamDataIntegrityFailedException( "Decisions Stream 'deleted' data wasn't of the correct format: array" );
		}

		$this->counts = self::EMPTY_COUNTS;
		$this->preRun();
		$this->timer_start = \microtime( true );
		$this->deletedDecisions = $this->extractScopeDecisionData_Deleted( $stream[ 'deleted' ] ?? [] );
		$this->newDecisions = $this->extractScopeDecisionData_New( $stream[ 'new' ] ?? [] );
		unset( $stream );

		$deletedCount = empty( $this->deletedDecisions ) ? 0 : $this->processDeleted();
		$newCount = empty( $this->newDecisions ) ? 0 : $this->processNew();

		if ( $newCount > 0 || $deletedCount > 0 ) {
			self::con()->comps->events->fireEvent( 'crowdsec_decisions_acquired', [
				'audit_params' => [
					'count_new'     => $newCount,
					'count_deleted' => $deletedCount,
					'scope'         => static::SCOPE,
					'time_taken'    => round( microtime( true ) - $this->timer_start ),
				]
			] );
		}

		$this->postRun();

		$this->counts[ 'inserted' ] = $newCount;
		$this->counts[ 'removed' ] = $deletedCount;
		return $this->counts;
	}

	protected function preRun() {
	}

	protected function postRun() {
	}

	abstract protected function processDeleted(): int;

	abstract protected function processNew(): int;

	abstract protected function extractScopeDecisionData_New( array $rawDecisionsGroups ): array;

	abstract protected function extractScopeDecisionData_Deleted( array $rawDecisionsGroups ): array;

	/**
	 * @throws \Exception
	 */
	protected function getDecisionExpiresAt( array $decision, int $hourStart ): int {
		if ( !\is_string( $decision[ 'duration' ] ?? null ) ) {
			throw new \Exception( 'Missing or invalid decision duration.' );
		}
		if ( !preg_match( '#^(\d+)([a-z])$#i', $decision[ 'duration' ], $matches ) ) {
			throw new \Exception( sprintf( "Decision duration not of the correct format (123h): %s", $decision[ 'duration' ] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: caught and discarded by ProcessIPs::extractScopeDecisionData_New(); never shown.
		}

		switch ( $matches[ 2 ] ) {
			case 'h':
				$expiresAt = $hourStart + (int)$matches[ 1 ]*\HOUR_IN_SECONDS;
				// The timestamp must fit both a PHP integer and the unsigned INT column.
				if ( $expiresAt > \min( \PHP_INT_MAX, 0xFFFFFFFF ) ) {
					throw new \Exception( 'Decision expiry exceeds the supported timestamp range.' );
				}
				break;
			default:
				throw new \Exception( sprintf( "Unsupported decision format notation: '%s'", $matches[ 2 ] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: caught and discarded by ProcessIPs::extractScopeDecisionData_New(); never shown.
		}

		if ( $expiresAt < $this->minimum_expires_at ) {
			throw new \Exception( sprintf( 'We only accept the data with "expires at" greater than %s.', $this->minimum_expires_at ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: caught and discarded by ProcessIPs::extractScopeDecisionData_New(); never shown.
		}

		return $expiresAt;
	}

	protected function getDecisionValuesFromGroup( array $group ) :array {
		return ( $group[ 'scope' ] ?? null ) === static::SCOPE && \is_array( $group[ 'decisions' ] ?? null )
			? $group[ 'decisions' ]
			: [];
	}
}
