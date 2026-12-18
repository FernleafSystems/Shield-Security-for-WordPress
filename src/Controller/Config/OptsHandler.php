<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\Config;

use FernleafSystems\Utilities\Data\Adapter\DynPropertiesClass;
use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\Opts\PreStore;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\StoredOption;
use FernleafSystems\Wordpress\Services\Services;

/**
 * @property array[] $mod_opts_free
 * @property array[] $mod_opts_pro
 * @property array[] $mod_opts_all
 */
class OptsHandler extends DynPropertiesClass {

	use PluginControllerConsumer;

	public const TYPE_ALL = 'all';
	public const TYPE_FREE = 'free';
	public const TYPE_PRO = 'pro';

	private array $changes = [];

	private ?array $values = null;

	private bool $merged = false;

	private bool $startedAsPremium = false;

	/**
	 * The stored settings couldn't be read. Writing what's in memory would replace them with defaults.
	 */
	private bool $storeBlocked = false;

	public function __get( string $key ) {
		$val = parent::__get( $key );

		$WP = Services::WpGeneral();

		if ( $val === null ) {

			if ( \preg_match( sprintf( '#^mod_opts_(%s|%s|%s)$#', self::TYPE_FREE, self::TYPE_PRO, self::TYPE_ALL ), $key, $matches ) ) {

				$type = $matches[ 1 ];
				if ( $type === self::TYPE_ALL ) {
					if ( self::con()->plugin_reset ) {
						$val = $this->defaultAllStorageStruct();
					}
					else {
						$val = $WP->getOption( $this->key( self::TYPE_ALL ) );
						if ( !\is_array( $val ) ) {
							$val = [];
						}
					}
				}
				elseif ( self::con()->plugin_reset ) {
					$val = [];
				}
				else {
					$val = $WP->getOption( $this->key( $type ) );
					if ( !\is_array( $val ) ) {
						$val = [];
					}
				}

				$this->{$key} = $val;
			}
		}

		return $val;
	}

	public function values() :array {

		if ( $this->values === null ) {

			$all = $this->mod_opts_all;
			if ( !$this->isUsableStore( $all ) && !self::con()->plugin_reset ) {
				// A cache can say the settings don't exist when they do, so the database decides.
				$all = $this->readStoreUncached();
				if ( $all === null ) {
					$this->storeBlocked = true;
					$all = $this->defaultAllStorageStruct();
				}
			}
			if ( !$this->isUsableStore( $all ) && !$this->storeBlocked ) {
				$all = $this->flatten();
			}

			$this->mod_opts_all = $all;
			$this->values = $all[ 'values' ][ self::TYPE_FREE ];
		}

		if ( !$this->merged ) {
			$this->merged = true;
			if ( self::con()->isPremiumActive() ) {
				$this->startedAsPremium = true;
				$this->values = \array_merge( $this->values, $this->mod_opts_all[ 'values' ][ self::TYPE_PRO ] );
			}
			$this->values = \array_intersect_key( $this->values, self::con()->cfg->configuration->options );

			// Read the old choices before optGet() can supply new-install defaults, even before upgrade cron.
			if ( isset( $this->values[ 'frequency_alert' ] ) && $this->optExists( 'scan_alert_malware' ) ) {
				$migrated = Opts\AlertPreferences::migrate( $this->values );
				foreach ( \array_diff_key( $migrated, $this->values ) as $key => $value ) {
					$this->optSet( $key, $value );
				}
				$excluded = $this->values[ 'xfer_excluded' ] ?? [];
				if ( \is_array( $excluded ) && \array_intersect( [ 'frequency_alert', 'instant_alert_vulnerabilities' ], $excluded ) ) {
					$this->optSet( 'xfer_excluded', Opts\AlertPreferences::migrateExclusions( $excluded ) );
				}
			}
		}

		return $this->values;
	}

	public function resetToDefaults() {
		$this->mod_opts_free = $this->mod_opts_pro = $this->values = [];
		$this->mod_opts_all = $this->defaultAllStorageStruct();
		$this->delete();
	}

	private function key( string $type ) :string {
		return self::con()->prefix( sprintf( 'opts_%s', $type ), '_' );
	}

