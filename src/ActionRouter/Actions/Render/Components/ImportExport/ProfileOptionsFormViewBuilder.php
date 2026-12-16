<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\ActionRouter\Actions\Render\Components\ImportExport;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Modules\StringsModules;

/**
 * @phpstan-type ProfileGroup array{
 *   slug:string,
 *   title:string,
 *   subtitle:string,
 *   option_count:int,
 *   included_count:int,
 *   excluded_count:int,
 *   is_sync_included:bool,
 *   sync_next_status:string,
 *   keys_csv:string,
 *   sections:array<int,array{
 *     title_short:string,
 *     options:array<int,array>
 *   }>
 * }
 */
class ProfileOptionsFormViewBuilder {

	private const PROFILE_GROUP_ORDER = [
		'plugin',
		'admin_access_restriction',
		'ips',
		'hack_protect',
		'firewall',
		'login_protect',
		'user_management',
		'comments_filter',
		'integrations',
	];

	/**
	 * @param string[] $profileableKeys
	 * @param string[] $excludedKeys
	 * @return list<ProfileGroup>
	 */
	public function build( array $sections, array $profileableKeys, array $excludedKeys, bool $local ) :array {
		$remaining = \array_flip( $profileableKeys );
		$excludedLookup = \array_flip( $excludedKeys );
		$groups = [];

		foreach ( $sections as $section ) {
			$module = (string)( $section[ 'module' ] ?? '' );
			if ( $module === '' ) {
				continue;
			}
			$options = [];
			$sectionTitle = (string)( $section[ 'title' ] ?? $section[ 'slug' ] ?? '' );
			$sectionTitleShort = (string)( $section[ 'title_short' ] ?? $sectionTitle );
			foreach ( $section[ 'options' ] as $option ) {
				$key = $option[ 'key' ];
				if ( !isset( $remaining[ $key ] ) ) {
					continue;
				}
				unset( $remaining[ $key ] );
				$groups[ $module ] ??= $this->buildEmptyGroup( $module );
				$option += [ 'name' => '', 'summary' => '' ];
				if ( $local ) {
					$option = [
						'key'           => $key,
						'name'          => $option[ 'name' ],
						'summary'       => $option[ 'summary' ],
						'current_value' => $this->currentValue( $option ),
					];
				}
				$option[ 'is_sync_included' ] = !isset( $excludedLookup[ $key ] );
				$option[ 'sync_next_status' ] = $option[ 'is_sync_included' ] ? 'exclude' : 'include';
				$option[ 'search_text' ] = $this->searchText( [
					$option[ 'key' ],
					$option[ 'name' ],
					$option[ 'summary' ],
					$sectionTitle,
					$sectionTitleShort,
					$groups[ $module ][ 'title' ],
					$groups[ $module ][ 'subtitle' ],
				] );
				$options[] = $option;
				$groups[ $module ][ 'option_keys' ][] = $key;
				$groups[ $module ][ 'option_count' ]++;
				if ( $option[ 'is_sync_included' ] ) {
					$groups[ $module ][ 'included_count' ]++;
				}
			}
			if ( !empty( $options ) ) {
				$groups[ $module ][ 'sections' ][] = [
					'title_short' => $sectionTitleShort,
					'options'     => $options,
				];
			}
		}

		$groups = $this->orderGroups( $groups );

		return \array_values( \array_map(
			fn( array $group ) :array => $this->finaliseGroup( $group, $local ),
			$groups
		) );
	}

	/**
	 * @param array<string,array> $groups
	 * @return array<string,array>
	 */
	private function orderGroups( array $groups ) :array {
		$ordered = [];

		foreach ( self::PROFILE_GROUP_ORDER as $module ) {
			if ( isset( $groups[ $module ] ) ) {
				$ordered[ $module ] = $groups[ $module ];
				unset( $groups[ $module ] );
			}
		}

		return $ordered + $groups;
	}

	private function buildEmptyGroup( string $module ) :array {
		$strings = ( new StringsModules() )->getFor( $module );
		return [
			'slug'           => $module,
			'title'          => (string)$strings[ 'name' ],
			'subtitle'       => (string)$strings[ 'subtitle' ],
			'option_count'   => 0,
			'included_count' => 0,
			'option_keys'    => [],
			'sections'       => [],
		];
	}

	private function finaliseGroup( array $group, bool $local ) :array {
		$optionCount = $group[ 'option_count' ];
		$includedCount = $group[ 'included_count' ];
		$excludedCount = $optionCount - $includedCount;
		$isIncluded = $excludedCount === 0;

		$group[ 'excluded_count' ] = $excludedCount;
		$group[ 'is_sync_included' ] = $isIncluded;
		$group[ 'sync_next_status' ] = ( $local ? $includedCount > 0 : $isIncluded ) ? 'exclude' : 'include';
		$group[ 'keys_csv' ] = \implode( ',', $group[ 'option_keys' ] );

		unset( $group[ 'option_keys' ] );
		return $group;
	}

	/** BuildOptionsForDisplay escapes controls for HTML. Give the read-only view plain text to escape once. */
	private function currentValue( array $option ) :string {
		if ( !empty( $option[ 'sensitive' ] ) || $option[ 'type' ] === 'password' ) {
			return __( 'Hidden', 'wp-simple-firewall' );
		}

		$value = $option[ 'value' ];
		switch ( $option[ 'type' ] ) {
			case 'checkbox':
				return $value === 'Y' ? __( 'Enabled', 'wp-simple-firewall' ) : __( 'Disabled', 'wp-simple-firewall' );
			case 'multiple_select':
				if ( empty( $value ) ) {
					return __( 'None selected', 'wp-simple-firewall' );
				}
				$value = \implode( ', ', \array_map(
					static fn( $key ) => $option[ 'value_options' ][ $key ][ 'name' ] ?? $key,
					$value
				) );
				break;
			case 'select':
				$value = $option[ 'value_options' ][ $value ][ 'name' ] ?? $value;
				break;
			default:
				if ( $value === '' ) {
					return __( 'Blank', 'wp-simple-firewall' );
				}
				if ( $option[ 'unit_label' ] !== '' ) {
					$value .= ' '.$option[ 'unit_label' ];
				}
		}
		return \html_entity_decode( (string)$value, ENT_QUOTES, 'UTF-8' );
	}

	private function searchText( array $parts ) :string {
		$text = \implode( ' ', $parts );
		$text = \html_entity_decode( \wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
		$text = \preg_replace( '#\s+#', ' ', $text );
		return \strtolower( \trim( (string)$text ) );
	}
}
