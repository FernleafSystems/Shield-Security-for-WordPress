<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Controller\I18n;

use FernleafSystems\Wordpress\Plugin\Shield\Modules\PluginControllerConsumer;

class LoadTextDomain {

	use PluginControllerConsumer;

	private static bool $processing = false;

	/**
	 * Locales to add to the download queue at shutdown.
	 * @var list<string>
	 */
	private array $localesToQueue = [];

	public function run() {
		// Shield's translations are downloaded from ShieldNET and used in place of any from WordPress.org.
		add_filter( 'load_textdomain_mofile', [ $this, 'onLoadTextdomainMofile' ], 100, 2 );
	}

	public function onLoadTextdomainMofile( string $moFile, string $domain ) :string {
		if ( $domain === self::con()->getTextDomain() ) {
			if ( self::$processing ) {
				/**
				 * Something translated one of our strings while we were choosing the file, so WordPress
				 * started a nested load. Load nothing here so the outer load's choice is the one that stands.
				 */
				$moFile = '';
			}
			else {
				self::$processing = true;
				try {
					$moFile = $this->overrideTranslations( $moFile );
				}
				finally {
					self::$processing = false;
				}
			}
		}
		return $moFile;
	}

	/**
	 * Saving the queue stores options, and storing can translate strings (e.g. the rules rebuild). Doing that
	 * while WordPress is loading our translations would start a nested load, so the queue is saved at shutdown.
	 * A locale downloaded later in the same request (e.g. by the download cron) isn't queued again.
	 */
	public function queueLocalesForDownload() :void {
		// A download queued as the plugin is deleted would schedule it again, after its scheduled jobs were removed.
		if ( self::con()->plugin_deleting ) {
			return;
		}
		$transDownloaderCon = self::con()->comps->translation_downloads;
		$locales = $this->localesToQueue;
		$this->localesToQueue = [];
		foreach ( $locales as $locale ) {
			if ( $transDownloaderCon->getLocaleMoFilePath( $locale ) === null ) {
				$transDownloaderCon->enqueueLocaleForDownload( $locale );
			}
		}
	}

	/**
	 * Path of format -
	 * wp-content/languages/plugins/wp-simple-firewall-de_DE.mo
	 */
	private function overrideTranslations( string $moFilePath ) :string {
		// use determine_locale() as it also considers the user's profile preference
		$targetLoc = determine_locale();
		$filteredLocale = apply_filters( 'plugin_locale', $targetLoc, self::con()->getTextDomain() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's plugin_locale filter, applied when choosing Shield's translation file so callbacks that set a plugin's locale still take effect.
		if ( !empty( $filteredLocale ) ) {
			$targetLoc = $filteredLocale;
		}

		$targetLoc = (string)$targetLoc;
		$overrideLang = self::con()->opts->optGet( 'language_override' );
		if ( !empty( $overrideLang ) ) {
			$targetLoc = $overrideLang;
		}

		$finalMoPath = $this->findDynamicMo( $targetLoc );

		if ( $finalMoPath === null && !empty( $overrideLang ) ) {
			// No locale match for the forced language override: use source strings.
			$moFilePath = '';
		}

		return $finalMoPath ?? $moFilePath;
	}

	/**
	 * The downloaded translation for the locale, or else for the first locale ShieldNET has in its language. Only
	 * locales ShieldNET has are looked for on disk, so a site in English, or in a language it hasn't, looks for none.
	 */
	private function findDynamicMo( string $targetLocale ) :?string {
		$transDownloaderCon = self::con()->comps->translation_downloads;
		$candidates = \array_values( \array_unique( \array_filter( [
			$transDownloaderCon->isLocaleAvailable( $targetLocale ) ? $targetLocale : null,
			( new LocaleLanguageMatcher() )->getFirstLocaleForLanguage( \array_keys( $transDownloaderCon->getCachedLocales() ), $targetLocale ),
		] ) ) );

		$foundMoPath = null;
		foreach ( $candidates as $candidate ) {
			$foundMoPath = $transDownloaderCon->getLocaleMoFilePath( $candidate );
			if ( $foundMoPath !== null ) {
				break;
			}
		}

		// Not downloaded yet: queue the exact locale, or else its language's.
		if ( $foundMoPath === null && !empty( $candidates ) && !\in_array( $candidates[ 0 ], $this->localesToQueue, true ) ) {
			$this->localesToQueue[] = $candidates[ 0 ];
			add_action( 'shutdown', [ $this, 'queueLocalesForDownload' ] );
		}

		return $foundMoPath;
	}
}
