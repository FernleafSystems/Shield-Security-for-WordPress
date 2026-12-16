<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

class ResolveSubmittedOptionValues {

	use PluginControllerConsumer;

	/**
	 * @param array<string,mixed> $form
	 * @return array{values:array<string,mixed>,submitted_keys:string[]}
	 * @throws \Exception
	 */
	public function resolve( array $form ) :array {
		$optsCon = self::con()->opts;
		$submittedKeys = \array_values( \array_filter( \array_map( '\trim', \explode( ',', (string)( $form[ 'all_opts_keys' ] ?? '' ) ) ) ) );
		$values = [];

		foreach ( $submittedKeys as $optKey ) {

			if ( !$optsCon->optExists( $optKey ) || $optsCon->optDef( $optKey )[ 'section' ] === 'section_hidden' ) {
				continue;
			}

			$optType = $optsCon->optType( $optKey );
			if ( $optType === 'noneditable_text' ) {
				continue;
			}

			$optValue = $form[ $optKey ] ?? null;
			if ( \is_null( $optValue ) ) {

				if ( \in_array( $optType, [ 'text', 'email' ] ) ) {
					continue;
				}
				elseif ( $optType === 'checkbox' ) {
					$optValue = 'N';
				}
				elseif ( $optType === 'integer' ) {
					$optValue = 0;
				}
				elseif ( $optType === 'multiple_select' ) {
					$optValue = [];
				}
			}
			elseif ( $optKey === 'file_scan_areas' && \is_array( $optValue ) ) {
				// A change in visual order alone mustn't change the serialized settings or trigger profile sync.
				$ordered = \array_filter(
					\array_column( $optsCon->optDef( $optKey )[ 'value_options' ], 'value_key' ),
					static fn( string $area ) :bool => \in_array( $area, $optValue, true )
				);
				// Leave unknown or malformed submissions intact for the existing option validator.
				if ( \count( $ordered ) === \count( $optValue ) ) {
					$optValue = \array_values( $ordered );
				}
			}
			elseif ( $optType === 'password' ) {
				$tempValue = \trim( (string)$optValue );
				if ( $tempValue === '' ) {
					continue;
				}

				$confirm = $form[ $optKey.'_confirm' ] ?? null;
				if ( $tempValue !== $confirm ) {
					throw new \Exception( __( 'Password values do not match.', 'wp-simple-firewall' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: caught by HandleOptionsSaveRequest::handleSave() (boolean result) and ImportExportProfileOptionsSave::exec() (generic message); never shown.
				}

				$optValue = \hash( 'md5', $tempValue );
			}
			elseif ( $optType === 'array' ) {
				// A list arrives as textarea lines, or as ticked choices (such as roles) from a Configure panel.
				$lines = \is_array( $optValue )
					? \array_map( static fn( $value ) :string => sanitize_text_field( (string)$value ), $optValue )
					: \explode( "\n", esc_textarea( (string)$optValue ) );
				$optValue = \array_values( \array_filter(
					\array_map( '\trim', $lines ),
					static fn( string $value ) :bool => $value !== ''
				) );
			}

			$values[ $optKey ] = $optValue;
		}

		return [
			'values'         => $values,
			'submitted_keys' => $submittedKeys,
		];
	}
}