	public function delete() :void {
		foreach ( [ self::TYPE_ALL, self::TYPE_PRO, self::TYPE_FREE ] as $type ) {
			Services::WpGeneral()->deleteOption( $this->key( $type ) );
		}
	}

	/**
	 * Shield stored its settings in these until 19.1 (2024). Once the settings are stored in one place, nothing should
	 * read them, and they would bring back settings and client sites from then if a settings read ever fell back to
	 * them.
	 */
	public function deleteLegacyStorage() :void {
		if ( $this->isUsableStore( $this->readStoreUncached() ) ) {
			foreach ( [ self::TYPE_FREE, self::TYPE_PRO ] as $type ) {
				Services::WpGeneral()->deleteOption( $this->key( $type ) );
			}
		}
	}

	public function store() {
		$con = self::con();
		$this->values(); // only a read of the stored settings can tell whether they may be overwritten
		if ( !$con->plugin_deleting && !$this->storeBlocked ) {
			add_filter( $con->prefix( 'bypass_is_plugin_admin' ), '__return_true', 1000 );
			$this->preStore();

			if ( !$this->hasChanges() ) {
				remove_filter( $con->prefix( 'bypass_is_plugin_admin' ), '__return_true', 1000 );
				return;
			}

			Services::WpGeneral()->updateOption( $this->key( self::TYPE_ALL ), $this->mod_opts_all );

			$this->postStore();
			remove_filter( $con->prefix( 'bypass_is_plugin_admin' ), '__return_true', 1000 );
		}
	}

	/**
	 * Used only once during migration from other stored data. Can be completely removed eventually.
	 */
	private function flatten() :array {
		$toStore = [
			'version' => self::con()->cfg->version(),
			'values'  => [
				self::TYPE_FREE => [],
				self::TYPE_PRO  => [],
			],
		];

		$xferExcluded = [];

		$flatFree = [];
		foreach ( $this->mod_opts_free as $modOpts ) {

			if ( \is_array( $modOpts[ 'xfer_excluded' ] ?? null ) ) {
				$xferExcluded = \array_merge( $xferExcluded, $modOpts[ 'xfer_excluded' ] );
			}
			unset( $modOpts[ 'xfer_excluded' ] );

			$flatFree = \array_merge( $flatFree, $modOpts );
		}
		$flatFree[ 'xfer_excluded' ] = \array_unique( $xferExcluded );
		\ksort( $flatFree );
		$flatFree = \array_map(
			function ( $optValue ) {
				if ( \is_array( $optValue ) ) {
					\ksort( $optValue );
				}
				return $optValue;
			},
			$flatFree
		);

		$flatPro = [];
		foreach ( $this->mod_opts_pro as $modOpts ) {

			if ( \is_array( $modOpts[ 'xfer_excluded' ] ?? null ) ) {
				$xferExcluded = \array_merge( $xferExcluded, $modOpts[ 'xfer_excluded' ] );
			}
			unset( $modOpts[ 'xfer_excluded' ] );

			foreach ( $modOpts as $optKey => $optValue ) {
				$store = false;
				if ( !isset( $flatFree[ $optKey ] ) ) {
					$flatFree[ $optKey ] = $optValue;
				}
				elseif ( \is_scalar( $optValue ) ) {
					if ( $optValue !== $flatFree[ $optKey ] ) {
						$store = true;
					}
				}
				elseif ( \is_array( $optValue ) ) {
					\ksort( $optValue );
					if ( \serialize( $optValue ) !== \serialize( $flatFree[ $optKey ] ) ) {
						$store = true;
					}
				}
				else {
					$store = true;
				}

				if ( $store ) {
					$flatPro[ $optKey ] = $optValue;
				}
			}
		}
		$flatFree[ 'xfer_excluded' ] = \array_unique( $xferExcluded );
		$flatPro[ 'xfer_excluded' ] = \array_unique( $xferExcluded );
		\ksort( $flatPro );

		$toStore[ 'values' ][ self::TYPE_FREE ] = $flatFree;
		$toStore[ 'values' ][ self::TYPE_PRO ] = $flatPro;

		return $toStore;
	}

