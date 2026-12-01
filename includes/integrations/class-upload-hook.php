<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Enqueue newly uploaded attachments (+ their generated sizes) for async conversion.
 * We do NOT convert during the upload request — that would make the admin feel slow
 * and can time out on big originals. Instead we schedule a single cron tick that
 * processes pending rows in the background.
 */
final class Image_Optim_Upload_Hook {

	public const CRON_HOOK = 'image_optim_cron_tick';

	public static function register(): void {
		// Late, so that sizes other plugins add to the metadata are converted as well.
		add_filter( 'wp_update_attachment_metadata', [ __CLASS__, 'on_metadata' ], 1000, 2 );
		add_action( self::CRON_HOOK, [ __CLASS__, 'cron_tick' ] );
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public static function on_metadata( $data, int $attachment_id ) {
		if ( ! Image_Optim_Settings::get( 'upload_convert' ) ) {
			return $data;
		}
		if ( ! is_array( $data ) || empty( $data['file'] ) ) {
			return $data;
		}

		$upload  = wp_upload_dir();
		$basedir = trailingslashit( $upload['basedir'] );
		$allowed = (array) Image_Optim_Settings::get( 'extensions' );
		$formats = (array) Image_Optim_Settings::get( 'formats' );

		$paths   = [ $basedir . $data['file'] ];
		if ( ! empty( $data['sizes'] ) && is_array( $data['sizes'] ) ) {
			$size_dir = $basedir . trailingslashit( dirname( $data['file'] ) );
			foreach ( $data['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$paths[] = $size_dir . $size['file'];
				}
			}
		}
		$paths = array_unique( $paths );

		foreach ( $paths as $path ) {
			$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, $allowed, true ) ) {
				continue;
			}
			foreach ( $formats as $format ) {
				Image_Optim_Queue::enqueue( $path, $format, $attachment_id, 5 );
			}
		}

		// Nudge a cron tick soon (but not immediately — keep the upload request snappy).
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::CRON_HOOK );
		}

		return $data;
	}

	/**
	 * Background worker: process a small batch per tick, then reschedule if more work remains.
	 * Each cron request gets its own PHP runtime, so a crash on one image doesn't poison the rest.
	 */
	public static function cron_tick(): void {
		$budget_start = microtime( true );
		$max_seconds  = 25; // keep well under typical PHP max_execution_time
		$processed    = 0;

		while ( ( microtime( true ) - $budget_start ) < $max_seconds ) {
			$row = Image_Optim_Queue::claim_next();
			if ( ! $row ) {
				return; // idle
			}
			try {
				self::process_row( (int) $row['id'], (string) $row['source_path'], (string) $row['target_format'], (int) $row['attempts'] );
			} catch ( \Throwable $e ) {
				Image_Optim_Queue::mark_failed( (int) $row['id'], 'cron uncaught: ' . $e->getMessage(), (int) $row['attempts'] );
				Image_Optim_Logger::error( 'cron uncaught: ' . $e->getMessage(), (string) $row['source_path'], (string) $row['target_format'] );
			}
			$processed++;
		}

		// Still more work? Reschedule another tick in ~1 minute so we keep chewing through the queue.
		$stats = Image_Optim_Queue::stats();
		if ( $stats[ Image_Optim_Queue::STATUS_PENDING ] > 0 ) {
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + 60, self::CRON_HOOK );
			}
		}
	}

	private static function process_row( int $id, string $path, string $format, int $attempts ): void {
		$check = Image_Optim_Preflight::check_image( $path );
		if ( ! $check['ok'] ) {
			Image_Optim_Queue::mark_skipped( $id, $check['reason'] );
			Image_Optim_Logger::info( 'skip: ' . $check['reason'], $path, $format );
			return;
		}

		Image_Optim_Conversion::extend_limits();

		$converter = self::pick_converter( $format );
		if ( ! $converter ) {
			Image_Optim_Queue::mark_failed( $id, "no converter supports {$format}", Image_Optim_Queue::MAX_ATTEMPTS );
			return;
		}

		$quality = $format === 'webp'
			? (int) Image_Optim_Settings::get( 'webp_quality' )
			: (int) Image_Optim_Settings::get( 'avif_quality' );
		$quality = (int) apply_filters( 'image_optim_quality', $quality, $format, $path );

		$result = $converter->convert( $path, $format, $quality );

		if ( ! $result->success ) {
			if ( $result->skipped_reason !== null ) {
				Image_Optim_Queue::mark_skipped( $id, $result->skipped_reason );
				return;
			}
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
