<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\I18n;

use FernleafSystems\Wordpress\Plugin\Shield\Controller\I18n\LoadTextDomain;
use FernleafSystems\Wordpress\Plugin\Shield\Tests\Integration\ShieldWordPressTestCase;

class LoadTextDomainLanguageOverrideIntegrationTest extends ShieldWordPressTestCase {

	private LoadTextDomain $loader;

	/**
	 * @var mixed
	 */
	private $originalTranslationCfg;

	/**
	 * @var array<string,string> locale => downloaded .mo path
	 */
	private array $downloaded = [];

	public function set_up() {
		parent::set_up();

		$this->loader = new LoadTextDomain();
		$this->loader->run();
		$this->setLanguageOverride( '' );

		// ShieldNET has these, and they've been downloaded.
		$this->originalTranslationCfg = self::con()->opts->optGet( 'translation_config' );
		$locales = [ 'de_DE', 'fr_FR', 'zh_CN', 'zh_TW' ];
		self::con()->opts->optSet( 'translation_config', [
			'locales' => \array_fill_keys( $locales, [ 'hash' => 'fixture-hash', 'hash_type' => 'sha256' ] ),
		] );
		foreach ( $locales as $locale ) {
			$this->downloaded[ $locale ] = $this->writeDownloadedTranslation( $locale );
		}
	}

	public function tear_down() {
		foreach ( $this->downloaded as $path ) {
			@\unlink( $path );
		}
		self::con()->opts->optSet( 'translation_config', $this->originalTranslationCfg );
		$this->setLanguageOverride( '' );
		remove_filter( 'load_textdomain_mofile', [ $this->loader, 'onLoadTextdomainMofile' ], 100 );
		remove_action( 'shutdown', [ $this->loader, 'queueLocalesForDownload' ] );
		parent::tear_down();
	}

	public function testLanguageOverrideSelectsMatchingDownloadedLocale() :void {
		$this->setLanguageOverride( 'de' );
		$this->assertSame( $this->downloaded[ 'de_DE' ], $this->resolveMoForPluginDomain( $this->wordPressMoPath( 'fr_FR' ) ) );
	}

	public function testLanguageOverrideUsesFirstAvailableLocaleForLanguage() :void {
		$this->setLanguageOverride( 'zh' );
		$this->assertSame( $this->downloaded[ 'zh_CN' ], $this->resolveMoForPluginDomain( $this->wordPressMoPath( 'fr_FR' ) ) );
	}

	public function testLanguageOverrideWithoutMatchAvoidsUnrelatedLocaleFile() :void {
		$this->setLanguageOverride( 'en' );
		$this->assertSame( '', $this->resolveMoForPluginDomain( $this->downloaded[ 'de_DE' ] ) );
	}

	public function testNoOverrideUsesPluginLocaleTarget() :void {
		$resolved = $this->invokeWithPluginLocale( 'fr_FR', fn() => $this->resolveMoForPluginDomain( $this->downloaded[ 'de_DE' ] ) );
		$this->assertSame( $this->downloaded[ 'fr_FR' ], $resolved );
	}

	public function testOverrideLanguageTakesPrecedenceOverPluginLocale() :void {
		$this->setLanguageOverride( 'de' );
		$resolved = $this->invokeWithPluginLocale( 'fr_FR', fn() => $this->resolveMoForPluginDomain( $this->downloaded[ 'fr_FR' ] ) );
		$this->assertSame( $this->downloaded[ 'de_DE' ], $resolved );
	}

	public function testLanguageOverrideIsNormalisedOnStore() :void {
		$con = self::con();
		$this->assertNotNull( $con );

		$con->opts->optSet( 'language_override', 'EN' )->store();
		$this->assertSame( 'en', (string)$con->opts->optGet( 'language_override' ) );
	}

	public function testInvalidLanguageOverrideIsSanitizedToEmptyOnStore() :void {
		$con = self::con();
		$this->assertNotNull( $con );

		$con->opts->optSet( 'language_override', 'ENG<script>' )->store();
		$this->assertSame( '', (string)$con->opts->optGet( 'language_override' ) );
	}

