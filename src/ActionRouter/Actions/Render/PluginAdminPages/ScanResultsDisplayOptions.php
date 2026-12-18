<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\PluginAdminPages;

/**
 * @phpstan-type DisplayOptions array{
 *   include_ignored:bool,
 *   include_repaired:bool,
 *   include_predicted_clean:bool,
 *   include_deleted:bool,
 *   ignored_only:bool
 * }
 */
class ScanResultsDisplayOptions {

	public const DISPLAY_CONTEXT = 'actions_queue';

	/**
	 * @phpstan-return DisplayOptions
	 */
	public function activeOnly() :array {
		return $this->normalize( null );
	}

	/**
	 * @phpstan-return DisplayOptions
	 */
	public function ignoredOnly() :array {
		return $this->normalize( [ 'ignored_only' => true ] );
	}

	/**
	 * @deprecated Kept for scope builders loaded before an in-place update.
	 * @phpstan-return DisplayOptions
	 */
	public function activeAndIgnored() :array {
		return $this->normalize( [ 'include_ignored' => true ] );
	}

	/**
	 * @param array<string,mixed>|null $options
	 * @phpstan-return DisplayOptions
	 */
	public function normalize( ?array $options ) :array {
		$normalized = [
			'include_ignored'         => $this->toBool( $options[ 'include_ignored' ] ?? false ),
			'include_repaired'        => $this->toBool( $options[ 'include_repaired' ] ?? false ),
			'include_predicted_clean' => $this->toBool( $options[ 'include_predicted_clean' ] ?? false ),
			'include_deleted'         => $this->toBool( $options[ 'include_deleted' ] ?? false ),
			'ignored_only'            => $this->toBool( $options[ 'ignored_only' ] ?? false ),
		];

		if ( $normalized[ 'ignored_only' ] ) {
			$normalized[ 'include_ignored' ] = true;
			$normalized[ 'include_predicted_clean' ] = false;
		}

		return $normalized;
	}

	/**
	 * @return array{
	 *   display_context:string,
	 *   results_display_options:DisplayOptions
	 * }
	 */
	public function buildDisplayContextActionData( ?array $options = null ) :array {
		return [
			'display_context'         => self::DISPLAY_CONTEXT,
			'results_display_options' => $this->normalize( $options ),
		];
	}

	/** @deprecated Kept for queue tables loaded before an in-place update. */
	public function buildExplicitActionData( array $options ) :array {
		return $this->buildDisplayContextActionData( $options );
	}

	/**
	 * @param array<string,mixed>|null $options
	 * @return array{
	 *   display_context:string,
	 *   subject_type:string,
	 *   subject_id:string,
	 *   results_display_options:DisplayOptions
	 * }
	 */
	public function buildSubjectActionData( string $subjectType, string $subjectId, ?array $options = null ) :array {
		return \array_merge(
			$this->buildDisplayContextActionData( $options ),
			[
				'subject_type' => $subjectType,
				'subject_id'   => $subjectId,
			]
		);
	}

	/**
	 * @param array<string,mixed> $actionData
	 * @return array{
	 *   display_context:string,
	 *   results_display_options:DisplayOptions
	 * }&array<string,mixed>
	 */
	public function mergeIntoActionData( array $actionData, ?array $options = null ) :array {
		$options ??= $actionData[ 'results_display_options' ] ?? null;
		return \array_merge( $actionData, $this->buildDisplayContextActionData( \is_array( $options ) ? $options : null ) );
	}

	/**
	 * @param array<string,mixed> $actionData
	 * @phpstan-return DisplayOptions|null
	 */
	public function explicitOptionsFromActionData( array $actionData ) :?array {
		return \is_array( $actionData[ 'results_display_options' ] ?? null )
			? $this->normalize( $actionData[ 'results_display_options' ] )
			: null;
	}

	/**
	 * @param array<string,mixed> $actionData
	 * @phpstan-return DisplayOptions
	 */
	public function currentOptionsFromActionData( array $actionData ) :array {
		return $this->explicitOptionsFromActionData( $actionData ) ?? $this->activeOnly();
	}

	/**
	 * @param mixed $value
	 */
	private function toBool( $value ) :bool {
		if ( \is_bool( $value ) ) {
			return $value;
		}

		if ( \is_string( $value ) || \is_int( $value ) || \is_float( $value ) ) {
			return \filter_var( $value, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE ) ?? false;
		}

		return false;
	}
}