	private function preStore() {
		$con = self::con();

		// Pre-process options.
		( new PreStore() )->run();

		do_action( $con->prefix( 'pre_options_store' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Prefixed at runtime: Controller::prefix() gives icwp-wpsf-<name>.

		if ( !empty( $this->changes ) ) {
			( new Opts\FireEventsForChangedOpts() )->run( $this->changes );
		}

		$this->transposeValuesToStore();

		do_action( $con->prefix( 'after_pre_options_store' ), !empty( $this->changes ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Prefixed at runtime: Controller::prefix() gives icwp-wpsf-<name>.
	}

	private function transposeValuesToStore() :void {
		$con = self::con();

		$freeValues = $this->mod_opts_all[ 'values' ][ self::TYPE_FREE ];
		foreach ( $this->values() as $optKey => $optValue ) {
			// if it's a premium option, set it to default on the free set.
			$freeValues[ $optKey ] = ( $this->optDef( $optKey )[ 'premium' ] ?? false ) ?
				$this->optDefault( $optKey ) : $optValue;
			if ( \is_array( $freeValues[ $optKey ] ) ) {
				\ksort( $freeValues[ $optKey ] );
			}
		}
		\ksort( $freeValues );

		$proValues = [];
		foreach ( ( $con->isPremiumActive() && $this->startedAsPremium ) ? $this->values() : $this->mod_opts_all[ 'values' ][ self::TYPE_PRO ] as $optKey => $optValue ) {
			$store = false;

			if ( !isset( $freeValues[ $optKey ] ) ) {
				$freeValues[ $optKey ] = $optValue;
			}
			elseif ( \is_scalar( $optValue ) ) {
				if ( $optValue !== $freeValues[ $optKey ] ) {
					$store = true;
				}
			}
			elseif ( \is_array( $optValue ) ) {
				\ksort( $optValue );
				if ( \serialize( $optValue ) !== \serialize( $freeValues[ $optKey ] ) ) {
					$store = true;
				}
			}
			else {
				$store = true;
			}

			if ( $store ) {
				$proValues[ $optKey ] = $optValue;
			}
		}
		\ksort( $proValues );

		$all[ 'values' ][ self::TYPE_FREE ] = $freeValues;
		$all[ 'values' ][ self::TYPE_PRO ] = $proValues;

		$this->mod_opts_all = $all;
	}

	private function postStore() {
		$this->changes = [];
	}

	public function hasChanges() :bool {
		return !empty( $this->changes );
	}

	public function optCap( string $key ) :?string {
		return $this->optDef( $key )[ 'cap' ] ?? null;
	}

	public function optChanged( string $key ) :bool {
		return isset( $this->changes[ $key ] );
	}

	/**
	 * Use only when you're sure the option key exists.
	 */
	public function optDef( string $key ) :array {
		return self::con()->cfg->configuration->options[ $key ];
	}

	public function optDefault( string $key ) {
		return $this->optDef( $key )[ 'default' ];
	}

	public function optEnforceValueType( string $key, $value ) {
		switch ( $this->optType( $key ) ) {
			case 'boolean':
				$value = (bool)$value;
				break;
			case 'integer':
				$value = (int)$value;
				break;
			case 'email':
			case 'password':
			case 'text':
				$value = (string)$value;
				break;
			case 'array':
			case 'multiple_select':
				if ( !\is_array( $value ) ) {
					$value = (array)$value;
				}
				break;
			default:
				break;
		}
		return $value;
	}

	public function optExists( string $key ) :bool {
		return isset( self::con()->cfg->configuration->options[ $key ] );
	}

	public function optGet( string $key ) {
		$value = $this->values()[ $key ] ?? null;

		if ( $this->optExists( $key ) ) {
			$con = self::con();

			$cap = $this->optCap( $key );
			if ( $value === null
				 || !$this->optIsValueTypeValid( $key, $value )
				 || ( !empty( $cap ) && !$con->caps->hasCap( $cap ) )
				 || ( empty( $cap ) && ( $this->optDef( $key )[ 'premium' ] ?? false ) && !$con->isPremiumActive() )
			) {
				$this->optReset( $key );
				$value = $this->optDefault( $key );
			}

			$value = $this->optEnforceValueType( $key, $value );
		}

		return $value;
	}

	/**
	 * @param mixed $value
	 */
	public function optIs( string $key, $value ) :bool {
		return $this->optGet( $key ) == $value;
	}

	/**
	 * Determine whether current installation has access to a given option, based on capabilities and/or premium status.
	 */
	public function optHasAccess( string $key ) :bool {
		return $this->optExists( $key ) && $this->defHasAccess( $this->optDef( $key ) );
	}

	/**
	 * Whether one choice of a select option can be used on this plan, by the same rule as the option itself: a
	 * choice with a capability needs it, and a choice marked premium needs Pro, even when the option itself is
	 * available to everyone.
	 */
	public function optValueHasAccess( string $key, string $valueKey ) :bool {
		if ( !$this->optHasAccess( $key ) ) {
			return false;
		}
		foreach ( $this->optDef( $key )[ 'value_options' ] ?? [] as $valueOption ) {
			if ( ( $valueOption[ 'value_key' ] ?? null ) === $valueKey ) {
				return $this->defHasAccess( $valueOption );
			}
		}
		return false;
	}

	/**
	 * An option's or a choice's definition: one with a capability needs it, and one marked premium needs Pro.
	 */
	private function defHasAccess( array $def ) :bool {
		return ( empty( $def[ 'cap' ] ) || self::con()->caps->hasCap( $def[ 'cap' ] ) )
			   && ( empty( $def[ 'premium' ] ) || self::con()->isPremiumActive() );
	}

	public function optReset( string $key ) :void {
		$this->optSet( $key, $this->optDefault( $key ) );
	}

	public function optSet( string $key, $newValue ) :self {
		try {
			$current = $this->values()[ $key ] ?? null;
			$newValue = ( new Opts\PreSetOptSanitize( $key, $newValue ) )->run();

			// Here we try to ensure that values that are repeatedly changed properly reflect their changed
			// states, as they may be reverted to their original state and we "think" it's been changed.
			$valueIsDifferent = \serialize( $current ) !== \serialize( $newValue );
			// basically if we're actually resetting back to the original value
			$isResetToOriginal = $valueIsDifferent
								 && isset( $this->changes[ $key ] )
								 && ( \serialize( $this->changes[ $key ] ) === \serialize( $newValue ) );

			if ( $valueIsDifferent ) {
				if ( !isset( $this->changes[ $key ] ) ) {
					$this->changes[ $key ] = $current;
				}
				$this->values[ $key ] = $newValue;
			}

			if ( $isResetToOriginal ) {
				unset( $this->changes[ $key ] );
			}
		}
		catch ( \Exception $e ) {
			// new value was invalid and will not be stored.
		}
		return $this;
	}

	public function optType( string $key ) :string {
		return $this->optDef( $key )[ 'type' ];
	}

	private function optIsValueTypeValid( string $key, $value ) :bool {
		switch ( $this->optType( $key ) ) {
			case 'array':
			case 'multiple_select':
				$valid = \is_array( $value );
				break;
			case 'integer':
				$valid = \is_numeric( $value );
				break;
			default:
				$valid = true;
				break;
		}
		return $valid;
	}

	private function isUsableStore( $all ) :bool {
		return \is_array( $all[ 'values' ][ self::TYPE_FREE ] ?? null )
			   && !empty( $all[ 'values' ][ self::TYPE_FREE ] )
			   && \is_array( $all[ 'values' ][ self::TYPE_PRO ] ?? null );
	}

	/**
	 * @return array|null the stored settings as the database holds them, [] when there are none, or null when the
	 *                    database can't be read
	 */
	private function readStoreUncached() :?array {
		try {
			$raw = ( new StoredOption() )->read( $this->key( self::TYPE_ALL ) );
		}
		catch ( \RuntimeException $e ) {
			return null;
		}
		$value = $raw === null ? null : \maybe_unserialize( $raw );
		return \is_array( $value ) ? $value : [];
	}

	private function defaultAllStorageStruct() :array {
		return [
			'version'       => self::con()->cfg->version(),
			'values'        => [
				self::TYPE_FREE => [],
				self::TYPE_PRO  => [],
			],
			'xfer_excluded' => [],
		];
	}
}
