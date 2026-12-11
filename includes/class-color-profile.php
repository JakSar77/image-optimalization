<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Reads a few bytes of a local image, and WP_Filesystem can only read whole files.

/**
 * The colour profile (ICC) embedded in an image.
 *
 * It says which colours the numbers of the pixels stand for. Browsers take an image without one for sRGB, so a copy may
 * leave out an sRGB profile, but without any other one its colours would change.
 */
final class Jaksar_Converter_Color_Profile {

	/** Larger than any real profile. Stops a small compressed chunk from filling the memory. */
	private const MAX_BYTES = 8388608;

	/** More than any real JPEG has in front of its pixels. */
	private const MAX_SEGMENTS = 10000;

	/** Stands for a profile that is there but cannot be read. */
	private const UNREADABLE = '?';

	/** Red, green and blue of sRGB as a profile states them. */
	private const SRGB_PRIMARIES = [
		'r' => [ 0.4361, 0.2225, 0.0139 ],
		'g' => [ 0.3851, 0.7169, 0.0971 ],
		'b' => [ 0.1431, 0.0606, 0.7141 ],
	];

	/**
	 * Profile of a JPEG or PNG file. Empty if it has none; browsers ignore those of GIF files.
	 */
	public static function of( string $file ): string {
		$handle = is_file( $file ) ? @fopen( $file, 'rb' ) : false;

		if ( false === $handle ) {
			return '';
		}

		$start   = (string) fread( $handle, 8 );
		$profile = '';

		if ( "\x89PNG\r\n\x1a\n" === $start ) {
			$profile = self::from_png( $handle );
		} elseif ( 0 === strpos( $start, "\xFF\xD8\xFF" ) ) {
			$profile = self::from_jpeg( $handle );
		}

		fclose( $handle );

		return $profile;
	}

	/**
	 * Whether the colours stay the same without the profile.
	 */
	public static function is_expendable( string $profile ): bool {
		if ( '' === $profile ) {
			return true;
		}

		$tags  = self::tags( $profile );
		$space = substr( $profile, 16, 4 );

		// A profile with a table describes more than what is compared here.
		if ( isset( $tags['A2B0'] ) || isset( $tags['cicp'] ) ) {
			return false;
		}

		if ( 'GRAY' === $space ) {
			return self::is_srgb_curve( $tags['kTRC'] ?? '' );
		}

		foreach ( self::SRGB_PRIMARIES as $channel => $primary ) {
			if ( ! self::is_color( $tags[ $channel . 'XYZ' ] ?? '', $primary ) || ! self::is_srgb_curve( $tags[ $channel . 'TRC' ] ?? '' ) ) {
				return false;
			}
		}

		return 'RGB ' === $space;
	}

	/**
	 * Whether a WebP or AVIF file can hold the profile. Their pixels are RGB, so one for grey or CMYK does not fit.
	 */
	public static function is_portable( string $profile ): bool {
		return 'RGB ' === substr( $profile, 16, 4 );
	}

	/**
	 * Whether a converted file really contains the profile: some builds of ImageMagick lose it without a word.
	 *
	 * Both formats store it unchanged and in front of the pixels.
	 */
	public static function is_in( string $file, string $profile ): bool {
		$start = (string) @file_get_contents( $file, false, null, 0, strlen( $profile ) + 65536 );

		return false !== strpos( $start, $profile );
	}

