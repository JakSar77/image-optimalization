<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * All AJAX endpoints for converting one image at a time. The JS in the admin
 * polls these endpoints in a loop; each request does preflight + convert + status update
 * for exactly one queue row, then returns progress info.
 */
final class Image_Optim_Ajax_Worker {

	public const NONCE = 'image_optim_ajax';

	public static function register(): void {
		add_action( 'wp_ajax_image_optim_enqueue_media_library', [ __CLASS__, 'enqueue_media_library' ] );
		add_action( 'wp_ajax_image_optim_list_subdirs', [ __CLASS__, 'list_subdirs' ] );
		add_action( 'wp_ajax_image_optim_scan_folders', [ __CLASS__, 'scan_folders' ] );
		add_action( 'wp_ajax_image_optim_process_next', [ __CLASS__, 'process_next' ] );
		add_action( 'wp_ajax_image_optim_queue_stats', [ __CLASS__, 'queue_stats' ] );
		add_action( 'wp_ajax_image_optim_retry_failed', [ __CLASS__, 'retry_failed' ] );
		add_action( 'wp_ajax_image_optim_clear_done', [ __CLASS__, 'clear_done' ] );
		add_action( 'wp_ajax_image_optim_reset_all', [ __CLASS__, 'reset_all' ] );
	}

	/**
	 * Sub-folders of one folder for the folder picker.
	 */
	public static function list_subdirs(): void {
		self::auth();

		wp_send_json( Image_Optim_Folders::tree_response() );
	}

	/**
	 * Recursively scan selected folders, enqueue every matching image × every enabled format.
	 * Request param 'folders' is an array of relative paths.
	 */
	public static function scan_folders(): void {
		self::auth();

		$only_missing = ! empty( $_POST['only_missing'] );
		$formats      = array_values( array_intersect(
			[ 'webp', 'avif' ],
			(array) ( $_POST['formats'] ?? Image_Optim_Settings::get( 'formats' ) )
		) );
		$allowed_ext  = (array) Image_Optim_Settings::get( 'extensions' );

		if ( ! $formats ) {
			wp_send_json_error( [ 'message' => __( 'No target formats selected.', 'image-optimalization' ) ] );
		}

		$folders = (array) wp_unslash( $_POST['folders'] ?? [] );
		$added   = 0;
		$scanned = 0;

		foreach ( array_filter( $folders, 'is_string' ) as $relative ) {
			$dir = Image_Optim_Folders::resolve( $relative );
			if ( $dir === null ) {
				continue;
			}
			$added += self::scan_dir_recursive( $dir, $formats, $allowed_ext, $only_missing, $scanned );
		}

		wp_send_json_success( [
			'added'   => $added,
			'scanned' => $scanned,
			'stats'   => Image_Optim_Queue::stats(),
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
				Image_Optim_Queue::enqueue( $path, $format, null, 10 );
				$added++;
			}
		}
		return $added;
	}


