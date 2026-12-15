<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Jaksar_Converter_Plugin {

	private const OPTION_ACTIVE = 'jaksar_converter_active';

	private const OPTION_DB_VERSION = 'jaksar_converter_db_version';

	/** Version whose rules are in .htaccess. */
	private const OPTION_RULES_VERSION = 'jaksar_converter_rules_version';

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

		// The same plugin under one of its former names: Image Optimalization (IMAGE_OPTIM_VERSION) or Lighter Images 2.x
		// (LIGHTER_IMAGES_VERSION; the constant belongs to that old plugin, which is why it has not been renamed).
		// Running together, each would delete the converted files of the other when it deletes an original. Only the
		// rules stay, so that a flush of .htaccess in the meantime keeps them.
		if ( defined( 'IMAGE_OPTIM_VERSION' ) || defined( 'LIGHTER_IMAGES_VERSION' ) ) {
			Jaksar_Converter_Server_Config::register();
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
			self::refuse_activation( __( 'The plugin cannot be activated: it does not support multisite yet.', 'jaksar-webp-avif-converter' ) );
			return;
		}

		// The cached probe can be older than the last change of the PHP extensions.
		Jaksar_Converter_Preflight::capabilities( true );

		if ( ! self::can_convert() ) {
			self::refuse_activation( __( 'The plugin cannot be activated: this server needs GD or Imagick with WebP or AVIF support.', 'jaksar-webp-avif-converter' ) );
			return;
		}

		self::install();

		// Without its queue the plugin would convert nothing and never say why.
		if ( ! Jaksar_Converter_Queue::exists() ) {
			self::refuse_activation( __( 'The plugin cannot be activated: the database did not create its table.', 'jaksar-webp-avif-converter' ) );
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
		Jaksar_Converter_Background::unschedule();
		wp_unschedule_hook( Jaksar_Converter_Temp_File::SWEEP_HOOK );
		Jaksar_Converter_Server_Config::flush();

		// The rules are gone (or, under WP-CLI, may still be there): whichever way the plugin is activated next, it has to
		// write them again.
		delete_site_option( self::OPTION_RULES_VERSION );
	}

	private function register_common(): void {
		Jaksar_Converter_Server_Config::register();
		Jaksar_Converter_Serving_Check::register();
		Jaksar_Converter_Variants::register();
		Jaksar_Converter_Attachment_Guard::register();
		Jaksar_Converter_Upload_Hook::register();
		Jaksar_Converter_Background::register();
		Jaksar_Converter_Temp_File::register();
		Jaksar_Converter_CLI::register();
	}

	private function register_admin(): void {
		( new Jaksar_Converter_Admin() )->register();
		Jaksar_Converter_Ajax_Worker::register();
		Jaksar_Converter_Media_Library::register();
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
		if ( JAKSAR_CONVERTER_VERSION === get_site_option( self::OPTION_RULES_VERSION ) ) {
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
		return Jaksar_Converter_Preflight::can_produce( 'webp' ) || Jaksar_Converter_Preflight::can_produce( 'avif' );
	}

	private static function refuse_activation( string $message ): void {
		// Silently, because nothing has been set up that the deactivation hook would have to undo.
		deactivate_plugins( JAKSAR_CONVERTER_BASENAME, true );

		wp_die(
			esc_html( $message ),
			esc_html__( 'Activation failed', 'jaksar-webp-avif-converter' ),
			[ 'back_link' => true ]
		);
	}

	public static function notice_former_name(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'JakSar WebP & AVIF Converter does nothing while Image Optimalization or Lighter Images is active. Both are earlier names of this plugin, and an earlier version together with this one could delete converted images. Deactivate the earlier version to let JakSar WebP & AVIF Converter take over.', 'jaksar-webp-avif-converter' )
		);
	}

	public static function notice_multisite(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'JakSar WebP & AVIF Converter does not support multisite yet and does nothing on this network. Please deactivate it.', 'jaksar-webp-avif-converter' )
		);
	}

	private static function install(): void {
		Jaksar_Converter_Queue::create_table();
		Jaksar_Converter_Logger::create_table();
		Jaksar_Converter_Settings::save_defaults_if_missing();
		update_site_option( self::OPTION_DB_VERSION, JAKSAR_CONVERTER_DB_VERSION );
	}

	private static function set_active( bool $active ): void {
		update_site_option( self::OPTION_ACTIVE, $active ? 1 : 0 );
	}

	private static function write_rules(): void {
		self::load_admin_functions();

		// On activation, plugins_loaded is over by now, so boot() did not add the filter that supplies the rules.
		Jaksar_Converter_Server_Config::register();
		Jaksar_Converter_Server_Config::flush();

		// Under WP-CLI core cannot write .htaccess (got_mod_rewrite() is false), so the rules may not be in the file. The
		// version is forgotten instead of recorded, and refresh_rules() writes the rules in the next request of the admin
		// - also when an earlier activation left the current version behind.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			delete_site_option( self::OPTION_RULES_VERSION );
			return;
		}

		update_site_option( self::OPTION_RULES_VERSION, JAKSAR_CONVERTER_VERSION );
	}
}
