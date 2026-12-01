<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * All AJAX endpoints for converting one image at a time. The JS in the admin
 * polls these endpoints in a loop; each request does preflight + convert + status update
 * for exactly one queue row, then returns progress info.
 */
final class Lighter_Images_Ajax_Worker {

	public const NONCE = 'lighter_images_ajax';

	public static function register(): void {
		add_action( 'wp_ajax_lighter_images_enqueue_media_library', [ __CLASS__, 'enqueue_media_library' ] );
		add_action( 'wp_ajax_lighter_images_list_subdirs', [ __CLASS__, 'list_subdirs' ] );
		add_action( 'wp_ajax_lighter_images_scan_folders', [ __CLASS__, 'scan_folders' ] );
		add_action( 'wp_ajax_lighter_images_process_next', [ __CLASS__, 'process_next' ] );
		add_action( 'wp_ajax_lighter_images_pause', [ __CLASS__, 'pause' ] );
		add_action( 'wp_ajax_lighter_images_queue_stats', [ __CLASS__, 'queue_stats' ] );
		add_action( 'wp_ajax_lighter_images_retry_failed', [ __CLASS__, 'retry_failed' ] );
		add_action( 'wp_ajax_lighter_images_clear_done', [ __CLASS__, 'clear_done' ] );
		add_action( 'wp_ajax_lighter_images_reset_all', [ __CLASS__, 'reset_all' ] );
	}

	/**
	 * Sub-folders of one folder for the folder picker.
	 */
	public static function list_subdirs(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );

		$folder = isset( $_POST['folder'] ) ? sanitize_text_field( wp_unslash( $_POST['folder'] ) ) : '#';

		// The tree offers only folders whose names sanitizing leaves alone, see Lighter_Images_Folders::survives_round_trip().
		// A value that sanitizing changed did not come from it, and would point to another folder: "%2e%2e" to the root.
		if ( isset( $_POST['folder'] ) && wp_slash( $folder ) !== $_POST['folder'] ) {
			wp_send_json( [] );
		}

