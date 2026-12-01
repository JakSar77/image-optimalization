<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Lighter_Images_Plugin {

	private const OPTION_ACTIVE = 'lighter_images_active';

	private const OPTION_DB_VERSION = 'lighter_images_db_version';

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
		// The same plugin under its former name. Running together, each would delete the converted files of the other
		// when it deletes an original. Only the rules stay, so that a flush of .htaccess in the meantime keeps them.
		if ( defined( 'IMAGE_OPTIM_VERSION' ) ) {
			Lighter_Images_Server_Config::register();
			add_action( 'admin_notices', [ self::class, 'notice_former_name' ] );
			return;
		}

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
		Lighter_Images_Preflight::capabilities( true );

		if ( ! self::can_convert() ) {
			self::refuse_activation( __( 'The plugin cannot be activated: this server needs GD or Imagick with WebP or AVIF support.', 'lighter-images' ) );
			return;
		}

		self::install();

		// Without its queue the plugin would convert nothing and never say why.
		if ( ! Lighter_Images_Queue::exists() ) {
			self::refuse_activation( __( 'The plugin cannot be activated: the database did not create its table.', 'lighter-images' ) );
			return;
		}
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
		Lighter_Images_Background::unschedule();
		wp_unschedule_hook( Lighter_Images_Temp_File::SWEEP_HOOK );
		Lighter_Images_Server_Config::flush();
	}

	private function register_common(): void {
		Lighter_Images_Server_Config::register();
		Lighter_Images_Variants::register();
		Lighter_Images_Attachment_Guard::register();
		Lighter_Images_Upload_Hook::register();
		Lighter_Images_Background::register();
		Lighter_Images_Temp_File::register();
		Lighter_Images_CLI::register();
	}

	private function register_admin(): void {
		( new Lighter_Images_Admin() )->register();
		Lighter_Images_Ajax_Worker::register();
		Lighter_Images_Media_Library::register();
	}

	/**
	 * The probe and the rules need them, but the REST API switches plugins without having loaded them.
	 */
	private static function load_admin_functions(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
	}

	private static function can_convert(): bool {
		return Lighter_Images_Preflight::can_produce( 'webp' ) || Lighter_Images_Preflight::can_produce( 'avif' );
	}

	private static function refuse_activation( string $message ): void {
		// Silently, because nothing has been set up that the deactivation hook would have to undo.
		deactivate_plugins( LIGHTER_IMAGES_BASENAME, true );

		wp_die(
			esc_html( $message ),
			esc_html__( 'Activation failed', 'lighter-images' ),
			[ 'back_link' => true ]
		);
	}

	public static function notice_former_name(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'Lighter Images does nothing while Image Optimalization is active. It is the same plugin under its former name, and the two together could delete converted images. Deactivate Image Optimalization to let Lighter Images take over.', 'lighter-images' )
		);
	}

	private static function install(): void {
		Lighter_Images_Queue::create_table();
		Lighter_Images_Logger::create_table();
		Lighter_Images_Settings::save_defaults_if_missing();
		update_site_option( self::OPTION_DB_VERSION, LIGHTER_IMAGES_DB_VERSION );
	}

	private static function set_active( bool $active ): void {
		update_site_option( self::OPTION_ACTIVE, $active ? 1 : 0 );
	}

	private static function write_rules(): void {
		// plugins_loaded is over by now, so boot() did not add the filter that supplies the rules.
		Lighter_Images_Server_Config::register();
		Lighter_Images_Server_Config::flush();
	}
}
