<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Converts the images of the WordPress uploads folder to WebP and AVIF copies, and looks after the queue of conversions.
 *
 * Like the rest of the plugin, every command works inside the uploads folder only: images elsewhere (themes, plugins, the rest of wp-content, the site root) are neither read for conversion nor written next to.
 *
 * ## EXAMPLES
 *
 *     # Put the images of one folder of the uploads folder into the queue, then convert them.
 *     wp jaksar-converter enqueue_folder 2024/05
 *     wp jaksar-converter run
 *
 *     # Convert a single image right away.
 *     wp jaksar-converter convert 2024/05/photo.jpg --format=webp
 */
final class Jaksar_Converter_CLI {

	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		WP_CLI::add_command( 'jaksar-converter', self::class );
	}

	/**
	 * Print queue stats + total savings.
	 *
	 * ## EXAMPLES
	 *
	 *     wp jaksar-converter stats
	 */
	public function stats(): void {
		$stats   = Jaksar_Converter_Queue::stats();
		$savings = Jaksar_Converter_Queue::total_savings();
		WP_CLI::log( sprintf(
			"pending=%d  processing=%d  done=%d  skipped=%d  failed=%d",
			$stats['pending'], $stats['processing'], $stats['done'], $stats['skipped'], $stats['failed']
		) );
		WP_CLI::log( 'saved: ' . size_format( $savings ) );
	}

	/**
	 * Check that this site hands out the converted copies of its images.
	 *
	 * Asks the site for one converted image per format, the way a browser does, and says what the server answers. It
	 * changes nothing. Exits with an error when visitors do not get the copies.
	 *
	 * Under WP-CLI the Apache rules may not be in .htaccess yet (see "wp plugin activate" in the FAQ), so a failure right
	 * after an activation by WP-CLI can be only that: visit any wp-admin screen and run the check again.
	 *
	 * ## EXAMPLES
	 *
	 *     wp jaksar-converter check
	 *
	 * @when after_wp_load
	 */
	public function check(): void {
		$result = Jaksar_Converter_Serving_Check::run();

		foreach ( $result['checks'] as $line ) {
			WP_CLI::log( sprintf( '[%s] %s', $line['status'], $line['message'] ) );
		}

		foreach ( $result['advice'] as $advice ) {
			WP_CLI::log( '> ' . $advice );
		}

		switch ( $result['status'] ) {
			case Jaksar_Converter_Serving_Check::STATUS_OK:
				WP_CLI::success( $result['summary'] );
				break;
			case Jaksar_Converter_Serving_Check::STATUS_ERROR:
				WP_CLI::error( $result['summary'] );
				break;
			default:
				// A cache that could mix the copies up, a site that cannot call itself, nothing converted yet.
				WP_CLI::warning( $result['summary'] );
		}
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
		$rows   = Jaksar_Converter_Queue::recent( $status, $limit );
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
		$formats      = Jaksar_Converter_Settings::formats();
		$extensions   = (array) Jaksar_Converter_Settings::get( 'extensions' );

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
					// 0: the file lies outside the uploads folder, and the queue does not take it.
					if ( Jaksar_Converter_Queue::enqueue( $p, $fmt, (int) $attachment_id ) > 0 ) {
						$added++;
					}
				}
			}
		}

		WP_CLI::success( "enqueued {$added} items" );
	}

	/**
	 * Recursively scan a folder of the uploads folder and enqueue images.
	 *
	 * The plugin only converts images inside the uploads folder, so a folder elsewhere is refused.
	 *
	 * ## OPTIONS
	 *
	 * <path>
	 * : Folder inside the uploads folder: relative to it, or absolute. "." is the whole uploads folder.
	 *
	 * [--only-missing]
	 * : Skip files that already have a sibling .webp/.avif.
	 *
	 * ## EXAMPLES
	 *
	 *     wp jaksar-converter enqueue_folder 2024/05
	 *     wp jaksar-converter enqueue_folder .
	 */
	public function enqueue_folder( array $args, array $assoc_args ): void {
		$given        = trim( (string) ( $args[0] ?? '' ) );
		$only_missing = isset( $assoc_args['only-missing'] );
		$formats      = Jaksar_Converter_Settings::formats();
		$extensions   = (array) Jaksar_Converter_Settings::get( 'extensions' );
		$root         = Jaksar_Converter_Folders::root();

		if ( '' === $root ) {
			WP_CLI::error( 'the uploads folder of this site was not found, so there is nothing to scan.' );
		}

		// A relative path starts at the uploads folder, not at the current directory. "" and "." are the folder itself.
		$wanted = '' === $given || '.' === $given ? $root : ( self::is_absolute( $given ) ? $given : $root . '/' . $given );
		$real   = realpath( $wanted );

		if ( false === $real || ! is_dir( $real ) ) {
			WP_CLI::error( "folder not found: {$given} (relative paths start at the uploads folder: {$root})" );
		}

		$abs = str_replace( '\\', '/', $real );

		if ( ! Jaksar_Converter_Folders::contains( $abs ) ) {
			WP_CLI::error( "{$given} is outside the uploads folder ({$root}): the plugin only converts images inside it." );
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
				// 0: a link that leads out of the uploads folder, which the queue does not take.
				if ( Jaksar_Converter_Queue::enqueue( $p, $fmt ) > 0 ) {
					$added++;
				}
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
			$row = Jaksar_Converter_Queue::claim_next();
			if ( ! $row ) {
				break;
			}

			++$attempts;
			$outcome = Jaksar_Converter_Conversion::process( $row );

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
	 * Converts only that file, never other images of the queue. Ends with exit code 1 when a format failed, also when another worker is converting the file at the same time.
	 *
	 * ## OPTIONS
	 *
	 * <path>
	 * : Source image inside the uploads folder. Absolute, or relative to the current directory or, failing that, to the uploads folder.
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
		$root  = Jaksar_Converter_Folders::root();
		$real  = is_file( $given ) ? realpath( $given ) : false;

		// As given first: absolute, or relative to the current directory. Failing that, a relative path starts at the uploads folder.
		if ( false === $real && '' !== $root && ! self::is_absolute( $given ) && is_file( $root . '/' . $given ) ) {
			$real = realpath( $root . '/' . $given );
		}

		if ( false === $real ) {
			$hint = '' === $root || self::is_absolute( $given ) ? '' : " (a relative path is tried as given, then from the uploads folder: {$root})";

			WP_CLI::error( "file not found: {$given}{$hint}" );
		}

		$path = str_replace( '\\', '/', $real );

		// The queue would refuse it, and so would the conversion.
		if ( ! Jaksar_Converter_Folders::contains( $path ) ) {
			WP_CLI::error( sprintf( '%s is outside the uploads folder (%s): the plugin only converts images inside it.', $path, Jaksar_Converter_Folders::root() ) );
		}

		$fmt     = (string) ( $assoc_args['format'] ?? 'both' );
		$formats = Jaksar_Converter_Settings::producible( 'both' === $fmt ? Jaksar_Converter_Variants::FORMATS : [ $fmt ] );

		// Queued anyway, the row would only fail.
		if ( [] === $formats ) {
			WP_CLI::error( 'this server cannot write ' . ( 'both' === $fmt ? 'WebP or AVIF' : strtoupper( $fmt ) ) );
		}

		$outcomes   = [];
		$attachment = 0;

		foreach ( $formats as $format ) {
			$id  = Jaksar_Converter_Queue::enqueue( $path, $format, null, 1 );
			$row = $id > 0 ? Jaksar_Converter_Queue::claim( $id ) : null;

			if ( null === $row ) {
				$outcomes[ $format ] = 'failed';
				WP_CLI::warning( "FAIL [{$format}] {$path}: another worker is converting it right now, or it could not be queued" );
				continue;
			}

			$attachment = max( $attachment, (int) ( $row['attachment_id'] ?? 0 ) );

			while ( null !== $row ) {
				$outcome             = Jaksar_Converter_Conversion::process( $row, false );
				$outcomes[ $format ] = $outcome;
				self::log_outcome( $row, $outcome );

				// A failure goes back to the queue while it has attempts left. They are made here, not later in the background.
				$row = 'failed' === $outcome ? Jaksar_Converter_Queue::claim( $id ) : null;
			}
		}

		// Only now. Deleted after the first format, the original would be missing for the next one, and the copy made
		// before in that format would stay as the only one.
		Jaksar_Converter_Conversion::delete_original_if_wanted( $path, $attachment );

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
			WP_CLI::log( "  SKIP {$what}: " . Jaksar_Converter_Queue::last_error( (int) $row['id'] ) );
		} else {
			WP_CLI::warning( "FAIL {$what}: " . Jaksar_Converter_Queue::last_error( (int) $row['id'] ) );
		}
	}

	/**
	 * Whether a path starts at the root of a drive or of the file system, not at a directory.
	 */
	private static function is_absolute( string $path ): bool {
		return 1 === preg_match( '~^(?:[/\\\\]|[a-z]:)~i', $path );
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

	/**
	 * Put every failed row back into the queue for another try.
	 */
	public function retry_failed(): void {
		$n = Jaksar_Converter_Queue::retry_failed();
		Jaksar_Converter_Background::wake_for_urgent();
		WP_CLI::success( "retrying {$n} failed items" );
	}

	/**
	 * Empty the queue, whatever state its rows are in.
	 */
	public function reset(): void {
		Jaksar_Converter_Queue::reset_all();
		Jaksar_Converter_Background::reset();
		WP_CLI::success( 'queue reset' );
	}

	/**
	 * Remove the finished rows (done and skipped) from the queue.
	 */
	public function clear_done(): void {
		$n = Jaksar_Converter_Queue::clear_done();
		WP_CLI::success( "cleared {$n} rows" );
	}
}
