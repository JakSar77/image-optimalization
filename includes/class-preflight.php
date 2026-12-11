<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Two jobs:
 *  1. Server capability probe (GD/Imagick, WebP/AVIF support) — runs on activation, result cached.
 *  2. Per-image check — estimate decoded memory before touching the file, so big images don't crash PHP, and leave
 *     alone what a copy could not look like.
 */
final class Jaksar_Converter_Preflight {

	private const CAPS_OPTION = 'jaksar_converter_capabilities';

	/**
	 * @return array<string,mixed>
	 */
	public static function capabilities( bool $refresh = false ): array {
		if ( ! $refresh ) {
			$cached = get_site_option( self::CAPS_OPTION );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$caps = [
			'php_version'     => PHP_VERSION,
			'gd'              => false,
			'gd_webp'         => false,
			'gd_avif'         => false,
			'imagick'         => false,
			'imagick_webp'    => false,
			'imagick_avif'    => false,
			'memory_limit'    => self::memory_limit_bytes(),
			'max_execution'   => (int) ini_get( 'max_execution_time' ),
			'detected_at'     => current_time( 'mysql' ),
		];

		if ( extension_loaded( 'gd' ) && function_exists( 'gd_info' ) ) {
			$caps['gd']      = true;
			$info            = gd_info();
			// Header-level support — function exists and gd_info claims the build supports it.
			// But on some Linux PHP builds (e.g. Debian php8.5), `AVIF Support: true` is reported
			// even though the runtime AV1 codec backend (aom/rav1e/svt-av1) is missing, and every
			// imageavif() call fails with "No codec available". So we also run a tiny real encode
			// and only report true if that succeeds.
			$caps['gd_webp'] = ! empty( $info['WebP Support'] ) && function_exists( 'imagewebp' ) && self::probe_gd_encode( 'webp' );
			$caps['gd_avif'] = ! empty( $info['AVIF Support'] ) && function_exists( 'imageavif' ) && self::probe_gd_encode( 'avif' );
		}

		if ( extension_loaded( 'imagick' ) && class_exists( 'Imagick' ) ) {
			$caps['imagick'] = true;
			try {
				$formats = ( new Imagick() )->queryFormats();
				$caps['imagick_webp'] = in_array( 'WEBP', $formats, true ) && self::probe_imagick_encode( 'WEBP' );
				$caps['imagick_avif'] = in_array( 'AVIF', $formats, true ) && self::probe_imagick_encode( 'AVIF' );
			} catch ( \Throwable $e ) {
				// leave webp/avif false
			}
		}

		update_site_option( self::CAPS_OPTION, $caps );
		return $caps;
	}

	public static function can_produce( string $format ): bool {
		$caps = self::capabilities();
		if ( $format === 'webp' ) {
			return $caps['gd_webp'] || $caps['imagick_webp'];
		}
		if ( $format === 'avif' ) {
			return $caps['gd_avif'] || $caps['imagick_avif'];
		}
		return false;
	}

	/**
	 * Refused is an image no copy could look like. The profile is the one a copy has to carry.
	 *
	 * @return array{ok:bool,reason:string,est_memory:int,refused:bool,profile:string}
	 */
	public static function check_image( string $path ): array {
		$verdict = [
			'ok'         => false,
			'reason'     => '',
			'est_memory' => 0,
			'refused'    => false,
			'profile'    => '',
		];

		if ( ! is_file( $path ) ) {
			return array_merge( $verdict, [ 'reason' => 'file not found' ] );
		}

		$info    = @getimagesize( $path );
		$profile = Jaksar_Converter_Color_Profile::of( $path );
		$refusal = self::refusal( $path, is_array( $info ) ? $info : [], $profile );

		// Comes first: whatever else there is to say about the image, a copy that looks different must not stay.
		if ( '' !== $refusal ) {
			return array_merge( $verdict, [ 'reason' => $refusal, 'refused' => true ] );
		}

		if ( ! Jaksar_Converter_Color_Profile::is_expendable( $profile ) ) {
			$verdict['profile'] = $profile;
		}

		$size_mb      = filesize( $path ) / 1048576;
		$max_source   = (int) Jaksar_Converter_Settings::get( 'max_source_mb' );
		$force_large  = (bool) Jaksar_Converter_Settings::get( 'force_large' );
		if ( ! $force_large && $size_mb > $max_source ) {
			return array_merge( $verdict, [ 'reason' => sprintf( 'source file is %.1f MB, limit is %d MB', $size_mb, $max_source ) ] );
		}

		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) ) {
			return array_merge( $verdict, [ 'reason' => 'could not read image dimensions' ] );
		}

