<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Image_Optim_Queue {

	public const STATUS_PENDING    = 'pending';
	public const STATUS_PROCESSING = 'processing';
	public const STATUS_DONE       = 'done';
	public const STATUS_FAILED     = 'failed';
	public const STATUS_SKIPPED    = 'skipped';

	public const MAX_ATTEMPTS      = 3;
	public const PROCESSING_TIMEOUT = 600; // seconds — after this, a stuck "processing" row is reset to pending

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'image_optim_queue';
	}

	public static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			source_path VARCHAR(512) NOT NULL,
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
			UNIQUE KEY uniq_src_fmt (source_path(255), target_format)
		) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * Enqueue a single (path, format) pair. Returns inserted id, or existing id if already present.
	 *
	 * When an existing row is found, re-queue behavior:
	 *  - pending / processing  → leave alone (already queued or a worker owns it)
	 *  - done / failed / skipped → reset to pending. A user-called enqueue means "run this" —
	 *    this is what makes `wp image-optim enqueue_folder --only-missing` work after the user
	 *    deletes broken siblings on disk (old status=done rows would otherwise stay done).
	 *
	 * @return int Inserted or existing row id; 0 if the insert failed.
	 */
	public static function enqueue( string $path, string $format, ?int $attachment_id = null, int $priority = 10 ): int {
		global $wpdb;
		$table = self::table();

		$existing = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE source_path = %s AND target_format = %s",
			$path,
			$format
		) );
		if ( $existing ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$table}
				 SET status = %s, attempts = 0, last_error = NULL, priority = %d
				 WHERE id = %d AND status IN (%s, %s, %s)",
				self::STATUS_PENDING,
				$priority,
				$existing,
				self::STATUS_DONE,
				self::STATUS_FAILED,
				self::STATUS_SKIPPED
			) );
			return $existing;
		}

		$wpdb->insert(
			$table,
			[
				'source_path'   => $path,
				'target_format' => $format,
				'attachment_id' => $attachment_id,
				'status'        => self::STATUS_PENDING,
				'priority'      => $priority,
				'created_at'    => current_time( 'mysql' ),
			],
			[ '%s', '%s', '%d', '%s', '%d', '%s' ]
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
	 * @return array<string,mixed>|null
	 */
	public static function claim_next(): ?array {
		global $wpdb;
		$table = self::table();

		// First, reset any stuck processing rows (crashed workers).
		self::reset_stuck();

		$max_attempts = 50;
		for ( $attempt = 0; $attempt < $max_attempts; $attempt++ ) {
			$row = $wpdb->get_row(
				"SELECT * FROM {$table} WHERE status = 'pending' ORDER BY priority ASC, id ASC LIMIT 1",
				ARRAY_A
			);
			if ( ! $row ) {
				return null; // queue really is empty
			}

			$updated = $wpdb->update(
				$table,
				[
					'status'       => self::STATUS_PROCESSING,
					'processed_at' => current_time( 'mysql' ),
					'attempts'     => (int) $row['attempts'] + 1,
				],
				[ 'id' => (int) $row['id'], 'status' => self::STATUS_PENDING ],
				[ '%s', '%s', '%d' ],
				[ '%d', '%s' ]
			);
			if ( $updated ) {
				$row['status']   = self::STATUS_PROCESSING;
				$row['attempts'] = (int) $row['attempts'] + 1;
				return $row;
			}
			// Race lost: the row we SELECTed was already claimed between our SELECT and UPDATE.
			// Loop back, SELECT again — there should be other pending rows to compete for.
		}

		// We tried many times and kept losing races. Rare, but possible under extreme contention.
		// Return null so the caller can back off; next call starts fresh.
		return null;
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
				'processed_at' => current_time( 'mysql' ),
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
		$table = self::table();
		$in    = implode( ', ', array_fill( 0, count( $formats ), '%s' ) );
		$open  = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE source_path = %s AND status <> %s AND target_format IN ({$in})",
			array_merge( [ $path, self::STATUS_DONE ], array_values( $formats ) )
		) );

		// null is an error: nobody knows then.
		return null !== $open && 0 === (int) $open;
	}

	public static function mark_skipped( int $id, string $reason ): void {
		global $wpdb;
		$wpdb->update(
			self::table(),
			[
				'status'       => self::STATUS_SKIPPED,
				'last_error'   => $reason,
				'processed_at' => current_time( 'mysql' ),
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
				'processed_at' => current_time( 'mysql' ),
			],
			[ 'id' => $id ],
			[ '%s', '%s', '%s' ],
			[ '%d' ]
		);
	}

	private static function reset_stuck(): void {
		global $wpdb;
		$table    = self::table();
		$threshold = gmdate( 'Y-m-d H:i:s', time() - self::PROCESSING_TIMEOUT - (int) ( get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS ) );
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET status = 'pending' WHERE status = 'processing' AND processed_at < %s",
			$threshold
		) );
	}

	/**
	 * @return array<string,int> Keyed by status, value is count.
	 */
	public static function stats(): array {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status", ARRAY_A );
		$out   = [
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
		$table = self::table();
		if ( $status ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d", $status, $limit ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
		}
		return is_array( $rows ) ? $rows : [];
	}

	public static function total_savings(): int {
		global $wpdb;
		$table = self::table();
		$val   = (int) $wpdb->get_var( "SELECT COALESCE(SUM(GREATEST(size_before - size_after, 0)), 0) FROM {$table} WHERE status = 'done'" );
		return $val;
	}

	public static function clear_done(): int {
		global $wpdb;
		return (int) $wpdb->query( "DELETE FROM " . self::table() . " WHERE status IN ('done','skipped')" );
	}

	public static function retry_failed(): int {
		global $wpdb;
		return (int) $wpdb->query(
			"UPDATE " . self::table() . " SET status = 'pending', attempts = 0, last_error = NULL WHERE status = 'failed'"
		);
	}

	public static function reset_all(): int {
		global $wpdb;
		return (int) $wpdb->query( "TRUNCATE TABLE " . self::table() );
	}
}
