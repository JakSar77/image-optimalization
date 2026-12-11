<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * All AJAX endpoints for converting one image at a time. The JS in the admin
 * polls these endpoints in a loop; each request does preflight + convert + status update
 * for exactly one queue row, then returns progress info.
 */
final class Jaksar_Converter_Ajax_Worker {

	public const NONCE = 'jaksar_converter_ajax';

	public static function register(): void {
		add_action( 'wp_ajax_jaksar_converter_enqueue_media_library', [ __CLASS__, 'enqueue_media_library' ] );
		add_action( 'wp_ajax_jaksar_converter_list_subdirs', [ __CLASS__, 'list_subdirs' ] );
		add_action( 'wp_ajax_jaksar_converter_scan_folders', [ __CLASS__, 'scan_folders' ] );
		add_action( 'wp_ajax_jaksar_converter_process_next', [ __CLASS__, 'process_next' ] );
		add_action( 'wp_ajax_jaksar_converter_pause', [ __CLASS__, 'pause' ] );
		add_action( 'wp_ajax_jaksar_converter_queue_stats', [ __CLASS__, 'queue_stats' ] );
		add_action( 'wp_ajax_jaksar_converter_retry_failed', [ __CLASS__, 'retry_failed' ] );
		add_action( 'wp_ajax_jaksar_converter_clear_done', [ __CLASS__, 'clear_done' ] );
		add_action( 'wp_ajax_jaksar_converter_reset_all', [ __CLASS__, 'reset_all' ] );
	}

	/**
	 * Sub-folders of one folder for the folder picker.
	 */
	public static function list_subdirs(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );

		$folder = isset( $_POST['folder'] ) ? sanitize_text_field( wp_unslash( $_POST['folder'] ) ) : '#';

		// The tree offers only folders whose names sanitizing leaves alone, see Jaksar_Converter_Folders::survives_round_trip().
		// A value that sanitizing changed did not come from it, and would point to another folder: "%2e%2e" to the root.
		if ( isset( $_POST['folder'] ) && wp_slash( $folder ) !== $_POST['folder'] ) {
			wp_send_json( [] );
		}

