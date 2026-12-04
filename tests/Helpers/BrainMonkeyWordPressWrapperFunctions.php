<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Tests\Helpers;

use Brain\Monkey\Functions;

/**
 * Stubs for WordPress functions, for unit tests that run code using them without WordPress loaded: its wrappers
 * around PHP functions, and its translation and escaping. The wrappers match WordPress for ordinary absolute URLs
 * and paths, and wp_strip_all_tags() matches it fully. They skip wp_parse_url()'s handling of relative and
 * scheme-less URLs, and wp_delete_file()'s filter and return value.
 */
trait BrainMonkeyWordPressWrapperFunctions {

	protected function registerWordPressWrapperFunctions() :void {
		Functions\when( 'wp_parse_url' )->alias(
			static fn( string $url, int $component = -1 ) => \parse_url( $url, $component )
		);
		Functions\when( 'wp_strip_all_tags' )->alias(
			static fn( string $text ) :string => \trim( \strip_tags(
				(string)\preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text )
			) )
		);
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ) :void {
				@\unlink( $file );
			}
		);
	}

	/**
	 * WordPress's translation and escaping functions, as Brain Monkey stubs them: text comes back untranslated, and
	 * escaped as htmlspecialchars() escapes it. wp_kses() and wp_kses_post() return what they're given, as though
	 * every tag in it were allowed.
	 */
	protected function registerWordPressEscapingAndTranslationFunctions() :void {
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
	}
}