	/**
	 * The profile is cut into numbered pieces, because a segment holds no more than 64 KB.
	 *
	 * Read the way browsers read it, or a copy could end up with another profile than the one they use for the image.
	 *
	 * @param resource $handle Open file.
	 */
	private static function from_jpeg( $handle ): string {
		$position = 2;
		$pieces   = [];
		$total    = null;

		for ( $i = 0; 0 === fseek( $handle, $position ); $i++ ) {
			// Browsers would read on. A profile that may be there is not the same as none: the image is left alone.
			if ( $i >= self::MAX_SEGMENTS ) {
				return self::UNREADABLE;
			}

			$head = (string) fread( $handle, 4 );

			if ( 4 !== strlen( $head ) ) {
				break;
			}

			// Segments start with FF and a type. Decoders skip whatever stands in between, up to the next FF.
			if ( "\xFF" !== $head[0] ) {
				$position = self::find_byte( $handle, $position, true );

				if ( null === $position ) {
					break;
				}

				continue;
			}

			// FF may be repeated as a filler, any number of times. The last one counts.
			if ( "\xFF" === $head[1] ) {
				$type = self::find_byte( $handle, $position + 1, false );

				if ( null === $type ) {
					break;
				}

				$position = $type - 1;
				continue;
			}

			// The pixels follow after type DA, D9 is the end.
			if ( "\xDA" === $head[1] || "\xD9" === $head[1] ) {
				break;
			}

			// A few types consist of nothing but these two bytes, and decoders pass over FF 00 as well.
			if ( "\x00" === $head[1] || "\x01" === $head[1] || ( $head[1] >= "\xD0" && $head[1] <= "\xD8" ) ) {
				$position += 2;
				continue;
			}

			$length = unpack( 'n', $head, 2 )[1];

			// The length cannot be right. Decoders go on right after it.
			if ( $length < 2 ) {
				$position += 4;
				continue;
			}

			if ( "\xE2" === $head[1] && $length > 16 ) {
				$data = (string) fread( $handle, $length - 2 );

				if ( 0 === strpos( $data, "ICC_PROFILE\0" ) && strlen( $data ) === $length - 2 ) {
					$number = ord( $data[12] );
					$count  = ord( $data[13] );

					// Browsers use no profile at all when a piece cannot be numbered, so with a count of 0 as well, or
					// when the pieces contradict each other.
					if ( 0 === $number || $number > $count || ( null !== $total && $count !== $total ) || isset( $pieces[ $number ] ) ) {
						return '';
					}

					$total             = $count;
					$pieces[ $number ] = substr( $data, 14 );
				}
			}

			$position += 2 + $length;
		}

		ksort( $pieces );

		// Nor when a piece is missing.
		return null !== $total && range( 1, $total ) === array_keys( $pieces ) ? implode( '', $pieces ) : '';
	}

	/**
	 * Position of the first byte from $position on that is FF, or that is not, however far away it is. Null at the end
	 * of the file.
	 *
	 * @param resource $handle Open file.
	 */
	private static function find_byte( $handle, int $position, bool $ff ): ?int {
		while ( 0 === fseek( $handle, $position ) ) {
			$chunk = (string) fread( $handle, 65536 );

			if ( '' === $chunk ) {
				return null;
			}

			$run = $ff ? strcspn( $chunk, "\xFF" ) : strspn( $chunk, "\xFF" );

			if ( $run < strlen( $chunk ) ) {
				return $position + $run;
			}

			$position += strlen( $chunk );
		}

		return null;
	}

	/**
	 * The profile is compressed in the chunk "iCCP", which has to come before the pixels.
	 *
	 * @param resource $handle Open file.
	 */
	private static function from_png( $handle ): string {
		$position = 8;

		while ( 0 === fseek( $handle, $position ) ) {
			$head = (string) fread( $handle, 8 );
			$type = substr( $head, 4 );

			if ( 8 !== strlen( $head ) || 'IDAT' === $type || 'IEND' === $type ) {
				break;
			}

			$length = unpack( 'N', $head )[1];

			// The format allows 31 bits. With 32 bit PHP, more would be negative and lead back to where we have been.
			if ( $length < 0 || $length > 0x7FFFFFFF - 12 - $position ) {
				break;
			}

			if ( 'iCCP' === $type ) {
				return $length > self::MAX_BYTES ? self::UNREADABLE : self::inflate( (string) stream_get_contents( $handle, $length ) );
			}

			$position += 12 + $length;
		}

		return '';
	}

	/** A name, a zero byte, the method of compression, then the compressed profile. */
	private static function inflate( string $chunk ): string {
		$name    = strpos( $chunk, "\0" );
		$profile = false;

		if ( false !== $name && function_exists( 'gzuncompress' ) ) {
			$profile = @gzuncompress( (string) substr( $chunk, $name + 2 ), self::MAX_BYTES );
		}

		return is_string( $profile ) && '' !== $profile ? $profile : self::UNREADABLE;
	}