		$width    = (int) $info[0];
		$height   = (int) $info[1];
		$channels = isset( $info['channels'] ) ? (int) $info['channels'] : 4;
		$bits     = isset( $info['bits'] ) ? (int) $info['bits'] : 8;

		// Rule of thumb: decoded pixel buffer ≈ w * h * channels * (bits/8), then ~1.8× overhead for GD internals.
		$est_bytes = (int) ( $width * $height * max( 1, $channels ) * max( 1, $bits / 8 ) * 1.8 );

		$verdict['est_memory'] = $est_bytes;

		$memory_limit = self::memory_limit_bytes();
		if ( ! $force_large && $memory_limit > 0 ) {
			$available = $memory_limit - memory_get_usage( true );
			if ( $est_bytes > $available ) {
				$verdict['reason'] = sprintf(
					'estimated decode needs %.1f MB, only %.1f MB available (memory_limit %s)',
					$est_bytes / 1048576,
					max( 0, $available ) / 1048576,
					size_format( $memory_limit )
				);

				return $verdict;
			}
		}

		$verdict['ok'] = true;

		return $verdict;
	}

	/**
	 * Why no copy of the image could look like it, or an empty string.
	 *
	 * @param array<int|string,mixed> $info What getimagesize() says about it.
	 */
	private static function refusal( string $path, array $info, string $profile ): string {
		if ( Jaksar_Converter_Animation::is_animated( $path ) ) {
			return 'animated image, a copy would stand still';
		}

		if ( IMAGETYPE_JPEG === ( $info[2] ?? 0 ) && 4 === ( $info['channels'] ?? 0 ) ) {
			return 'CMYK image, the colours of a copy would change';
		}

		if ( ! Jaksar_Converter_Color_Profile::is_expendable( $profile ) && ! Jaksar_Converter_Color_Profile::is_portable( $profile ) ) {
			return 'the colour profile of this image does not fit into a copy, its colours would change';
		}

		return '';
	}

	/**
	 * Try encoding a 1×1 in-memory image to the given format. Returns true only if
	 * the encoder really produced non-zero output. Errors/warnings are swallowed.
	 */
	private static function probe_gd_encode( string $format ): bool {
		try {
			$img = imagecreatetruecolor( 1, 1 );
			if ( ! $img ) {
				return false;
			}
			$ok    = false;
			$bytes = '';
			// Encoded into the output buffer, not into a file: the probe writes nothing to disk.
			ob_start();
			try {
				$ok = ( 'webp' === $format ) ? @imagewebp( $img, null, 80 ) : @imageavif( $img, null, 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A missing codec is the answer, not an error to print.
			} finally {
				$bytes = (string) ob_get_clean();
				// Newer versions free it on their own, and PHP 8.5 reports the function as deprecated.
				if ( PHP_VERSION_ID < 80000 ) {
					imagedestroy( $img );
				}
			}
			return $ok && strlen( $bytes ) > 0;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function probe_imagick_encode( string $format ): bool {
		try {
			$im = new \Imagick();
			$im->newImage( 1, 1, new \ImagickPixel( 'white' ) );
			$im->setImageFormat( $format );
			$blob = @$im->getImageBlob();
			$im->clear();
			$im->destroy();
			return is_string( $blob ) && strlen( $blob ) > 0;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	public static function memory_limit_bytes(): int {
		$raw = ini_get( 'memory_limit' );
		if ( $raw === false || $raw === '' || $raw === '-1' ) {
			return 0;
		}
		return wp_convert_hr_to_bytes( $raw );
	}
}
