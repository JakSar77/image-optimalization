<?php
/*
Plugin Name: JakSar WebP & AVIF Converter
Plugin URI: https://github.com/JakSar77/webp-avif-converter
Description: Convert JPG, PNG and GIF images to WebP and AVIF. Image-per-request queue, stable on large files, no cloud, no API keys.
Version: 2.1.2
Author: Jakub Šarm
Author URI: https://jakubsarm.eu/
Text Domain: jaksar-webp-avif-converter
Domain Path: /languages
Requires at least: 5.5
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
*/

defined( 'ABSPATH' ) || exit;

define( 'JAKSAR_CONVERTER_VERSION', '2.1.2' );
define( 'JAKSAR_CONVERTER_FILE', __FILE__ );
define( 'JAKSAR_CONVERTER_DIR', plugin_dir_path( __FILE__ ) );
define( 'JAKSAR_CONVERTER_URL', plugin_dir_url( __FILE__ ) );
define( 'JAKSAR_CONVERTER_BASENAME', plugin_basename( __FILE__ ) );
define( 'JAKSAR_CONVERTER_DB_VERSION', '1' );

require_once JAKSAR_CONVERTER_DIR . 'includes/class-i18n.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-settings.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-logger.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-queue.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-animation.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-color-profile.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-preflight.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-server-config.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-variant-file.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-variants.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-folders.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-serving-check.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-conversion.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/converters/class-converter-result.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/converters/interface-converter.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/converters/class-temp-file.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/converters/class-gd-converter.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/converters/class-imagick-converter.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/workers/class-background.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/workers/class-ajax-worker.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/integrations/class-upload-hook.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/integrations/class-attachment-guard.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/integrations/class-media-library.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/admin/class-admin.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/cli/class-cli.php';
require_once JAKSAR_CONVERTER_DIR . 'includes/class-plugin.php';

register_activation_hook( __FILE__, [ 'Jaksar_Converter_Plugin', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'Jaksar_Converter_Plugin', 'deactivate' ] );

// The translations that ship with the plugin, in languages/.
Jaksar_Converter_I18n::register();

add_action( 'plugins_loaded', static function (): void {
	Jaksar_Converter_Plugin::instance()->boot();
} );
