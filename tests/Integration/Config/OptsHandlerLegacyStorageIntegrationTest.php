<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\Config;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\Config\OptsHandler;
use FernleafSystems\Wordpress\Plugin\Shield\Modules\Plugin\Lib\CleanOldOptions;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldIntegrationTestCase;

/**
 * Settings stored before 19.1 (2024) stay in the old per-type options until deleted. A settings read that falls back
 * to them brings back the settings and client sites of that time.
 */
class OptsHandlerLegacyStorageIntegrationTest extends ShieldIntegrationTestCase {

	private const OLD_SITE = 'https://gone-long-ago.example.com';
	private const MIGRATED_AT = 1700000000;

	/**
	 * @var callable[]
	 */
	private array $filters = [];

	private ?bool $suppressErrorsBefore = null;

	public function set_up() {
		parent::set_up();

		$con = $this->requireController();
		$con->opts
			->optSet( 'importexport_whitelist', [] )
			->optSet( 'importexport_sites_migrated_at', self::MIGRATED_AT );
		if ( $con->opts->hasChanges() ) {
			$con->opts->store();
		}
		$this->writeLegacyRows();
	}

	public function tear_down() {
		global $wpdb;
		foreach ( $this->filters as $hook => $filter ) {
			remove_filter( $hook, $filter );
		}
		if ( $this->suppressErrorsBefore !== null ) {
			$wpdb->suppress_errors( $this->suppressErrorsBefore );
		}
		$con = static::con();
		if ( $con !== null ) {
			$con->opts = new OptsHandler();
		}
		parent::tear_down();
	}

	public function test_unusable_cached_read_uses_the_stored_settings_not_the_legacy_ones() :void {
		$this->makeCachedReadUnusable();

		$opts = $this->freshOpts();

		$this->assertSame( [], $opts->optGet( 'importexport_whitelist' ) );
		$this->assertSame( self::MIGRATED_AT, $opts->optGet( 'importexport_sites_migrated_at' ) );
	}

	public function test_failed_database_read_neither_uses_legacy_settings_nor_overwrites_stored_ones() :void {
		$storedBefore = $this->rawRow( $this->key( 'all' ) );
		$this->makeCachedReadUnusable();
		$this->failDirectReadsOf( $this->key( 'all' ) );

		$opts = $this->freshOpts();
		$whitelist = $opts->optGet( 'importexport_whitelist' );
		$opts->optSet( 'importexport_sites_migrated_at', 1 );
		$opts->store();

		$this->assertSame( [], $whitelist );
		$this->assertSame( $storedBefore, $this->rawRow( $this->key( 'all' ) ) );
	}

	public function test_daily_cleanup_deletes_legacy_storage_once_settings_are_stored() :void {
		( new CleanOldOptions() )->execute();

		$this->assertNull( $this->rawRow( $this->key( 'free' ) ) );
		$this->assertNull( $this->rawRow( $this->key( 'pro' ) ) );
		$this->assertNotNull( $this->rawRow( $this->key( 'all' ) ) );
	}

	public function test_daily_cleanup_keeps_legacy_storage_while_settings_have_not_been_stored() :void {
		delete_option( $this->key( 'all' ) );

		( new CleanOldOptions() )->execute();

		$this->assertNotNull( $this->rawRow( $this->key( 'free' ) ) );
		$this->assertNotNull( $this->rawRow( $this->key( 'pro' ) ) );
	}

	private function writeLegacyRows() :void {
		$legacy = [
			'plugin' => [
				'importexport_enable'    => 'Y',
				'importexport_whitelist' => [ self::OLD_SITE ],
			],
		];
		update_option( $this->key( 'free' ), $legacy );
		update_option( $this->key( 'pro' ), $legacy );
	}

	private function makeCachedReadUnusable() :void {
		$this->addFilter( 'pre_option_'.$this->key( 'all' ), fn() => '' );
	}

	private function failDirectReadsOf( string $optionName ) :void {
		global $wpdb;
		$this->addFilter( 'query', function ( $query ) use ( $optionName ) {
			return \is_string( $query ) && \strpos( $query, 'SELECT `option_value`' ) === 0
				   && \strpos( $query, $optionName ) !== false
				? 'SELECT * FROM `shield_test_missing_table`;'
				: $query;
		} );
		$this->suppressErrorsBefore = $wpdb->suppress_errors( true );
	}

	private function addFilter( string $hook, callable $filter ) :void {
		add_filter( $hook, $filter );
		$this->filters[ $hook ] = $filter;
	}

	private function freshOpts() :OptsHandler {
		$con = $this->requireController();
		$con->opts = new OptsHandler();
		return $con->opts;
	}

	private function key( string $type ) :string {
		return $this->requireController()->prefix( 'opts_'.$type, '_' );
	}

	private function rawRow( string $optionName ) :?string {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
			$optionName
		) );
		return \is_string( $value ) ? $value : null;
	}
}
