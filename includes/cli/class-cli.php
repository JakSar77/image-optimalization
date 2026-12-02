<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * WP-CLI front-end. Each command is a short-lived PHP process, which is
 * ideal for heavy image processing: a crash on one file doesn't poison
 * the rest of the run.
 *
 *   wp lighter-images stats
 *   wp lighter-images queue
 *   wp lighter-images enqueue_media [--only-missing]
 *   wp lighter-images enqueue_folder <path> [--only-missing]
 *   wp lighter-images run [--limit=<N>] [--stop-on-fail]
 *   wp lighter-images convert <path> [--format=webp|avif|both]
 *   wp lighter-images retry_failed
 *   wp lighter-images reset
 */
final class Lighter_Images_CLI {

	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		WP_CLI::add_command( 'lighter-images', self::class );
	}

	/**
	 * Print queue stats + total savings.
	 *
	 * ## EXAMPLES
	 *
	 *     wp lighter-images stats
	 */
	public function stats(): void {
		$stats   = Lighter_Images_Queue::stats();
		$savings = Lighter_Images_Queue::total_savings();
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
		$rows   = Lighter_Images_Queue::recent( $status, $limit );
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
		$formats      = Lighter_Images_Settings::formats();
		$extensions   = (array) Lighter_Images_Settings::get( 'extensions' );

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
					Lighter_Images_Queue::enqueue( $p, $fmt, (int) $attachment_id );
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
		$formats      = Lighter_Images_Settings::formats();
		$extensions   = (array) Lighter_Images_Settings::get( 'extensions' );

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
				Lighter_Images_Queue::enqueue( $p, $fmt );
				$added++;
			}
		}

		WP_CLI::success( "enqueued {$added} items from {$abs}" );
	}

	/**
	 * Process pending queue items one at a time until empty (or --limit reached).
	 *
	 * Ends with exit code 1 when an image failed, so that a script or a cron job notices.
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

		// The last outcome of each row: one that failed and then made it on another attempt has not failed.
		$outcomes = [];
		$attempts = 0;

		while ( $limit <= 0 || $attempts < $limit ) {
			$row = Lighter_Images_Queue::claim_next();
			if ( ! $row ) {
				break;
			}

			++$attempts;
			$outcome = Lighter_Images_Conversion::process( $row );

			$outcomes[ (int) $row['id'] ] = $outcome;
			self::log_outcome( $row, $outcome );

			if ( 'failed' === $outcome && $stop_on_fail ) {
				break;
			}
		}

		self::finish( $outcomes );
	}

	/**
	 * Convert a single file to webp and/or avif synchronously.
	 *
	 * Converts only that file, never other images of the queue. Ends with exit code 1 when a format failed, also when
	 * another worker is converting the file at the same time.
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
		$given = (string) ( $args[0] ?? '' );
		$real  = is_file( $given ) ? realpath( $given ) : false;

		if ( false === $real ) {
			WP_CLI::error( "file not found: {$given}" );
		}

		$path    = str_replace( '\\', '/', $real );
		$fmt     = (string) ( $assoc_args['format'] ?? 'both' );
		$formats = Lighter_Images_Settings::producible( 'both' === $fmt ? Lighter_Images_Variants::FORMATS : [ $fmt ] );

		// Queued anyway, the row would only fail.
		if ( [] === $formats ) {
			WP_CLI::error( 'this server cannot write ' . ( 'both' === $fmt ? 'WebP or AVIF' : strtoupper( $fmt ) ) );
		}

		$outcomes   = [];
		$attachment = 0;

		foreach ( $formats as $format ) {
			$id  = Lighter_Images_Queue::enqueue( $path, $format, null, 1 );
			$row = $id > 0 ? Lighter_Images_Queue::claim( $id ) : null;

			if ( null === $row ) {
				$outcomes[ $format ] = 'failed';
				WP_CLI::warning( "FAIL [{$format}] {$path}: another worker is converting it right now, or it could not be queued" );
				continue;
			}

			$attachment = max( $attachment, (int) ( $row['attachment_id'] ?? 0 ) );

			while ( null !== $row ) {
				$outcome             = Lighter_Images_Conversion::process( $row, false );
				$outcomes[ $format ] = $outcome;
				self::log_outcome( $row, $outcome );

				// A failure goes back to the queue while it has attempts left. They are made here, not later in the background.
				$row = 'failed' === $outcome ? Lighter_Images_Queue::claim( $id ) : null;
			}
		}

		// Only now. Deleted after the first format, the original would be missing for the next one, and the copy made
		// before in that format would stay as the only one.
		Lighter_Images_Conversion::delete_original_if_wanted( $path, $attachment );

		self::finish( $outcomes );
	}

	/**
	 * One line per conversion, with the reason when it did not work out.
	 *
	 * @param array<string,mixed> $row     Row of the queue.
	 * @param string              $outcome What became of it.
	 */
	private static function log_outcome( array $row, string $outcome ): void {
		$what = "[{$row['target_format']}] {$row['source_path']}";

		if ( 'done' === $outcome ) {
			WP_CLI::log( "  OK   {$what}" );
		} elseif ( 'skipped' === $outcome ) {
			WP_CLI::log( "  SKIP {$what}: " . Lighter_Images_Queue::last_error( (int) $row['id'] ) );
		} else {
			WP_CLI::warning( "FAIL {$what}: " . Lighter_Images_Queue::last_error( (int) $row['id'] ) );
		}
	}

	/**
	 * Sums up and ends the command, with exit code 1 when anything failed.
	 *
	 * @param array<int|string,string> $outcomes Last outcome of each row.
	 */
	private static function finish( array $outcomes ): void {
		$counts  = array_count_values( $outcomes ) + [ 'done' => 0, 'skipped' => 0, 'failed' => 0 ];
		$summary = sprintf( 'done=%d skipped=%d failed=%d', $counts['done'], $counts['skipped'], $counts['failed'] );

		if ( $counts['failed'] > 0 ) {
			WP_CLI::error( $summary );
		}

		WP_CLI::success( $summary );
	}

	public function retry_failed(): void {
		$n = Lighter_Images_Queue::retry_failed();
		Lighter_Images_Background::wake_for_urgent();
		WP_CLI::success( "retrying {$n} failed items" );
	}

	public function reset(): void {
		Lighter_Images_Queue::reset_all();
		Lighter_Images_Background::reset();
		WP_CLI::success( 'queue reset' );
	}

	public function clear_done(): void {
		$n = Lighter_Images_Queue::clear_done();
		WP_CLI::success( "cleared {$n} rows" );
	}
}
