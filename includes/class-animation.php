<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Reads a few bytes of a local image, and WP_Filesystem can only read whole files.

/**
 * Tells moving GIF and PNG images from still ones.
 *
 * GD and Imagick would turn them into a still picture. Only the structure of the file is read for that, never its pixels,
 * and the content decides, because file extensions lie.
 */
final class Jaksar_Converter_Animation {

	private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

	public static function is_animated( string $file ): bool {
		$handle = is_file( $file ) ? @fopen( $file, 'rb' ) : false;

		if ( false === $handle ) {
			return false;
		}

		$start    = (string) fread( $handle, 8 );
		$animated = false;

		if ( self::PNG_SIGNATURE === $start ) {
			$animated = self::is_animated_png( $handle );
		} elseif ( 1 === preg_match( '/^GIF8[79]a/', $start ) ) {
			$animated = self::is_animated_gif( $handle );
		}

		fclose( $handle );

		return $animated;
	}

	/**
	 * A row of chunks: length, type, data, checksum. "acTL" announces an animation and has to come before the pixels.
	 *
	 * @param resource $handle Open file.
	 */
	private static function is_animated_png( $handle ): bool {
		$position = strlen( self::PNG_SIGNATURE );

		while ( 0 === fseek( $handle, $position ) ) {
			$head = (string) fread( $handle, 8 );
			$type = substr( $head, 4 );

			if ( 8 !== strlen( $head ) || 'IDAT' === $type || 'IEND' === $type ) {
				return false;
			}

			if ( 'acTL' === $type ) {
				return true;
			}

			$length = unpack( 'N', $head )[1];

			// The format allows 31 bits. With 32 bit PHP, more would be negative and lead back to where we have been.
			if ( $length < 0 || $length > 0x7FFFFFFF - 12 - $position ) {
				return false;
			}

			$position += 12 + $length;
		}

		return false;
	}

	/**
	 * A header, then blocks: "!" is an extension, "," a frame, anything else the end. Two frames make an animation.
	 *
	 * @param resource $handle Open file.
	 */
	private static function is_animated_gif( $handle ): bool {
		fseek( $handle, 6 );

		$screen = (string) fread( $handle, 7 );
		$frames = 0;

		if ( 7 !== strlen( $screen ) ) {
			return false;
		}

		self::skip_color_table( $handle, $screen[4] );

		while ( true ) {
			$block = fread( $handle, 1 );

			if ( ',' === $block ) {
				$frame = (string) fread( $handle, 9 );

				if ( ++$frames > 1 ) {
					return true;
				}

				if ( 9 !== strlen( $frame ) ) {
					return false;
				}

				self::skip_color_table( $handle, $frame[8] );
			} elseif ( '!' !== $block ) {
				return false;
			}

			// The width of the codes of a frame, or the kind of an extension.
			fseek( $handle, 1, SEEK_CUR );

			// The data comes in pieces, each of them with its length in front. A length of 0 ends it.
			do {
				$length = (string) fread( $handle, 1 );

				if ( '' === $length ) {
					return false;
				}

				fseek( $handle, ord( $length ), SEEK_CUR );
			} while ( "\0" !== $length );
		}
	}

	/**
	 * @param resource $handle Open file.
	 * @param string   $flags  Byte that says whether there is a table and how many colours it has.
	 */
	private static function skip_color_table( $handle, string $flags ): void {
		$flags = ord( $flags );

		if ( 0 !== ( $flags & 0x80 ) ) {
			fseek( $handle, 3 << ( ( $flags & 7 ) + 1 ), SEEK_CUR );
		}
	}
}