		wp_send_json( Jaksar_Converter_Folders::tree_response( $folder ) );
	}

	/**
	 * Recursively scan selected folders, enqueue every matching image × every enabled format.
	 * Request param 'folders' is an array of paths relative to the uploads folder; any other folder resolves to nothing.
	 */
	public static function scan_folders(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );

		$only_missing = ! empty( $_POST['only_missing'] );
		$requested    = isset( $_POST['formats'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['formats'] ) ) : (array) Jaksar_Converter_Settings::get( 'formats' );
		$formats      = Jaksar_Converter_Settings::producible( $requested );
		$allowed_ext  = (array) Jaksar_Converter_Settings::get( 'extensions' );

		if ( ! $formats ) {
			wp_send_json_error( [ 'message' => __( 'No target formats selected.', 'jaksar-webp-avif-converter' ) ] );
		}

		$folders = isset( $_POST['folders'] ) ? map_deep( wp_unslash( $_POST['folders'] ), 'sanitize_text_field' ) : [];

		// As in list_subdirs(): what sanitizing changed did not come from the tree. Jaksar_Converter_Folders::resolve()
		// then decides whether a folder is acceptable.
		if ( isset( $_POST['folders'] ) && wp_slash( $folders ) !== $_POST['folders'] ) {
			wp_send_json_error( [ 'message' => __( 'Invalid folder.', 'jaksar-webp-avif-converter' ) ] );
		}

		$added   = 0;
		$scanned = 0;

		foreach ( array_filter( (array) $folders, 'is_string' ) as $relative ) {
			$dir = Jaksar_Converter_Folders::resolve( $relative );
			if ( $dir === null ) {
				continue;
			}
			$added += self::scan_dir_recursive( $dir, $formats, $allowed_ext, $only_missing, $scanned );
		}

		wp_send_json_success( [
			'added'   => $added,
			'scanned' => $scanned,
			'stats'   => Jaksar_Converter_Queue::stats(),
		] );
	}

	/**
	 * @param string[] $formats
	 * @param string[] $allowed_ext
	 */
	private static function scan_dir_recursive( string $dir, array $formats, array $allowed_ext, bool $only_missing, int &$scanned ): int {
		$added = 0;
		try {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS ),
				\RecursiveIteratorIterator::LEAVES_ONLY,
				// One unreadable sub-folder must not end the whole scan.
				\RecursiveIteratorIterator::CATCH_GET_CHILD
			);
		} catch ( \Throwable $e ) {
			return 0;
		}

		foreach ( $it as $file ) {
			/** @var \SplFileInfo $file */
			if ( ! $file->isFile() ) {
				continue;
			}
			$scanned++;
			$ext = strtolower( $file->getExtension() );
			if ( ! in_array( $ext, $allowed_ext, true ) ) {
				continue;
			}
			// Skip our own outputs: something.jpg.webp has extension "webp" already filtered above.
			$path = str_replace( '\\', '/', $file->getPathname() );
			foreach ( $formats as $format ) {
				if ( $only_missing && file_exists( $path . '.' . $format ) ) {
					continue;
				}
				// 0: a link that leads out of the uploads folder, which the queue does not take.
				if ( Jaksar_Converter_Queue::enqueue( $path, $format ) > 0 ) {
					$added++;
				}
			}
		}
		return $added;
	}


	/**
	 * Only for administrators. Each handler checks the nonce itself, before it reads the request.
	 */
	private static function require_admin(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'jaksar-webp-avif-converter' ) ], 403 );
		}
	}

	/**
	 * Scan the Media Library and enqueue every attachment (+ all image sizes) that is a
	 * jpg/png/gif/jpeg and doesn't already have a .webp/.avif sibling.
	 */
	public static function enqueue_media_library(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );

		$only_missing = ! empty( $_POST['only_missing'] );
		$requested    = isset( $_POST['formats'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['formats'] ) ) : (array) Jaksar_Converter_Settings::get( 'formats' );
		$formats      = Jaksar_Converter_Settings::producible( $requested );
		$allowed_ext  = (array) Jaksar_Converter_Settings::get( 'extensions' );

		if ( ! $formats ) {
			wp_send_json_error( [ 'message' => __( 'No target formats selected.', 'jaksar-webp-avif-converter' ) ] );
		}

		$query = new WP_Query( [
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => [ 'image/jpeg', 'image/png', 'image/gif' ],
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		] );

		$upload  = wp_upload_dir();
		$basedir = trailingslashit( $upload['basedir'] );
		$added   = 0;

		foreach ( $query->posts as $attachment_id ) {
			$file = get_attached_file( (int) $attachment_id );
			if ( ! $file || ! is_file( $file ) ) {
				continue;
			}

			$paths = [ $file ];
			$meta  = wp_get_attachment_metadata( (int) $attachment_id );
			if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && ! empty( $meta['file'] ) ) {
				$size_dir = $basedir . trailingslashit( dirname( $meta['file'] ) );
				foreach ( $meta['sizes'] as $size ) {
					if ( empty( $size['file'] ) ) {
						continue;
					}
					$paths[] = $size_dir . $size['file'];
				}
			}
			$paths = array_unique( $paths );

			foreach ( $paths as $path ) {
				$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
				if ( ! in_array( $ext, $allowed_ext, true ) ) {
					continue;
				}
				foreach ( $formats as $format ) {
					if ( $only_missing && file_exists( $path . '.' . $format ) ) {
						continue;
					}
					// 0: the file lies outside the uploads folder, and the queue does not take it.
					if ( Jaksar_Converter_Queue::enqueue( $path, $format, (int) $attachment_id ) > 0 ) {
						$added++;
					}
				}
			}
		}

		wp_send_json_success( [
			'added' => $added,
			'stats' => Jaksar_Converter_Queue::stats(),
		] );
	}

	/**
	 * Claim + process a single queue row. This is the hot path the JS polls.
	 *
	 * The first request after pressing Start carries 'start' and ends a pause. All others respect it, because Pause may
	 * have been pressed in another tab.
	 */
	public static function process_next(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );

		if ( ! empty( $_POST['start'] ) ) {
			Jaksar_Converter_Background::start();
		} elseif ( Jaksar_Converter_Background::is_paused() ) {
			wp_send_json_success( [
				'idle'   => true,
				'paused' => true,
				'stats'  => Jaksar_Converter_Queue::stats(),
			] );
		}

		Jaksar_Converter_Background::browser_at_work();

		$row = Jaksar_Converter_Queue::claim_next();
		if ( ! $row ) {
			Jaksar_Converter_Background::browser_done();
			wp_send_json_success( [
				'idle'  => true,
				'stats' => Jaksar_Converter_Queue::stats(),
			] );
		}

		Jaksar_Converter_Background::browser_converts( (int) $row['id'] );

		$path = (string) $row['source_path'];

		$outcome = Jaksar_Converter_Conversion::process( $row );

		wp_send_json_success( [
			'idle'    => false,
			'row_id'  => (int) $row['id'],
			'path'    => $path,
			'format'  => (string) $row['target_format'],
			'outcome' => $outcome,
			'reason'  => 'done' === $outcome ? '' : Jaksar_Converter_Queue::last_error( (int) $row['id'] ),
			'stats'   => Jaksar_Converter_Queue::stats(),
			'savings' => Jaksar_Converter_Queue::total_savings(),
		] );
	}

	/**
	 * Stops the bulk run everywhere: in the other tabs and in the background.
	 */
	public static function pause(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );
		Jaksar_Converter_Background::pause();
		wp_send_json_success( [ 'stats' => Jaksar_Converter_Queue::stats() ] );
	}

	public static function queue_stats(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );
		$stats = Jaksar_Converter_Queue::stats();
		wp_send_json_success( [
			'stats'      => $stats,
			'savings'    => Jaksar_Converter_Queue::total_savings(),
			'background' => Jaksar_Converter_Background::is_running( $stats ),
		] );
	}

	public static function retry_failed(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );
		$n = Jaksar_Converter_Queue::retry_failed();
		Jaksar_Converter_Background::wake_for_urgent();
		wp_send_json_success( [ 'retried' => $n, 'stats' => Jaksar_Converter_Queue::stats() ] );
	}

	public static function clear_done(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );
		$n = Jaksar_Converter_Queue::clear_done();
		wp_send_json_success( [ 'cleared' => $n, 'stats' => Jaksar_Converter_Queue::stats() ] );
	}

	public static function reset_all(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );
		Jaksar_Converter_Queue::reset_all();
		Jaksar_Converter_Background::reset();
		wp_send_json_success( [ 'stats' => Jaksar_Converter_Queue::stats() ] );
	}
}