	public function testOverrideHoldsWhenStringsAreTranslatedDuringRealTextdomainLoad() :void {
		global $wp_textdomain_registry;
		$con = self::con();
		$this->assertNotNull( $con );
		$domain = $con->getTextDomain();
		$locale = determine_locale();
		$sentinel = 'Shield nested-load sentinel';

		$dir = trailingslashit( get_temp_dir() ).'shield-i18n-'.wp_generate_password( 8, false, false );
		$this->assertTrue( wp_mkdir_p( $dir ) );
		$moFile = $dir.'/'.$domain.'-'.$locale.'.mo';
		$mo = new \MO();
		$mo->add_entry( new \Translation_Entry( [ 'singular' => $sentinel, 'translations' => [ 'Foreign sentinel' ] ] ) );
		$this->assertTrue( $mo->export_to_file( $moFile ) );

		$previousPath = $wp_textdomain_registry->get( $domain, $locale );
		$translatedDuringChoice = false;
		$translateDuringChoice = function ( $pluginLocale, $filterDomain ) use ( $domain, $sentinel, &$translatedDuringChoice ) {
			if ( $filterDomain === $domain && !$translatedDuringChoice ) {
				$translatedDuringChoice = true;
				__( $sentinel, $domain );
			}
			return $pluginLocale;
		};

		try {
			unload_textdomain( $domain, true );
			$wp_textdomain_registry->set( $domain, $locale, trailingslashit( $dir ) );

			// Control: without an override, the catalogue loads.
			load_textdomain( $domain, $moFile, $locale );
			$this->assertSame( 'Foreign sentinel', __( $sentinel, $domain ) );
			unload_textdomain( $domain, true );

			$this->setLanguageOverride( 'en' );
			add_filter( 'plugin_locale', $translateDuringChoice, 10, 2 );
			load_textdomain( $domain, $moFile, $locale );

			$this->assertTrue( $translatedDuringChoice, 'A string should be translated while the file is chosen.' );
			$this->assertSame( $sentinel, __( $sentinel, $domain ), 'The override must hold after a nested load.' );
		}
		finally {
			remove_filter( 'plugin_locale', $translateDuringChoice, 10 );
			unload_textdomain( $domain, true );
			$wp_textdomain_registry->set( $domain, $locale, $previousPath );
			@\unlink( $moFile );
			@\rmdir( $dir );
		}
	}

	public function testFilterIgnoredForDifferentDomain() :void {
		$this->setLanguageOverride( 'de' );
		$sourcePath = $this->wordPressMoPath( 'fr_FR' );
		$this->assertSame( $sourcePath, apply_filters( 'load_textdomain_mofile', $sourcePath, 'another-text-domain' ) );
	}

	/**
	 * @return mixed
	 */
	private function invokeWithPluginLocale( string $locale, callable $invoke ) {
		$filter = fn( $targetLocale, $domain ) => $domain === self::con()->getTextDomain() ? $locale : $targetLocale;
		add_filter( 'plugin_locale', $filter, 10, 2 );
		try {
			return $invoke();
		}
		finally {
			remove_filter( 'plugin_locale', $filter, 10 );
		}
	}

	private function resolveMoForPluginDomain( string $moFilePath ) :string {
		return (string)apply_filters( 'load_textdomain_mofile', $moFilePath, self::con()->getTextDomain() );
	}

	private function setLanguageOverride( string $value ) :void {
		$con = self::con();
		if ( $con !== null ) {
			$con->opts->optSet( 'language_override', $value );
		}
	}

	/**
	 * The path WordPress would load for the locale, before Shield's filter chooses its own.
	 */
	private function wordPressMoPath( string $locale ) :string {
		return WP_LANG_DIR.'/plugins/'.self::con()->getTextDomain().'-'.$locale.'.mo';
	}

	private function writeDownloadedTranslation( string $locale ) :string {
		$controller = self::con()->comps->translation_downloads;
		$buildPath = new \ReflectionMethod( $controller, 'buildMoFilePath' );
		$buildPath->setAccessible( true );
		$path = (string)$buildPath->invoke( $controller, $locale );
		if ( $path === '' ) {
			$this->markTestSkipped( 'Translation cache path is not available in this integration environment.' );
		}
		$mo = new \MO();
		$mo->add_entry( new \Translation_Entry( [ 'singular' => 'Original', 'translations' => [ $locale ] ] ) );
		$this->assertTrue( $mo->export_to_file( $path ) );
		return $path;
	}
}
