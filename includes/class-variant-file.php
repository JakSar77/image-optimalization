<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Reads a few bytes of a local image, and WP_Filesystem can only read whole files.

/**
 * Tells a complete WebP or AVIF file from one whose end is missing.
 *
 * Both formats state their length, so a few bytes show whether all of the file is there. That is no proof that it can
 * be decoded, but it catches what a killed conversion or a full disk leaves behind.
 */
final class Jaksar_Converter_Variant_File {

	public static function is_complete( string $file, string $format ): bool {
		clearstatcache( true, $file );

		$size   = is_file( $file ) ? (int) filesize( $file ) : 0;
		$handle = $size > 0 ? @fopen( $file, 'rb' ) : false;

		if ( false === $handle ) {
			return false;
		}

		$complete = 'webp' === $format ? self::is_complete_webp( $handle, $size ) : self::is_complete_avif( $handle, $size );
		fclose( $handle );

		return $complete;
	}

	/**
	 * A single chunk: "RIFF", the length of everything that follows, "WEBP".
	 *
	 * @param resource $handle Open file.
	 */
	private static function is_complete_webp( $handle, int $size ): bool {
		$head = (string) fread( $handle, 12 );

		if ( 12 !== strlen( $head ) || 'RIFF' !== substr( $head, 0, 4 ) || 'WEBP' !== substr( $head, 8 ) ) {
			return false;
		}

		return 8 + unpack( 'V', $head, 4 )[1] <= $size;
	}

	/**
	 * A row of boxes, each of them starting with its length and its type. The first one is always "ftyp", and a still
	 * image also has one with its description and one with its data.
	 *
	 * @param resource $handle Open file.
	 */
	private static function is_complete_avif( $handle, int $size ): bool {
		$position = 0;
		$types    = [];

		while ( $position < $size ) {
			$head = (string) stream_get_contents( $handle, 16, $position );

			if ( strlen( $head ) < 8 ) {
				return false;
			}

			$types[] = substr( $head, 4, 4 );
			$length  = unpack( 'N', $head )[1];

			// 0 stands for "up to the end of the file", 1 for a length of 64 bits after the type.
			if ( 0 === $length ) {
				$length = $size - $position;
			} elseif ( 1 === $length && 16 === strlen( $head ) ) {
				$parts  = unpack( 'N2', $head, 8 );
				$length = 0 === $parts[1] ? $parts[2] : 0;
			}

			if ( $length < 8 ) {
				return false;
			}

			$position += $length;
		}

		return $position === $size && 'ftyp' === $types[0] && [] === array_diff( [ 'meta', 'mdat' ], $types );
	}
}
