<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Loads the translations that ship with the plugin, from languages/.
 *
 * A language pack from translate.wordpress.org (wp-content/languages/plugins/) comes first: load_plugin_textdomain()
 * looks there before it looks in the plugin folder. The bundled files matter for a language that has no pack.
 * WordPress 6.8 and later finds the files by itself, through the Domain Path header; older versions need the call below.
 */
final class Jaksar_Converter_I18n {

	public static function register(): void {
		// The request that activates the plugin runs after init, and its error messages are translated too.
		if ( did_action( 'init' ) ) {
			self::load();
			return;
		}

		add_action( 'init', [ self::class, 'load' ] );
	}

	public static function load(): void {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- WordPress before 6.8 does not load the bundled translations by itself.
		load_plugin_textdomain( 'jaksar-webp-avif-converter', false, dirname( JAKSAR_CONVERTER_BASENAME ) . '/languages' );
	}
}
