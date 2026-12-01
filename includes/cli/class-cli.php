<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI front-end. Each command is a short-lived PHP process, which is
 * ideal for heavy image processing: a crash on one file doesn't poison
 * the rest of the run.
 *
 *   wp image-optim stats
 *   wp image-optim queue
 *   wp image-optim enqueue_media [--only-missing]
 *   wp image-optim enqueue_folder <path> [--only-missing]
 *   wp image-optim run [--limit=<N>] [--stop-on-fail]
 *   wp image-optim convert <path> [--format=webp|avif|both]
 *   wp image-optim retry_failed
 *   wp image-optim reset
 */
final class Image_Optim_CLI {

	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		WP_CLI::add_command( 'image-optim', self::class );
	}

	/**
	 * Print queue stats + total savings.
	 *
	 * ## EXAMPLES
	 *
	 *     wp image-optim stats
	 */
	public function stats(): void {
		$stats   = Image_Optim_Queue::stats();
		$savings = Image_Optim_Queue::total_savings();
		WP_CLI::log( sprintf(
			"pending=%d  processing=%d  done=%d  skipped=%d  failed=%d",
			$stats['pending'], $stats['processing'], $stats['done'], $stats['skipped'], $stats['failed']
		) );
		WP_CLI::log( 'saved: ' . size_format( $savings ) );
	}

	/**
	 * Show the last N queue rows.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Filter by status.
	 * ---
	 * options:
	 *   - pending
	 *   - processing
	 *   - done
	 *   - skipped
	 *   - failed
	 * ---
	 *
	 * [--limit=<n>]
	 * : How many rows to show.
	 * ---
	 * default: 50
	 * ---
	 *
	 * @when after_wp_load
	 */
	public function queue( array $args, array $assoc_args ): void {
		$status = $assoc_args['status'] ?? '';
		$limit  = (int) ( $assoc_args['limit'] ?? 50 );
		$rows   = Image_Optim_Queue::recent( $status, $limit );
		if ( ! $rows ) {
			WP_CLI::log( '(empty)' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, [ 'id', 'status', 'target_format', 'attempts', 'size_before', 'size_after', 'last_error', 'source_path' ] );
	}

	/**
	 * Scan the Media Library and enqueue every image attachment (+ its sizes).
	 *
	 * ## OPTIONS
	 *
	 * [--only-missing]
	 * : Skip files that already have a sibling .webp/.avif.
	 */
	public function enqueue_media( array $args, array $assoc_args ): void {
		$only_missing = isset( $assoc_args['only-missing'] );
		$formats      = (array) Image_Optim_Settings::get( 'formats' );
		$extensions   = (array) Image_Optim_Settings::get( 'extensions' );

		$upload  = wp_upload_dir();
		$basedir = trailingslashit( $upload['basedir'] );

		$query = new WP_Query( [
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => [ 'image/jpeg', 'image/png', 'image/gif' ],
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		] );

		$added = 0;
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
					if ( ! empty( $size['file'] ) ) {
						$paths[] = $size_dir . $size['file'];
					}
				}
			}
			foreach ( array_unique( $paths ) as $p ) {
				$ext = strtolower( pathinfo( $p, PATHINFO_EXTENSION ) );
				if ( ! in_array( $ext, $extensions, true ) ) {
					continue;
				}
				foreach ( $formats as $fmt ) {
					if ( $only_missing && file_exists( $p . '.' . $fmt ) ) {
						continue;
					}
					Image_Optim_Queue::enqueue( $p, $fmt, (int) $attachment_id, 10 );
					$added++;
				}
			}
		}

		WP_CLI::success( "enqueued {$added} items" );
	}

	/**
	 * Recursively scan a folder and enqueue images.
	 *
	 * ## OPTIONS
	 *
	 * <path>
	 * : Absolute or ABSPATH-relative folder.
	 *
	 * [--only-missing]
	 * : Skip files that already have a sibling .webp/.avif.
	 */
	public function enqueue_folder( array $args, array $assoc_args ): void {
		$path         = (string) ( $args[0] ?? '' );
		$only_missing = isset( $assoc_args['only-missing'] );
		$formats      = (array) Image_Optim_Settings::get( 'formats' );
		$extensions   = (array) Image_Optim_Settings::get( 'extensions' );

		$abs = realpath( $path ) ?: realpath( ABSPATH . ltrim( $path, '/\\' ) );
		if ( ! $abs || ! is_dir( $abs ) ) {
			WP_CLI::error( "folder not found: {$path}" );
		}

		$added = 0;
		try {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $abs, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS ),
				\RecursiveIteratorIterator::LEAVES_ONLY,
				// One unreadable sub-folder must not end the whole scan.
				\RecursiveIteratorIterator::CATCH_GET_CHILD
			);
		} catch ( \Throwable $e ) {
			WP_CLI::error( 'cannot iterate: ' . $e->getMessage() );
		}
		foreach ( $it as $file ) {
			/** @var \SplFileInfo $file */
			if ( ! $file->isFile() ) {
				continue;
			}
			$ext = strtolower( $file->getExtension() );
			if ( ! in_array( $ext, $extensions, true ) ) {
				continue;
			}
			$p = str_replace( '\\', '/', $file->getPathname() );
			foreach ( $formats as $fmt ) {
				if ( $only_missing && file_exists( $p . '.' . $fmt ) ) {
					continue;
				}
				Image_Optim_Queue::enqueue( $p, $fmt, null, 10 );
				$added++;
			}
		}

		WP_CLI::success( "enqueued {$added} items from {$abs}" );
	}

	/**
	 * Process pending queue items one at a time until empty (or --limit reached).
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Stop after N items. 0 = unlimited.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--stop-on-fail]
	 * : Abort the whole run on the first failure instead of continuing.
	 */
	public function run( array $args, array $assoc_args ): void {
		$limit        = (int) ( $assoc_args['limit'] ?? 0 );
		$stop_on_fail = isset( $assoc_args['stop-on-fail'] );

		$done = 0;
		$fail = 0;
		$skip = 0;

		while ( true ) {
			if ( $limit > 0 && $done + $fail + $skip >= $limit ) {
				break;
			}

			$row = Image_Optim_Queue::claim_next();
			if ( ! $row ) {
				break;
			}

			$id     = (int) $row['id'];
			$path   = (string) $row['source_path'];
			$format = (string) $row['target_format'];

			try {
				$outcome = self::process_row( $id, $path, $format, (int) $row['attempts'] );
				if ( $outcome === 'done' ) {
					$done++;
					WP_CLI::log( "  OK   [{$format}] {$path}" );
				} elseif ( $outcome === 'skipped' ) {
					$skip++;
					WP_CLI::log( "  SKIP [{$format}] {$path}" );
				} else {
					$fail++;
					WP_CLI::warning( "  FAIL [{$format}] {$path}" );
					if ( $stop_on_fail ) {
						break;
					}
				}
			} catch ( \Throwable $e ) {
				$fail++;
				Image_Optim_Queue::mark_failed( $id, 'cli uncaught: ' . $e->getMessage(), (int) $row['attempts'] );
				WP_CLI::warning( "  FAIL [{$format}] {$path}: " . $e->getMessage() );
				if ( $stop_on_fail ) {
					break;
				}
			}
		}

		WP_CLI::success( "done={$done} skipped={$skip} failed={$fail}" );
	}

	/**
	 * Convert a single file to webp and/or avif synchronously.
	 *
	 * ## OPTIONS
	 *
	 * <path>
	 * : Path to source image.
	 *
	 * [--format=<fmt>]
	 * : Target format.
	 * ---
	 * default: both
	 * options:
	 *   - webp
	 *   - avif
	 *   - both
	 * ---
	 */
	public function convert( array $args, array $assoc_args ): void {
		$path = (string) ( $args[0] ?? '' );
		if ( ! is_file( $path ) ) {
			WP_CLI::error( "file not found: {$path}" );
		}
		$fmt = (string) ( $assoc_args['format'] ?? 'both' );
		$formats = $fmt === 'both' ? [ 'webp', 'avif' ] : [ $fmt ];

		foreach ( $formats as $format ) {
			Image_Optim_Queue::enqueue( str_replace( '\\', '/', realpath( $path ) ), $format, null, 1 );
		}

		// Drain just our items — they have priority 1 so claim_next will grab them first.
		while ( $row = Image_Optim_Queue::claim_next() ) {
			$outcome = self::process_row( (int) $row['id'], (string) $row['source_path'], (string) $row['target_format'], (int) $row['attempts'] );
			WP_CLI::log( strtoupper( $outcome ) . "  [{$row['target_format']}] {$row['source_path']}" );
			if ( (int) $row['priority'] > 1 ) {
				break; // stop once we're past our enqueued items
			}
		}
	}

	public function retry_failed(): void {
		$n = Image_Optim_Queue::retry_failed();
		WP_CLI::success( "retrying {$n} failed items" );
	}

	public function reset(): void {
		Image_Optim_Queue::reset_all();
		WP_CLI::success( 'queue reset' );
	}

	public function clear_done(): void {
		$n = Image_Optim_Queue::clear_done();
		WP_CLI::success( "cleared {$n} rows" );
	}

	/**
	 * Shared row processor. Returns 'done' | 'skipped' | 'failed'.
	 */
	private static function process_row( int $id, string $path, string $format, int $attempts ): string {
		$check = Image_Optim_Preflight::check_image( $path );
		if ( ! $check['ok'] ) {
			Image_Optim_Queue::mark_skipped( $id, $check['reason'] );
			Image_Optim_Logger::info( 'skip: ' . $check['reason'], $path, $format );
			return 'skipped';
		}

		Image_Optim_Conversion::extend_limits();

		$converter = self::pick_converter( $format );
		if ( ! $converter ) {
			Image_Optim_Queue::mark_failed( $id, "no converter supports {$format}", Image_Optim_Queue::MAX_ATTEMPTS );
			return 'failed';
		}

		$quality = $format === 'webp'
			? (int) Image_Optim_Settings::get( 'webp_quality' )
			: (int) Image_Optim_Settings::get( 'avif_quality' );
		$quality = (int) apply_filters( 'image_optim_quality', $quality, $format, $path );

		$result = $converter->convert( $path, $format, $quality );
		if ( ! $result->success ) {
			if ( $result->skipped_reason !== null ) {
				Image_Optim_Queue::mark_skipped( $id, $result->skipped_reason );
				return 'skipped';
			}
			Image_Optim_Queue::mark_failed( $id, (string) $result->error, $attempts );
			Image_Optim_Logger::error( (string) $result->error, $path, $format );
			return 'failed';
		}

		$rejected = Image_Optim_Conversion::reject_if_not_smaller( $result );
		if ( $rejected !== null ) {
			Image_Optim_Queue::mark_skipped( $id, $rejected );
			return 'skipped';
		}

		Image_Optim_Queue::mark_done( $id, $result->size_before, $result->size_after );
		return 'done';
	}

	private static function pick_converter( string $format ): ?Image_Optim_Converter {
		$pref    = (string) Image_Optim_Settings::get( 'method' );
		$imagick = new Image_Optim_Imagick_Converter();
		$gd      = new Image_Optim_GD_Converter();

		if ( $pref === 'imagick' && $imagick->supports( $format ) ) {
			return $imagick;
		}
		if ( $pref === 'gd' && $gd->supports( $format ) ) {
			return $gd;
		}
		if ( $imagick->supports( $format ) ) {
			return $imagick;
		}
		if ( $gd->supports( $format ) ) {
			return $gd;
		}
		return null;
	}
}
