<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The log is a table of its own, core has no functions for it.

final class Jaksar_Converter_Logger {

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'jaksar_converter_log';
	}

	public static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			level VARCHAR(16) NOT NULL DEFAULT 'error',
			source_path VARCHAR(512) NOT NULL DEFAULT '',
			target_format VARCHAR(8) NOT NULL DEFAULT '',
			message TEXT NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_created (created_at)
		) {$charset};";

		dbDelta( $sql );
	}

	public static function log( string $level, string $message, string $source = '', string $format = '' ): void {
		if ( ! Jaksar_Converter_Settings::get( 'log_enabled' ) ) {
			return;
		}
		global $wpdb;
		$wpdb->insert(
			self::table(),
			[
				'level'         => substr( $level, 0, 16 ),
				'source_path'   => substr( $source, 0, 512 ),
				'target_format' => substr( $format, 0, 8 ),
				'message'       => $message,
				'created_at'    => current_time( 'mysql' ),
			],
			[ '%s', '%s', '%s', '%s', '%s' ]
		);
		self::rotate();
	}

	public static function error( string $message, string $source = '', string $format = '' ): void {
		self::log( 'error', $message, $source, $format );
	}

	public static function info( string $message, string $source = '', string $format = '' ): void {
		self::log( 'info', $message, $source, $format );
	}

	/**
	 * Keep table under configured max rows by deleting oldest entries.
	 */
	private static function rotate(): void {
		global $wpdb;
		$max   = (int) Jaksar_Converter_Settings::get( 'log_max_rows' );
		if ( $max < 10 ) {
			return;
		}
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}jaksar_converter_log" );
		if ( $count <= $max ) {
			return;
		}
		$delete = $count - $max;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}jaksar_converter_log ORDER BY id ASC LIMIT %d", $delete ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent( int $limit = 100 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}jaksar_converter_log ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : [];
	}

	public static function clear(): void {
		global $wpdb;
		$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}jaksar_converter_log" );
	}
}
