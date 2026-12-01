<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Image_Optim_Conversion {

	private const MEMORY_LIMIT = '1024M';

	private const SECONDS_PER_IMAGE = 120;

	/**
	 * Gives the next conversion more room where the host allows it, and never less than it has.
	 */
	public static function extend_limits(): void {
		// Without ini_get() the current limits are unknown, and a blind change could lower them.
		if ( ! function_exists( 'ini_get' ) ) {
			return;
		}

		self::raise_memory_limit();
		self::restart_time_limit();
	}

	/**
	 * Drops an output that saves nothing and returns the reason for the queue, or null if it is kept.
	 */
	public static function reject_if_not_smaller( Image_Optim_Converter_Result $result ): ?string {
		if ( $result->size_after < $result->size_before || ! Image_Optim_Settings::get( 'skip_larger' ) ) {
			return null;
		}

		// The file may be gone already, or the converter never wrote one.
		if ( null !== $result->output_path && is_file( $result->output_path ) ) {
			wp_delete_file( $result->output_path );
		}

		return sprintf( 'output (%d B) >= source (%d B)', $result->size_after, $result->size_before );
	}

	private static function raise_memory_limit(): void {
		if ( ! function_exists( 'ini_set' ) || ! wp_is_ini_value_changeable( 'memory_limit' ) ) {
			return;
		}

		$current = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		// -1 means unlimited, although as a number it looks like the lowest limit of all.
		if ( $current < 0 || $current >= wp_convert_hr_to_bytes( self::MEMORY_LIMIT ) ) {
			return;
		}

		// Silenced, because PHP 8.5 warns when the host caps the value with max_memory_limit.
		@ini_set( 'memory_limit', self::MEMORY_LIMIT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.memory_limit_Disallowed
	}

	private static function restart_time_limit(): void {
		if ( ! function_exists( 'set_time_limit' ) || ! wp_is_ini_value_changeable( 'max_execution_time' ) ) {
			return;
		}

		$current = (int) ini_get( 'max_execution_time' );

		// 0 (and -1 on some hosts) is unlimited, any number of seconds would only take time away.
		if ( $current <= 0 ) {
			return;
		}

		// Called every time, because it also restarts the clock. A longer limit must not be cut to ours.
		@set_time_limit( max( $current, self::SECONDS_PER_IMAGE ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
