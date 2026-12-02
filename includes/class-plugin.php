<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Lighter_Images_Plugin {

	private const OPTION_ACTIVE = 'lighter_images_active';

	private const OPTION_DB_VERSION = 'lighter_images_db_version';

	/** Version whose rules are in .htaccess. */
	private const OPTION_RULES_VERSION = 'lighter_images_rules_version';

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
		// Multisite is not supported. The settings belong to the whole network, but every site has an administrator of
		// its own, who could change them for all sites and, through the folder picker, convert the images of the other
		// sites or delete their originals. Activation refuses it; activated before, or as a must-use plugin, it waits.
		if ( is_multisite() ) {
			add_action( 'admin_notices', [ self::class, 'notice_multisite' ] );
			add_action( 'network_admin_notices', [ self::class, 'notice_multisite' ] );
			return;
		}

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

		// See boot().
		if ( is_multisite() ) {
			self::refuse_activation( __( 'The plugin cannot be activated: it does not support multisite yet.', 'lighter-images' ) );
			return;
		}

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
		add_action( 'admin_init', [ self::class, 'refresh_rules' ] );
	}

	/**
	 * Writes the rules again once a new version is in place.
	 *
	 * An update runs no activation hook, so the rules of the version before would stay in .htaccess until somebody
	 * saved the settings. In admin_init, because every plugin has added its own rewrite rules by then, and the flush
	 * rebuilds those as well.
	 */
	public static function refresh_rules(): void {
		if ( LIGHTER_IMAGES_VERSION === get_site_option( self::OPTION_RULES_VERSION ) ) {
			return;
		}

		self::write_rules();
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

	public static function notice_multisite(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'Lighter Images does not support multisite yet and does nothing on this network. Please deactivate it.', 'lighter-images' )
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
		self::load_admin_functions();

		// On activation, plugins_loaded is over by now, so boot() did not add the filter that supplies the rules.
		Lighter_Images_Server_Config::register();
		Lighter_Images_Server_Config::flush();
		update_site_option( self::OPTION_RULES_VERSION, LIGHTER_IMAGES_VERSION );
	}
}
