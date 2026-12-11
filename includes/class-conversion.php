<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Jaksar_Converter_Conversion {

	private const MEMORY_LIMIT = '1024M';

	private const SECONDS_PER_IMAGE = 120;

	/**
	 * Works off a row of the queue, the same way in every worker.
	 *
	 * @param array<string,mixed> $row                 Row the worker has claimed.
	 * @param bool                $may_delete_original False when the caller converts the other formats of the image
	 *                                                 right after this one, and decides about the original itself.
	 * @return string What became of it: "done", "skipped" or "failed".
	 */
	public static function process( array $row, bool $may_delete_original = true ): string {
		$id     = (int) $row['id'];
		$path   = (string) $row['source_path'];
		$format = (string) $row['target_format'];

		try {
			$result = self::convert( $path, $format );
		} catch ( Throwable $problem ) {
			// Other plugins take part in a conversion. Whatever they throw must not end the whole run.
			$result = Jaksar_Converter_Converter_Result::fail( 'uncaught: ' . $problem->getMessage() );
		}

		if ( $result->success ) {
			Jaksar_Converter_Queue::mark_done( $id, $result->size_before, $result->size_after );

			// Here, so that WP-Cron and WP-CLI keep to the setting as well, not only the Bulk Convert tab.
			if ( $may_delete_original ) {
				self::delete_original_if_wanted( $path, (int) ( $row['attachment_id'] ?? 0 ) );
			}

			return 'done';
		}

		if ( null !== $result->skipped_reason ) {
			if ( $result->refused ) {
				Jaksar_Converter_Variants::delete_for_rebuild( $path, [ $format ] );
			}

			Jaksar_Converter_Queue::mark_skipped( $id, $result->skipped_reason );

			return 'skipped';
		}

		Jaksar_Converter_Queue::mark_failed( $id, (string) $result->error, $result->final ? Jaksar_Converter_Queue::MAX_ATTEMPTS : (int) $row['attempts'] );
		Jaksar_Converter_Logger::error( (string) $result->error, $path, $format );

		return 'failed';
	}

	private static function convert( string $path, string $format ): Jaksar_Converter_Converter_Result {
		// Before anything reads the file. A row that an earlier version queued for a theme or plugin folder ends here:
		// skipped, not refused, which would delete the variants that are there.
		if ( ! Jaksar_Converter_Folders::contains( $path ) ) {
			return Jaksar_Converter_Converter_Result::skipped( 'outside the uploads folder; the plugin only converts images inside it' );
		}

		// An upload of its own has the name of the converted copy. It is left alone (see the attachment guard), which is
		// no failure of the conversion: a skip, so that the row is not tried again.
		if ( Jaksar_Converter_Attachment_Guard::is_attachment( Jaksar_Converter_Variants::path( $path, $format ) ) ) {
			return Jaksar_Converter_Converter_Result::skipped( 'an uploaded file already has the name of the converted copy' );
		}

		// First, so that the memory check counts with the room the conversion will have. Checked against the limit
		// from before, an image that fits once the limit is raised was skipped.
		self::extend_limits();

		$check = Jaksar_Converter_Preflight::check_image( $path );

		if ( ! $check['ok'] ) {
			Jaksar_Converter_Logger::info( 'skip: ' . $check['reason'], $path, $format );

			return $check['refused']
				? Jaksar_Converter_Converter_Result::refused( $check['reason'] )
				: Jaksar_Converter_Converter_Result::skipped( $check['reason'] );
		}

		$converter = self::pick_converter( $format );

		if ( null === $converter ) {
			return Jaksar_Converter_Converter_Result::fail( "no converter supports {$format}", true );
		}

		$quality = (int) Jaksar_Converter_Settings::get( 'webp' === $format ? 'webp_quality' : 'avif_quality' );
		$quality = (int) apply_filters( 'jaksar_converter_quality', $quality, $format, $path );

		do_action( 'jaksar_converter_before_convert', $path, $format );

		$result = $converter->convert( $path, $format, $quality, $check['profile'] );

		do_action( 'jaksar_converter_after_convert', $result, $path, $format );

		if ( $result->refused ) {
			Jaksar_Converter_Logger::info( 'skip: ' . $result->skipped_reason, $path, $format );

			// This converter cannot keep the profile, but an earlier conversion with another one may have. Its copy stays.
			if ( self::has_faithful_copy( $path, $format, $check['profile'] ) ) {
				return Jaksar_Converter_Converter_Result::skipped( $result->skipped_reason . '; the copy made before keeps the profile and stays' );
			}
		}

		$rejected = $result->success ? self::reject_if_not_smaller( $result ) : null;

		return null === $rejected ? $result : Jaksar_Converter_Converter_Result::skipped( $rejected );
	}

	/**
	 * Deletes the original when the settings ask for it and nothing needs it any more.
	 *
	 * @param string $path          Original.
	 * @param int    $attachment_id Attachment the file belongs to, 0 when none.
	 */
	public static function delete_original_if_wanted( string $path, int $attachment_id = 0 ): void {
		// Whatever a caller passes, a file outside the uploads folder is never deleted.
		if ( ! Jaksar_Converter_Settings::get( 'delete_originals' ) || ! Jaksar_Converter_Folders::contains( $path ) ) {
			return;
		}

		$formats = Jaksar_Converter_Settings::formats();

		// Only once the image can be served in every format the server writes without it. A file that is already there
		// does not count as long as its own conversion is not done: the image may have been replaced since. Nor may a
		// copy in a format the rules still serve, but the server can no longer write, show what the image used to be.
		if ( Jaksar_Converter_Variants::all_present( $path, $formats )
			&& Jaksar_Converter_Queue::is_finished( $path, $formats )
			&& ! Jaksar_Converter_Variants::any_unusable( $path, (array) Jaksar_Converter_Settings::get( 'formats' ) )
			&& ! self::sizes_still_coming( $path, $attachment_id ) ) {
			Jaksar_Converter_Variants::delete_original( $path );
		}
	}

	/**
	 * Whether WordPress may still make image sizes of a new upload from its files.
	 *
	 * WordPress saves the metadata of an upload before it makes the sizes, and makes the missing ones in another
	 * request when the first one broke off. A file deleted in between leaves those sizes out for good, without an
	 * error. The upload hook queues the files again with every save, so their conversion after the last one deletes
	 * them. An image uploaded long ago may lack sizes that were added later; its files go as before.
	 */
	private static function sizes_still_coming( string $path, int $attachment_id ): bool {
		$written = $attachment_id > 0 && is_file( $path ) ? filemtime( $path ) : false;

		if ( false === $written || $written < time() - HOUR_IN_SECONDS ) {
			return false;
		}

		if ( ! function_exists( 'wp_get_missing_image_subsizes' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$missing = wp_get_missing_image_subsizes( $attachment_id );

		if ( [] === $missing ) {
			return false;
		}

		// Only the sizes WordPress makes of an upload: plugins leave some out through this filter.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, applied as core applies it.
		$missing = apply_filters( 'intermediate_image_sizes_advanced', $missing, wp_get_attachment_metadata( $attachment_id ), $attachment_id );

		return is_array( $missing ) && [] !== $missing;
	}

	/**
	 * Whether the copy that is there already carries the profile and shows the image as it is now.
	 */
	private static function has_faithful_copy( string $path, string $format, string $profile ): bool {
		return '' !== $profile
			&& Jaksar_Converter_Variants::all_present( $path, [ $format ] )
			&& Jaksar_Converter_Color_Profile::is_in( Jaksar_Converter_Variants::path( $path, $format ), $profile );
	}

	/**
	 * Imagick copes better with big files, so it comes first unless the settings name the other one.
	 */
	private static function pick_converter( string $format ): ?Jaksar_Converter_Converter {
		$converters = [ new Jaksar_Converter_Imagick_Converter(), new Jaksar_Converter_GD_Converter() ];

		if ( 'gd' === Jaksar_Converter_Settings::get( 'method' ) ) {
			$converters = array_reverse( $converters );
		}

		foreach ( $converters as $converter ) {
			if ( $converter->supports( $format ) ) {
				return $converter;
			}
		}

		return null;
	}

	/**
	 * Gives the next conversion more room where the host allows it, and never less than it has.
	 */
	private static function extend_limits(): void {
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
	private static function reject_if_not_smaller( Jaksar_Converter_Converter_Result $result ): ?string {
		if ( $result->size_after < $result->size_before || ! Jaksar_Converter_Settings::get( 'skip_larger' ) ) {
			return null;
		}

		// The file may be gone already, or the converter never wrote one. It is the one the converter has just published,
		// so it lies inside the uploads folder; checked all the same, because this deletes.
		if ( null !== $result->output_path && is_file( $result->output_path ) && Jaksar_Converter_Folders::contains( $result->output_path ) ) {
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
		@ini_set( 'memory_limit', self::MEMORY_LIMIT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.memory_limit_Disallowed, Squiz.PHP.DiscouragedFunctions.Discouraged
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
		@set_time_limit( max( $current, self::SECONDS_PER_IMAGE ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
	}
}
