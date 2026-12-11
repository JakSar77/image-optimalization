<?php
/**
 * GD converter: writes a WebP or AVIF copy next to a JPEG, PNG or GIF file.
 *
 * @package Jaksar_Converter
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Jaksar_Converter_GD_Converter implements Jaksar_Converter_Converter {

	/** Keyed by detected content, because file extensions lie. */
	private const DECODERS = [
		IMAGETYPE_JPEG => 'imagecreatefromjpeg',
		IMAGETYPE_PNG  => 'imagecreatefrompng',
		IMAGETYPE_GIF  => 'imagecreatefromgif',
	];

	private const ENCODERS = [
		'webp' => 'imagewebp',
		'avif' => 'imageavif',
	];

	/** Warnings raised by PHP or GD during the current step. */
	private array $warnings = [];

	public function name(): string {
		return 'gd';
	}

	public function supports( string $format ): bool {
		if ( ! isset( self::ENCODERS[ $format ] ) ) {
			return false;
		}

		$caps = Jaksar_Converter_Preflight::capabilities();

		return true === ( $caps['gd'] ?? false ) && true === ( $caps[ 'gd_' . $format ] ?? false );
	}

	public function convert( string $source_path, string $format, int $quality, string $profile = '' ): Jaksar_Converter_Converter_Result {
		// GD knows pixels and nothing else.
		if ( '' !== $profile ) {
			return Jaksar_Converter_Converter_Result::refused( 'GD cannot keep the colour profile of this image, its colours would change' );
		}

		$image          = null;
		$this->warnings = [];

		// GD reports problems as warnings: collect them for the message instead of printing them.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		set_error_handler(
			function ( int $code, string $message ): bool {
				// A deprecation says nothing about the image.
				if ( 0 === ( $code & ( E_DEPRECATED | E_USER_DEPRECATED ) ) ) {
					$this->warnings[] = $message;
				}

				return true;
			}
		);

		try {
			$encoder = self::ENCODERS[ $format ] ?? '';

			if ( '' === $encoder || ! function_exists( $encoder ) ) {
				throw new RuntimeException( sprintf( 'this PHP cannot write the format "%s".', $format ) );
			}

			$bytes_before = Jaksar_Converter_Temp_File::bytes( $source_path );

			if ( $bytes_before < 1 || ! is_readable( $source_path ) ) {
				throw new RuntimeException( 'the source file is missing, empty or not readable.' );
			}

			$target = $source_path . '.' . $format;
			$temp   = Jaksar_Converter_Temp_File::create( dirname( $source_path ) );

			$this->decode( $image, $source_path );
			$this->prepare_alpha( $image );

			$bytes_after = $this->encode( $image, $encoder, $temp, $quality );

			if ( ! Jaksar_Converter_Temp_File::publish( $target ) ) {
				throw new RuntimeException( 'the finished file could not be moved into place' . $this->detail() );
			}

			return Jaksar_Converter_Converter_Result::ok( $target, $bytes_before, $bytes_after );
		} catch ( Throwable $error ) {
			// Some messages above went through esc_html() when thrown; the queue escapes them again on output.
			return Jaksar_Converter_Converter_Result::fail( 'GD: ' . wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) );
		} finally {
			Jaksar_Converter_Temp_File::discard();
			self::release( $image );
			restore_error_handler();
		}
	}

	/**
	 * Loads the source into $image. By reference, so that convert() can always free it.
	 *
	 * @param mixed $image GD image, a resource before PHP 8.
	 */
	private function decode( &$image, string $path ): void {
		$info    = getimagesize( $path );
		$type    = is_array( $info ) ? (int) $info[2] : 0;
		$decoder = self::DECODERS[ $type ] ?? '';

		if ( '' === $decoder ) {
			throw new RuntimeException( 'the source is not a JPEG, PNG or GIF image.' );
		}

		if ( ! function_exists( $decoder ) ) {
			throw new RuntimeException( esc_html( sprintf( 'this PHP cannot read the source, %s() is missing.', $decoder ) ) );
		}

		$this->warnings = [];
		$image          = $decoder( $path );

		if ( ! $image ) {
			throw new RuntimeException( esc_html( 'the source image could not be decoded' . $this->detail() ) );
		}

		// GD fills the missing part of a truncated JPEG with grey and still returns an image.
		if ( preg_grep( '/premature end/i', $this->warnings ) ) {
			throw new RuntimeException( esc_html( 'the source image is truncated' . $this->detail() ) );
		}

		// GD loads only the area of the first frame, browsers show it inside the whole canvas.
		if ( IMAGETYPE_GIF === $type && ( imagesx( $image ) !== $info[0] || imagesy( $image ) !== $info[1] ) ) {
			throw new RuntimeException( 'the first GIF frame does not cover the whole image.' );
		}

		// The copy carries no EXIF data, so the pixels themselves have to be upright.
		if ( IMAGETYPE_JPEG === $type && function_exists( 'exif_read_data' ) ) {
			$exif = exif_read_data( $path );
			$tag  = is_array( $exif ) ? ( $exif['Orientation'] ?? 1 ) : 1;

			self::make_upright( $image, is_numeric( $tag ) ? (int) $tag : 1 );
		}
	}

	/**
	 * Undoes the EXIF orientation. imagerotate() turns counter-clockwise.
	 *
	 * @param mixed $image GD image, a resource before PHP 8.
	 */
	private static function make_upright( &$image, int $orientation ): void {
		$angles = [
			5 => 270,
			6 => 270,
			7 => 90,
			8 => 90,
		];
		$flips  = [
			2 => IMG_FLIP_HORIZONTAL,
			3 => IMG_FLIP_BOTH,
			4 => IMG_FLIP_VERTICAL,
			5 => IMG_FLIP_HORIZONTAL,
			7 => IMG_FLIP_HORIZONTAL,
		];

		if ( isset( $angles[ $orientation ] ) ) {
			self::replace( $image, imagerotate( $image, $angles[ $orientation ], 0 ) );
		}

		if ( isset( $flips[ $orientation ] ) && ! imageflip( $image, $flips[ $orientation ] ) ) {
			throw new RuntimeException( 'the image could not be flipped.' );
		}
	}

	/**
	 * Gives every pixel its own alpha value, the only transparency the encoders understand.
	 *
	 * @param mixed $image GD image, a resource before PHP 8.
	 */
	private function prepare_alpha( &$image ): void {
		if ( ! imageistruecolor( $image ) ) {
			// Transparent palette entries become transparent pixels here.
			if ( ! imagepalettetotruecolor( $image ) ) {
				throw new RuntimeException( 'the palette image could not be converted to true colour.' );
			}
		} elseif ( imagecolortransparent( $image ) >= 0 ) {
			// An RGB PNG can declare one colour transparent: imagecopy() skips exactly those pixels.
			$width  = imagesx( $image );
			$height = imagesy( $image );
			$canvas = imagecreatetruecolor( $width, $height );

			if ( $canvas ) {
				$clear = (int) imagecolorallocatealpha( $canvas, 0, 0, 0, 127 );

				imagealphablending( $canvas, false );
				imagefilledrectangle( $canvas, 0, 0, $width - 1, $height - 1, $clear );
				imagecopy( $canvas, $image, 0, 0, 0, 0, $width, $height );
			}

			self::replace( $image, $canvas );
		}

		imagealphablending( $image, false );
		imagesavealpha( $image, true );
	}

	/**
	 * Writes the temporary file and returns its size.
	 *
	 * @param mixed $image GD image, a resource before PHP 8.
	 */
	private function encode( $image, string $encoder, string $temp, int $quality ): int {
		$this->warnings = [];

		// Above 100 imagewebp() switches to lossless, below 0 to its default.
		$done  = $encoder( $image, $temp, max( 1, min( 100, $quality ) ) );
		$bytes = Jaksar_Converter_Temp_File::bytes( $temp );

		// Some builds return true after a failed or incomplete write, so a warning or no data counts as failure too.
		if ( true !== $done || $bytes < 1 || $this->warnings ) {
			throw new RuntimeException( esc_html( sprintf( '%s() did not produce a usable file', $encoder ) . $this->detail() ) );
		}

		return $bytes;
	}

	/**
	 * Swaps the image for its processed version and frees the old one at once.
	 *
	 * @param mixed $image       GD image, a resource before PHP 8.
	 * @param mixed $replacement New GD image, or false when GD failed.
	 */
	private static function replace( &$image, $replacement ): void {
		if ( ! $replacement ) {
			throw new RuntimeException( 'the image could not be processed.' );
		}

		self::release( $image );
		$image = $replacement;
	}

	/**
	 * Frees the image. Since PHP 8 dropping the object is enough and imagedestroy() is deprecated in 8.5.
	 *
	 * @param mixed $image GD image, a resource before PHP 8.
	 */
	private static function release( &$image ): void {
		if ( PHP_VERSION_ID < 80000 && is_resource( $image ) ) {
			imagedestroy( $image );
		}

		$image = null;
	}

	/**
	 * Reason given by PHP or GD, as the end of a sentence.
	 */
	private function detail(): string {
		$last = end( $this->warnings );

		return false === $last ? '.' : ' (' . trim( $last ) . ').';
	}
}