	private static function auth(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'image-optimalization' ) ], 403 );
		}
		check_ajax_referer( self::NONCE );
	}

	/**
	 * Scan the Media Library and enqueue every attachment (+ all image sizes) that is a
	 * jpg/png/gif/jpeg and doesn't already have a .webp/.avif sibling.
	 */
	public static function enqueue_media_library(): void {
		self::auth();

		$only_missing = ! empty( $_POST['only_missing'] );
		$formats      = array_values( array_intersect(
			[ 'webp', 'avif' ],
			(array) ( $_POST['formats'] ?? Image_Optim_Settings::get( 'formats' ) )
		) );
		$allowed_ext  = (array) Image_Optim_Settings::get( 'extensions' );

		if ( ! $formats ) {
			wp_send_json_error( [ 'message' => __( 'No target formats selected.', 'image-optimalization' ) ] );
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
					Image_Optim_Queue::enqueue( $path, $format, (int) $attachment_id, 10 );
					$added++;
				}
			}
		}

		wp_send_json_success( [
			'added' => $added,
			'stats' => Image_Optim_Queue::stats(),
		] );
	}

	/**
	 * Claim + process a single queue row. This is the hot path the JS polls.
	 */
	public static function process_next(): void {
		self::auth();

		$row = Image_Optim_Queue::claim_next();
		if ( ! $row ) {
			wp_send_json_success( [
				'idle'  => true,
				'stats' => Image_Optim_Queue::stats(),
			] );
		}

		$id     = (int) $row['id'];
		$path   = (string) $row['source_path'];
		$format = (string) $row['target_format'];

		try {
			self::process_row( $id, $path, $format );
		} catch ( \Throwable $e ) {
			// Defensive: any unexpected exception during processing must not kill the whole bulk run.
			Image_Optim_Queue::mark_failed( $id, 'uncaught: ' . $e->getMessage(), (int) $row['attempts'] );
			Image_Optim_Logger::error( 'uncaught: ' . $e->getMessage(), $path, $format );
		}

		wp_send_json_success( [
			'idle'    => false,
			'row_id'  => $id,
			'path'    => $path,
			'format'  => $format,
			'stats'   => Image_Optim_Queue::stats(),
			'savings' => Image_Optim_Queue::total_savings(),
		] );
	}

	private static function process_row( int $id, string $path, string $format ): void {
		$check = Image_Optim_Preflight::check_image( $path );
		if ( ! $check['ok'] ) {
			Image_Optim_Queue::mark_skipped( $id, $check['reason'] );
			Image_Optim_Logger::info( 'skip: ' . $check['reason'], $path, $format );
			return;
		}

		Image_Optim_Conversion::extend_limits();

		$converter = self::pick_converter( $format );
		if ( ! $converter ) {
			Image_Optim_Queue::mark_failed( $id, "no converter supports {$format}", (int) ( Image_Optim_Queue::MAX_ATTEMPTS ) );
			Image_Optim_Logger::error( "no converter supports {$format}", $path, $format );
			return;
		}

		$quality = $format === 'webp'
			? (int) Image_Optim_Settings::get( 'webp_quality' )
			: (int) Image_Optim_Settings::get( 'avif_quality' );
		$quality = (int) apply_filters( 'image_optim_quality', $quality, $format, $path );

		do_action( 'image_optim_before_convert', $path, $format );

		$result = $converter->convert( $path, $format, $quality );

		do_action( 'image_optim_after_convert', $result, $path, $format );

		if ( ! $result->success ) {
			if ( $result->skipped_reason !== null ) {
				Image_Optim_Queue::mark_skipped( $id, $result->skipped_reason );
				return;
			}
			$attempts = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare(
				'SELECT attempts FROM ' . Image_Optim_Queue::table() . ' WHERE id = %d', $id
			) );
			Image_Optim_Queue::mark_failed( $id, (string) $result->error, $attempts );
			Image_Optim_Logger::error( (string) $result->error, $path, $format );
			return;
		}

		$rejected = Image_Optim_Conversion::reject_if_not_smaller( $result );
		if ( $rejected !== null ) {
			Image_Optim_Queue::mark_skipped( $id, $rejected );
			return;
		}

		Image_Optim_Queue::mark_done( $id, $result->size_before, $result->size_after );

		if ( Image_Optim_Settings::get( 'delete_originals' ) ) {
			$formats = (array) Image_Optim_Settings::get( 'formats' );

			// Only once the image can be served in every enabled format without it. A file that is already there does
			// not count as long as its own conversion is not done: the image may have been replaced since.
			if ( Image_Optim_Variants::all_present( $path, $formats ) && Image_Optim_Queue::is_finished( $path, $formats ) ) {
				Image_Optim_Variants::delete_original( $path );
			}
		}
	}

	private static function pick_converter( string $format ): ?Image_Optim_Converter {
		$pref = (string) Image_Optim_Settings::get( 'method' );

		$imagick = new Image_Optim_Imagick_Converter();
		$gd      = new Image_Optim_GD_Converter();

		if ( $pref === 'imagick' && $imagick->supports( $format ) ) {
			return $imagick;
		}
		if ( $pref === 'gd' && $gd->supports( $format ) ) {
			return $gd;
		}
		// Auto: prefer Imagick (handles big files better), fall back to GD.
		if ( $imagick->supports( $format ) ) {
			return $imagick;
		}
		if ( $gd->supports( $format ) ) {
			return $gd;
		}
		return null;
	}

	public static function queue_stats(): void {
		self::auth();
		wp_send_json_success( [
			'stats'   => Image_Optim_Queue::stats(),
			'savings' => Image_Optim_Queue::total_savings(),
		] );
	}

	public static function retry_failed(): void {
		self::auth();
		$n = Image_Optim_Queue::retry_failed();
		wp_send_json_success( [ 'retried' => $n, 'stats' => Image_Optim_Queue::stats() ] );
	}

	public static function clear_done(): void {
		self::auth();
		$n = Image_Optim_Queue::clear_done();
		wp_send_json_success( [ 'cleared' => $n, 'stats' => Image_Optim_Queue::stats() ] );
	}

	public static function reset_all(): void {
		self::auth();
		Image_Optim_Queue::reset_all();
		wp_send_json_success( [ 'stats' => Image_Optim_Queue::stats() ] );
	}
}
