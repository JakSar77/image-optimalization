<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Enqueue newly uploaded attachments (+ their generated sizes) for async conversion.
 * We do NOT convert during the upload request — that would make the admin feel slow
 * and can time out on big originals. Instead the background is woken up soon after.
 */
final class Lighter_Images_Upload_Hook {

	public static function register(): void {
		// Late, so that sizes other plugins add to the metadata are converted as well.
		add_filter( 'wp_update_attachment_metadata', [ __CLASS__, 'on_metadata' ], 1000, 2 );
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public static function on_metadata( $data, int $attachment_id ) {
		if ( ! Lighter_Images_Settings::get( 'upload_convert' ) ) {
			return $data;
		}
		if ( ! is_array( $data ) || empty( $data['file'] ) ) {
			return $data;
		}

		$upload  = wp_upload_dir();
		$basedir = trailingslashit( $upload['basedir'] );
		$allowed = (array) Lighter_Images_Settings::get( 'extensions' );
		$formats = Lighter_Images_Settings::formats();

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
				Lighter_Images_Queue::enqueue( $path, $format, $attachment_id, 5 );
			}
		}

		// Soon, but not immediately — keep the upload request snappy.
		Lighter_Images_Background::wake( 30 );

		return $data;
	}
}
