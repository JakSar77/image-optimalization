<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Enqueue newly uploaded attachments (+ their generated sizes) for async conversion.
 * We do NOT convert during the upload request — that would make the admin feel slow
 * and can time out on big originals. Instead the background is woken up soon after.
 */
final class Jaksar_Converter_Upload_Hook {

	public static function register(): void {
		// Late, so that sizes other plugins add to the metadata are converted as well.
		add_filter( 'wp_update_attachment_metadata', [ __CLASS__, 'on_metadata' ], 1000, 2 );
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public static function on_metadata( $data, int $attachment_id ) {
		if ( ! Jaksar_Converter_Settings::get( 'upload_convert' ) ) {
			return $data;
		}
		if ( ! is_array( $data ) || empty( $data['file'] ) ) {
			return $data;
		}

		$upload  = wp_upload_dir();
		$basedir = trailingslashit( $upload['basedir'] );
		$allowed = (array) Jaksar_Converter_Settings::get( 'extensions' );
		$formats = Jaksar_Converter_Settings::formats();

		$paths   = [ $basedir . $data['file'] ];
		if ( ! empty( $data['sizes'] ) && is_array( $data['sizes'] ) ) {
			$size_dir = $basedir . trailingslashit( dirname( $data['file'] ) );
			foreach ( $data['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$paths[] = $size_dir . $size['file'];
				}
			}
		}
		$paths  = array_unique( $paths );
		$queued = 0;

		foreach ( $paths as $path ) {
			$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, $allowed, true ) ) {
				continue;
			}
			foreach ( $formats as $format ) {
				// 0: the file lies outside the uploads folder (a plugin has stored it elsewhere), and the queue does not take it.
				if ( Jaksar_Converter_Queue::enqueue( $path, $format, $attachment_id, 5 ) > 0 ) {
					++$queued;
				}
			}
		}

		// Soon, but not immediately — keep the upload request snappy. Nothing to wake for when nothing was queued.
		if ( $queued > 0 ) {
			Jaksar_Converter_Background::wake( 30 );
		}

		return $data;
	}
}