	/**
	 * The parts of a profile: after a header of 128 bytes comes a list of names, offsets and lengths.
	 *
	 * @return array<string, string>
	 */
	private static function tags( string $profile ): array {
		$tags = [];

		if ( strlen( $profile ) < 132 ) {
			return $tags;
		}

		$count = min( 100, unpack( 'N', $profile, 128 )[1] );

		for ( $i = 0; $i < $count && 144 + 12 * $i <= strlen( $profile ); $i++ ) {
			$entry = unpack( 'a4name/Noffset/Nlength', $profile, 132 + 12 * $i );

			if ( $entry['offset'] >= 0 && $entry['length'] >= 0 && $entry['offset'] + $entry['length'] <= strlen( $profile ) ) {
				$tags[ $entry['name'] ] = (string) substr( $profile, $entry['offset'], $entry['length'] );
			}
		}

		return $tags;
	}

	/**
	 * @param string  $tag      Type, four zero bytes, then three numbers.
	 * @param float[] $expected
	 */
	private static function is_color( string $tag, array $expected ): bool {
		if ( strlen( $tag ) < 20 || 'XYZ ' !== substr( $tag, 0, 4 ) ) {
			return false;
		}

		foreach ( $expected as $i => $number ) {
			if ( abs( self::fixed( $tag, 8 + 4 * $i ) - $number ) > 0.003 ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a curve is the one of sRGB, give or take less than a difference anybody could see.
	 *
	 * Gamma 2.2 is close to it, but in the shadows it is not close enough.
	 */
	private static function is_srgb_curve( string $tag ): bool {
		foreach ( [ 0.02, 0.1, 0.25, 0.5, 0.75, 0.9 ] as $x ) {
			$expected = $x <= 0.04045 ? $x / 12.92 : ( ( $x + 0.055 ) / 1.055 ) ** 2.4;

			if ( abs( self::curve( $tag, $x ) - $expected ) > 0.004 ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Value of a curve, which is a table of points or a formula. -1 for anything else.
	 */
	private static function curve( string $tag, float $x ): float {
		if ( strlen( $tag ) < 14 ) {
			return -1.0;
		}

		$type = substr( $tag, 0, 4 );

		if ( 'curv' === $type ) {
			$last = unpack( 'N', $tag, 8 )[1] - 1;

			if ( $last < 1 || strlen( $tag ) < 14 + 2 * $last ) {
				return -1.0;
			}

			$index  = min( $last - 1, (int) floor( $x * $last ) );
			$points = array_values( unpack( 'n2', $tag, 12 + 2 * $index ) );

			return ( $points[0] + ( $points[1] - $points[0] ) * ( $x * $last - $index ) ) / 65535;
		}

		// Five kinds of formulas, with 1, 3, 4, 5 or all 7 of the numbers g, a, b, c, d, e and f.
		$count = 'para' === $type ? [ 1, 3, 4, 5, 7 ][ unpack( 'n', $tag, 8 )[1] ] ?? 0 : 0;

		if ( 0 === $count || strlen( $tag ) < 12 + 4 * $count ) {
			return -1.0;
		}

		$p = [];

		for ( $i = 0; $i < $count; $i++ ) {
			$p[] = self::fixed( $tag, 12 + 4 * $i );
		}

		// Each is a special case of the last one: from x = d on (ax + b)^g + e, below that cx + f.
		if ( 1 === $count ) {
			list( $g, $a, $b, $c, $d, $e, $f ) = [ $p[0], 1.0, 0.0, 0.0, 0.0, 0.0, 0.0 ];
		} elseif ( $count < 5 ) {
			if ( 0.0 === $p[1] ) {
				return -1.0;
			}

			// The second and third kind start where ax + b reaches 0. Below, the third one stays at its c.
			$offset = $p[3] ?? 0.0;

			list( $g, $a, $b, $c, $d, $e, $f ) = [ $p[0], $p[1], $p[2], 0.0, -$p[2] / $p[1], $offset, $offset ];
		} else {
			list( $g, $a, $b, $c, $d, $e, $f ) = array_pad( $p, 7, 0.0 );
		}

		if ( $x < $d ) {
			return $c * $x + $f;
		}

		$base = $a * $x + $b;

		return ( $base > 0 ? $base ** $g : 0.0 ) + $e;
	}

	/** A signed number with 16 bits after the point. */
	private static function fixed( string $data, int $offset ): float {
		$number = unpack( 'N', $data, $offset )[1];

		return ( $number >= 0x80000000 ? $number - 0x100000000 : $number ) / 65536;
	}
}
