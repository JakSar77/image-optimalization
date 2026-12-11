<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The queue is a table of its own: core has no functions for it, and a cached row could already belong to another worker.

final class Jaksar_Converter_Queue {

	public const STATUS_PENDING    = 'pending';
	public const STATUS_PROCESSING = 'processing';
	public const STATUS_DONE       = 'done';
	public const STATUS_FAILED     = 'failed';
	public const STATUS_SKIPPED    = 'skipped';

	public const MAX_ATTEMPTS      = 3;
	public const PROCESSING_TIMEOUT = 600; // seconds — after this, a stuck "processing" row is reset to pending

	/** Rows of a bulk run. Smaller numbers are more urgent: an upload or an image somebody asked for by hand. */
	public const PRIORITY_BULK = 10;

	/** Above every priority: the column is a TINYINT. */
	private const PRIORITY_ANY = 128;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'jaksar_converter_queue';
	}

	public static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		// The key holds the SHA-1 of the path, not the path. Older MySQL and MariaDB allow 767 bytes per key, too
		// little for a path in utf8mb4. And the collation would take Photo.jpg and photo.jpg for the same file.
		$sql     = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			source_path TEXT NOT NULL,
			source_hash CHAR(40) NOT NULL,
			target_format VARCHAR(8) NOT NULL,
			attachment_id BIGINT UNSIGNED NULL,
			status VARCHAR(16) NOT NULL DEFAULT 'pending',
			priority TINYINT NOT NULL DEFAULT 10,
			attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
			last_error TEXT NULL,
			size_before INT UNSIGNED NULL,
			size_after INT UNSIGNED NULL,
			created_at DATETIME NOT NULL,
			processed_at DATETIME NULL,
			PRIMARY KEY  (id),
			KEY idx_status_priority (status, priority, id),
			KEY idx_attachment (attachment_id),
			UNIQUE KEY uniq_source (source_hash, target_format)
		) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * Whether the table is there: a database may refuse to create it.
	 *
	 * Any answer counts. MySQL on Windows and macOS stores table names in lower case, so wpABC_ comes back as wpabc_.
	 */
	public static function exists(): bool {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) );
	}

	/**
	 * Enqueue a single (path, format) pair. Returns inserted id, or existing id if already present.
	 *
	 * When an existing row is found, re-queue behavior:
	 *  - pending / processing  → leave alone (already queued or a worker owns it), but let a pending one move up
	 *  - done / failed / skipped → reset to pending. A user-called enqueue means "run this" —
	 *    this is what makes `wp jaksar-converter enqueue_folder --only-missing` work after the user
	 *    deletes broken siblings on disk (old status=done rows would otherwise stay done).
	 *
	 * Refuses an image that is not inside the uploads folder: the plugin converts nothing else, so a row for it would
	 * only wait for a conversion that cannot happen. Nothing is inserted or changed then.
	 *
	 * @return int Inserted or existing row id; 0 if the image is outside the uploads folder or the insert failed.
	 */
	public static function enqueue( string $path, string $format, ?int $attachment_id = null, int $priority = 10 ): int {
		global $wpdb;

		if ( ! Jaksar_Converter_Folders::contains( $path ) ) {
			return 0;
		}

		$existing = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}jaksar_converter_queue WHERE source_hash = %s AND target_format = %s",
			sha1( $path ),
			$format
		) );
		if ( $existing ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->prefix}jaksar_converter_queue
				 SET status = %s, attempts = 0, last_error = NULL, priority = %d
				 WHERE id = %d AND status IN (%s, %s, %s)",
				self::STATUS_PENDING,
				$priority,
				$existing,
				self::STATUS_DONE,
				self::STATUS_FAILED,
				self::STATUS_SKIPPED
			) );
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->prefix}jaksar_converter_queue SET priority = %d WHERE id = %d AND status = %s AND priority > %d",
				$priority,
				$existing,
				self::STATUS_PENDING,
				$priority
			) );
			return $existing;
		}

		$wpdb->insert(
			self::table(),
			[
				'source_path'   => $path,
				'source_hash'   => sha1( $path ),
				'target_format' => $format,
				'attachment_id' => $attachment_id,
				'status'        => self::STATUS_PENDING,
				'priority'      => $priority,
				'created_at'    => current_time( 'mysql' ),
			],
			[ '%s', '%s', '%s', '%d', '%s', '%d', '%s' ]
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Atomically claim the next pending item. Returns row (assoc array) or null.
	 *
	 * Retries internally on race loss — when N parallel workers call claim_next()
	 * concurrently, only one wins the atomic UPDATE; without retry, the losers
	 * would return null (interpreted as "queue empty") and exit, collapsing
	 * parallelism to a single worker. The retry loop makes every caller keep
	 * scanning for another pending row until either one is claimed or the queue
	 * is genuinely empty.
	 *
	 * @param bool $urgent_only Leave the rows of a bulk run alone.
	 * @return array<string,mixed>|null
	 */
	public static function claim_next( bool $urgent_only = false ): ?array {
		global $wpdb;
		$below = $urgent_only ? self::PRIORITY_BULK : self::PRIORITY_ANY;

		// First, reset any stuck processing rows (crashed workers).
		self::reset_stuck();

		$max_attempts = 50;
		for ( $attempt = 0; $attempt < $max_attempts; $attempt++ ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}jaksar_converter_queue WHERE status = %s AND priority < %d ORDER BY priority ASC, id ASC LIMIT 1",
					self::STATUS_PENDING,
					$below
				),
				ARRAY_A
			);
			if ( ! $row ) {
				return null; // queue really is empty
			}

			$claimed = self::take( $row );
			if ( null !== $claimed ) {
				return $claimed;
			}
			// Race lost: the row we SELECTed was already claimed between our SELECT and UPDATE.
			// Loop back, SELECT again — there should be other pending rows to compete for.
		}

		// We tried many times and kept losing races. Rare, but possible under extreme contention.
		// Return null so the caller can back off; next call starts fresh.
		return null;
	}

	/**
	 * Claims one particular row, for a worker that must not take any other.
	 *
	 * @return array<string,mixed>|null The row, or null while it is not waiting: done, failed, or with another worker.
	 */
	public static function claim( int $id ): ?array {
		global $wpdb;

		// A worker that died may hold it.
		self::reset_stuck();

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}jaksar_converter_queue WHERE id = %d AND status = %s",
				$id,
				self::STATUS_PENDING
			),
			ARRAY_A
		);

		return is_array( $row ) ? self::take( $row ) : null;
	}

	/**
	 * Moves a waiting row over to the worker. Atomic: of two workers that read the same row, only one gets it.
	 *
	 * @param array<string,mixed> $row As read a moment ago.
	 * @return array<string,mixed>|null The row as claimed, or null if another worker was faster.
	 */
	private static function take( array $row ): ?array {
		global $wpdb;

		$updated = $wpdb->update(
			self::table(),
			[
				'status'       => self::STATUS_PROCESSING,
				'processed_at' => self::now(),
				'attempts'     => (int) $row['attempts'] + 1,
			],
			[ 'id' => (int) $row['id'], 'status' => self::STATUS_PENDING ],
			[ '%s', '%s', '%d' ],
			[ '%d', '%s' ]
		);

		if ( ! $updated ) {
			return null;
		}

		$row['status']   = self::STATUS_PROCESSING;
		$row['attempts'] = (int) $row['attempts'] + 1;

		return $row;
	}

	public static function mark_done( int $id, int $size_before, int $size_after ): void {
		global $wpdb;
		$wpdb->update(
			self::table(),
			[
				'status'       => self::STATUS_DONE,
				'size_before'  => $size_before,
				'size_after'   => $size_after,
				'last_error'   => null,
				'processed_at' => self::now(),
			],
			[ 'id' => $id ],
			[ '%s', '%d', '%d', '%s', '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Whether nothing is left to do for an image: no conversion of it is waiting, under way, or has failed.
	 *
	 * @param string[] $formats
	 */
	public static function is_finished( string $path, array $formats ): bool {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT target_format, status FROM {$wpdb->prefix}jaksar_converter_queue WHERE source_hash = %s",
				sha1( $path )
			),
			ARRAY_A
		);

		// An error: nobody knows then.
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return false;
		}

		foreach ( $rows as $row ) {
			if ( self::STATUS_DONE !== $row['status'] && in_array( $row['target_format'], $formats, true ) ) {
				return false;
			}
		}

		return true;
	}

	public static function mark_skipped( int $id, string $reason ): void {
		global $wpdb;
		$wpdb->update(
			self::table(),
			[
				'status'       => self::STATUS_SKIPPED,
				'last_error'   => $reason,
				'processed_at' => self::now(),
			],
			[ 'id' => $id ],
			[ '%s', '%s', '%s' ],
			[ '%d' ]
		);
	}

	public static function mark_failed( int $id, string $error, int $attempts ): void {
		global $wpdb;
		// If under MAX_ATTEMPTS, return to pending so it gets retried later.
		$status = $attempts < self::MAX_ATTEMPTS ? self::STATUS_PENDING : self::STATUS_FAILED;
		$wpdb->update(
			self::table(),
			[
				'status'       => $status,
				'last_error'   => $error,
				'processed_at' => self::now(),
			],
			[ 'id' => $id ],
			[ '%s', '%s', '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Frees the rows of workers that died. A row that has cost as many workers as it may have attempts is the reason
	 * itself: it fails, because otherwise it would go on like that forever.
	 */
	private static function reset_stuck(): void {
		global $wpdb;
		$expired = self::now( -self::PROCESSING_TIMEOUT );

		// Their workers may have left a temporary file next to the image.
		$paths = $wpdb->get_col( $wpdb->prepare(
			"SELECT source_path FROM {$wpdb->prefix}jaksar_converter_queue WHERE status = 'processing' AND processed_at < %s",
			$expired
		) );

		foreach ( array_unique( array_map( 'dirname', $paths ) ) as $directory ) {
			Jaksar_Converter_Temp_File::sweep_later( $directory );
		}

		$wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}jaksar_converter_queue SET status = 'failed', last_error = %s WHERE status = 'processing' AND processed_at < %s AND attempts >= %d",
			sprintf( 'the server broke off %d times while converting this image, probably for lack of memory or time', self::MAX_ATTEMPTS ),
			$expired,
			self::MAX_ATTEMPTS
		) );
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}jaksar_converter_queue SET status = 'pending' WHERE status = 'processing' AND processed_at < %s",
			$expired
		) );
	}

	/**
	 * In UTC: the local time of a site jumps with daylight saving and whenever somebody changes its time zone.
	 */
	private static function now( int $offset = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	/**
	 * Why a row was skipped or failed, as stored with it.
	 */
	public static function last_error( int $id ): string {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT last_error FROM {$wpdb->prefix}jaksar_converter_queue WHERE id = %d", $id ) );
	}

	/**
	 * Whether a worker is still converting the row. One that died lets go of it after the usual timeout.
	 */
	public static function is_in_work( int $id ): bool {
		global $wpdb;

		return 0 < (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}jaksar_converter_queue WHERE id = %d AND status = %s AND processed_at >= %s",
				$id,
				self::STATUS_PROCESSING,
				self::now( -self::PROCESSING_TIMEOUT )
			)
		);
	}

	/**
	 * Whether a row is waiting that is not part of a bulk run.
	 */
	public static function has_urgent(): bool {
		global $wpdb;

		return 0 < (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}jaksar_converter_queue WHERE status = %s AND priority < %d",
				self::STATUS_PENDING,
				self::PRIORITY_BULK
			)
		);
	}

	/**
	 * @return array<string,int> Keyed by status, value is count.
	 */
	public static function stats(): array {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$wpdb->prefix}jaksar_converter_queue GROUP BY status", ARRAY_A );
		$out  = [
			self::STATUS_PENDING    => 0,
			self::STATUS_PROCESSING => 0,
			self::STATUS_DONE       => 0,
			self::STATUS_FAILED     => 0,
			self::STATUS_SKIPPED    => 0,
		];
		foreach ( (array) $rows as $row ) {
			$out[ $row['status'] ] = (int) $row['cnt'];
		}
		return $out;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent( string $status = '', int $limit = 100 ): array {
		global $wpdb;
		if ( $status ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}jaksar_converter_queue WHERE status = %s ORDER BY id DESC LIMIT %d", $status, $limit ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}jaksar_converter_queue ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
		}
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Bytes the copies save, each image counted once.
	 *
	 * A visitor gets one copy of an image, never both: the one served first, AVIF where there is one, WebP otherwise.
	 * The Apache rules leave out a format that is turned off in the settings; the Nginx snippet always tries both. A
	 * copy that came out larger than its original saves nothing.
	 */
	public static function total_savings(): int {
		global $wpdb;

		$served = [ 'avif', 'webp' ];

		if ( 'rewrite' === Jaksar_Converter_Settings::get( 'serve_method' ) ) {
			$served = array_values( array_intersect( $served, (array) Jaksar_Converter_Settings::get( 'formats' ) ) );
		}

		$first  = $served[0] ?? '';
		$second = $served[1] ?? $first;

		// The sizes are unsigned. Below zero, their difference is an error in MySQL, not a negative number.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(saving), 0) FROM (
					SELECT COALESCE(
						MAX(CASE WHEN target_format = %s THEN CASE WHEN size_after < size_before THEN size_before - size_after ELSE 0 END END),
						MAX(CASE WHEN target_format = %s THEN CASE WHEN size_after < size_before THEN size_before - size_after ELSE 0 END END)
					) AS saving
					FROM {$wpdb->prefix}jaksar_converter_queue
					WHERE status = 'done'
					GROUP BY source_hash
				) AS per_image",
				$first,
				$second
			)
		);
	}

	public static function clear_done(): int {
		global $wpdb;
		return (int) $wpdb->query( "DELETE FROM {$wpdb->prefix}jaksar_converter_queue WHERE status IN ('done','skipped')" );
	}

	public static function retry_failed(): int {
		global $wpdb;
		return (int) $wpdb->query(
			"UPDATE {$wpdb->prefix}jaksar_converter_queue SET status = 'pending', attempts = 0, last_error = NULL WHERE status = 'failed'"
		);
	}

	/**
	 * Empties the queue. Not with TRUNCATE: it would start the ids again at 1, and a worker that is still converting a
	 * row of the old queue would then mark a new row with the same id as done.
	 */
	public static function reset_all(): int {
		global $wpdb;
		return (int) $wpdb->query( "DELETE FROM {$wpdb->prefix}jaksar_converter_queue" );
	}
}
