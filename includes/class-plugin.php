<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Image_Optim_Plugin {

	private const OPTION_ACTIVE = 'image_optim_active';

	private const OPTION_DB_VERSION = 'image_optim_db_version';

	private static ?self $instance = null;

	private function __construct() {}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Runs on plugins_loaded.
	 */
	public function boot(): void {
		self::load_text_domain();
		$this->register_common();

		if ( is_admin() ) {
			$this->register_admin();
		}
	}

	/**
	 * Activation hook.
	 */
	public static function activate(): void {
		self::load_admin_functions();

		// The cached probe can be older than the last change of the PHP extensions.
		Image_Optim_Preflight::capabilities( true );

		if ( ! self::can_convert() ) {
			self::refuse_activation();
			return;
		}

		self::install();
		self::set_active( true );
		self::write_rules();
	}

	/**
	 * Deactivation hook.
	 */
	public static function deactivate(): void {
		self::load_admin_functions();

		// The flag goes first: with it off, the rules written below come out empty.
		self::set_active( false );
		self::remove_scheduled_events();
		Image_Optim_Server_Config::flush();
	}

	private static function load_text_domain(): void {
		load_plugin_textdomain( 'image-optimalization', false, dirname( IMAGE_OPTIM_BASENAME ) . '/languages' );
	}

	private function register_common(): void {
		Image_Optim_Server_Config::register();
		Image_Optim_Variants::register();
		Image_Optim_Attachment_Guard::register();
		Image_Optim_Upload_Hook::register();
		Image_Optim_CLI::register();
	}

	private function register_admin(): void {
		( new Image_Optim_Admin() )->register();
		Image_Optim_Ajax_Worker::register();
		Image_Optim_Media_Library::register();
	}

	/**
	 * The probe and the rules need them, but the REST API switches plugins without having loaded them.
	 */
	private static function load_admin_functions(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
	}

	private static function can_convert(): bool {
		return Image_Optim_Preflight::can_produce( 'webp' ) || Image_Optim_Preflight::can_produce( 'avif' );
	}

	private static function refuse_activation(): void {
		// Silently, because nothing has been set up that the deactivation hook would have to undo.
		deactivate_plugins( IMAGE_OPTIM_BASENAME, true );

		// boot() has not run in this request, so the message would stay untranslated.
		self::load_text_domain();

		wp_die(
			esc_html__( 'The plugin cannot be activated: this server needs GD or Imagick with WebP or AVIF support.', 'image-optimalization' ),
			esc_html__( 'Activation failed', 'image-optimalization' ),
			[ 'back_link' => true ]
		);
	}

	private static function install(): void {
		Image_Optim_Queue::create_table();
		Image_Optim_Logger::create_table();
		Image_Optim_Settings::save_defaults_if_missing();
		update_site_option( self::OPTION_DB_VERSION, IMAGE_OPTIM_DB_VERSION );
	}

	private static function set_active( bool $active ): void {
		update_site_option( self::OPTION_ACTIVE, $active ? 1 : 0 );
	}

	private static function write_rules(): void {
		// plugins_loaded is over by now, so boot() did not add the filter that supplies the rules.
		Image_Optim_Server_Config::register();
		Image_Optim_Server_Config::flush();
	}

	private static function remove_scheduled_events(): void {
		// wp_clear_scheduled_hook() would miss the events that were scheduled with arguments.
		wp_unschedule_hook( Image_Optim_Upload_Hook::CRON_HOOK );
	}
}