		wp_send_json( Lighter_Images_Folders::tree_response( $folder ) );
	}

	/**
	 * Recursively scan selected folders, enqueue every matching image × every enabled format.
	 * Request param 'folders' is an array of relative paths.
	 */
	public static function scan_folders(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );

		$only_missing = ! empty( $_POST['only_missing'] );
		$requested    = isset( $_POST['formats'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['formats'] ) ) : (array) Lighter_Images_Settings::get( 'formats' );
		$formats      = Lighter_Images_Settings::producible( $requested );
		$allowed_ext  = (array) Lighter_Images_Settings::get( 'extensions' );

		if ( ! $formats ) {
			wp_send_json_error( [ 'message' => __( 'No target formats selected.', 'lighter-images' ) ] );
		}

		$folders = isset( $_POST['folders'] ) ? map_deep( wp_unslash( $_POST['folders'] ), 'sanitize_text_field' ) : [];

		// As in list_subdirs(): what sanitizing changed did not come from the tree. Lighter_Images_Folders::resolve()
		// then decides whether a folder is acceptable.
		if ( isset( $_POST['folders'] ) && wp_slash( $folders ) !== $_POST['folders'] ) {
			wp_send_json_error( [ 'message' => __( 'Invalid folder.', 'lighter-images' ) ] );
		}

		$added   = 0;
		$scanned = 0;

		foreach ( array_filter( (array) $folders, 'is_string' ) as $relative ) {
			$dir = Lighter_Images_Folders::resolve( $relative );
			if ( $dir === null ) {
				continue;
			}
			$added += self::scan_dir_recursive( $dir, $formats, $allowed_ext, $only_missing, $scanned );
		}

		wp_send_json_success( [
			'added'   => $added,
			'scanned' => $scanned,
			'stats'   => Lighter_Images_Queue::stats(),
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
				Lighter_Images_Queue::enqueue( $path, $format );
				$added++;
			}
		}
		return $added;
	}


	/**
	 * Only for administrators. Each handler checks the nonce itself, before it reads the request.
	 */
	private static function require_admin(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'lighter-images' ) ], 403 );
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
		$requested    = isset( $_POST['formats'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['formats'] ) ) : (array) Lighter_Images_Settings::get( 'formats' );
		$formats      = Lighter_Images_Settings::producible( $requested );
		$allowed_ext  = (array) Lighter_Images_Settings::get( 'extensions' );

		if ( ! $formats ) {
			wp_send_json_error( [ 'message' => __( 'No target formats selected.', 'lighter-images' ) ] );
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
					Lighter_Images_Queue::enqueue( $path, $format, (int) $attachment_id );
					$added++;
				}
			}
		}

		wp_send_json_success( [
			'added' => $added,
			'stats' => Lighter_Images_Queue::stats(),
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
			Lighter_Images_Background::start();
		} elseif ( Lighter_Images_Background::is_paused() ) {
			wp_send_json_success( [
				'idle'   => true,
				'paused' => true,
				'stats'  => Lighter_Images_Queue::stats(),
			] );
		}

		Lighter_Images_Background::browser_at_work();

		$row = Lighter_Images_Queue::claim_next();
		if ( ! $row ) {
			Lighter_Images_Background::browser_done();
			wp_send_json_success( [
				'idle'  => true,
				'stats' => Lighter_Images_Queue::stats(),
			] );
		}

		Lighter_Images_Background::browser_converts( (int) $row['id'] );

		$path = (string) $row['source_path'];

		$outcome = Lighter_Images_Conversion::process( $row );

		if ( 'done' === $outcome ) {
			self::delete_original_if_wanted( $path );
		}

		wp_send_json_success( [
			'idle'    => false,
			'row_id'  => (int) $row['id'],
			'path'    => $path,
			'format'  => (string) $row['target_format'],
			'outcome' => $outcome,
			'reason'  => 'done' === $outcome ? '' : Lighter_Images_Queue::last_error( (int) $row['id'] ),
			'stats'   => Lighter_Images_Queue::stats(),
			'savings' => Lighter_Images_Queue::total_savings(),
		] );
	}

	private static function delete_original_if_wanted( string $path ): void {
		if ( ! Lighter_Images_Settings::get( 'delete_originals' ) ) {
			return;
		}

		$formats = Lighter_Images_Settings::formats();

		// Only once the image can be served in every format the server writes without it. A file that is already there
		// does not count as long as its own conversion is not done: the image may have been replaced since. Nor may a
		// copy in a format the rules still serve, but the server can no longer write, show what the image used to be.
		if ( Lighter_Images_Variants::all_present( $path, $formats )
			&& Lighter_Images_Queue::is_finished( $path, $formats )
			&& ! Lighter_Images_Variants::any_unusable( $path, (array) Lighter_Images_Settings::get( 'formats' ) ) ) {
			Lighter_Images_Variants::delete_original( $path );
		}
	}

	/**
	 * Stops the bulk run everywhere: in the other tabs and in the background.
	 */
	public static function pause(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );
		Lighter_Images_Background::pause();
		wp_send_json_success( [ 'stats' => Lighter_Images_Queue::stats() ] );
	}

	public static function queue_stats(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );
		$stats = Lighter_Images_Queue::stats();
		wp_send_json_success( [
			'stats'      => $stats,
			'savings'    => Lighter_Images_Queue::total_savings(),
			'background' => Lighter_Images_Background::is_running( $stats ),
		] );
	}

	public static function retry_failed(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );
		$n = Lighter_Images_Queue::retry_failed();
		Lighter_Images_Background::wake_for_urgent();
		wp_send_json_success( [ 'retried' => $n, 'stats' => Lighter_Images_Queue::stats() ] );
	}

	public static function clear_done(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );
		$n = Lighter_Images_Queue::clear_done();
		wp_send_json_success( [ 'cleared' => $n, 'stats' => Lighter_Images_Queue::stats() ] );
	}

	public static function reset_all(): void {
		self::require_admin();
		check_ajax_referer( self::NONCE );
		Lighter_Images_Queue::reset_all();
		Lighter_Images_Background::reset();
		wp_send_json_success( [ 'stats' => Lighter_Images_Queue::stats() ] );
	}
}
