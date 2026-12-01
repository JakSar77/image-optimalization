<?php
/*
Plugin Name: Image Optimalization
Plugin URI: https://jakubsarm.eu/
Description: Convert JPG, PNG and GIF images to WebP and AVIF. Image-per-request queue, stable on large files, no cloud, no API keys.
Version: 1.3.3
Author: Jakub Šarm
Author URI: https://jakubsarm.eu/
Text Domain: image-optimalization
Domain Path: /languages
Requires at least: 5.5
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
*/

defined( 'ABSPATH' ) || exit;

define( 'IMAGE_OPTIM_VERSION', '1.3.3' );
define( 'IMAGE_OPTIM_FILE', __FILE__ );
define( 'IMAGE_OPTIM_DIR', plugin_dir_path( __FILE__ ) );
define( 'IMAGE_OPTIM_URL', plugin_dir_url( __FILE__ ) );
define( 'IMAGE_OPTIM_BASENAME', plugin_basename( __FILE__ ) );
define( 'IMAGE_OPTIM_DB_VERSION', '1' );

require_once IMAGE_OPTIM_DIR . 'includes/class-settings.php';
require_once IMAGE_OPTIM_DIR . 'includes/class-logger.php';
require_once IMAGE_OPTIM_DIR . 'includes/class-queue.php';
require_once IMAGE_OPTIM_DIR . 'includes/class-preflight.php';
require_once IMAGE_OPTIM_DIR . 'includes/class-server-config.php';
require_once IMAGE_OPTIM_DIR . 'includes/class-variant-file.php';
require_once IMAGE_OPTIM_DIR . 'includes/class-variants.php';
require_once IMAGE_OPTIM_DIR . 'includes/class-folders.php';
require_once IMAGE_OPTIM_DIR . 'includes/class-conversion.php';
require_once IMAGE_OPTIM_DIR . 'includes/converters/class-converter-result.php';
require_once IMAGE_OPTIM_DIR . 'includes/converters/interface-converter.php';
require_once IMAGE_OPTIM_DIR . 'includes/converters/class-temp-file.php';
require_once IMAGE_OPTIM_DIR . 'includes/converters/class-gd-converter.php';
require_once IMAGE_OPTIM_DIR . 'includes/converters/class-imagick-converter.php';
require_once IMAGE_OPTIM_DIR . 'includes/workers/class-ajax-worker.php';
require_once IMAGE_OPTIM_DIR . 'includes/integrations/class-upload-hook.php';
require_once IMAGE_OPTIM_DIR . 'includes/integrations/class-attachment-guard.php';
require_once IMAGE_OPTIM_DIR . 'includes/integrations/class-media-library.php';
require_once IMAGE_OPTIM_DIR . 'includes/admin/class-admin.php';
require_once IMAGE_OPTIM_DIR . 'includes/cli/class-cli.php';
require_once IMAGE_OPTIM_DIR . 'includes/class-plugin.php';

register_activation_hook( __FILE__, [ 'Image_Optim_Plugin', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'Image_Optim_Plugin', 'deactivate' ] );

add_action( 'plugins_loaded', static function (): void {
	Image_Optim_Plugin::instance()->boot();
} );
