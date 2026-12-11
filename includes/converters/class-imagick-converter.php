<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Jaksar_Converter_Imagick_Converter implements Jaksar_Converter_Converter {

	public function name(): string {
		return 'imagick';
	}

	public function supports( string $format ): bool {
		$caps = Jaksar_Converter_Preflight::capabilities();
		if ( ! $caps['imagick'] ) {
			return false;
		}
		return $format === 'webp' ? $caps['imagick_webp'] : ( $format === 'avif' ? $caps['imagick_avif'] : false );
	}

	public function convert( string $source_path, string $format, int $quality, string $profile = '' ): Jaksar_Converter_Converter_Result {
		$output_path = $source_path . '.' . $format;

		$image = null;
		try {
			$temp    = Jaksar_Converter_Temp_File::create( dirname( $source_path ) );
			$in_size = Jaksar_Converter_Temp_File::bytes( $source_path );

			$image = new \Imagick();
			// readImage can stream from disk without loading the whole file into a PHP string first.
			$image->readImage( $source_path );

			// GIF and multi-frame sources: flatten to first frame so output is static and small.
			if ( $image->getNumberImages() > 1 ) {
				$image->setIteratorIndex( 0 );
				$flat = $image->coalesceImages();
				$image->clear();
				$image = $flat;
				$image->setIteratorIndex( 0 );
			}

			$image->setImageFormat( strtoupper( $format ) );
			$image->setImageCompressionQuality( $quality );

			// Stripping removes the EXIF orientation as well, so the pixels have to be upright first.
			self::make_upright( $image );
			$image->stripImage();

			// Attached as it is. profileImage() would open it and fail on a profile browsers do not mind.
			if ( '' !== $profile ) {
				$image->setImageProfile( 'icc', $profile );
			}

			// writeImage streams to disk — does not keep the full blob in a PHP string. The prefix names the format,
			// because the temporary file has no extension to tell it by.
			$wrote    = $image->writeImage( $format . ':' . $temp );
			$out_size = Jaksar_Converter_Temp_File::bytes( $temp );

			// Defensive: treat zero-byte output or writeImage=false as failure.
			if ( ! $wrote || $out_size === 0 ) {
				return Jaksar_Converter_Converter_Result::fail( 'Imagick: writeImage failed or produced zero bytes' );
			}

			if ( '' !== $profile && ! Jaksar_Converter_Color_Profile::is_in( $temp, $profile ) ) {
				return Jaksar_Converter_Converter_Result::refused( 'this ImageMagick cannot write the colour profile of this image, its colours would change' );
			}

			if ( ! Jaksar_Converter_Temp_File::publish( $output_path ) ) {
				return Jaksar_Converter_Converter_Result::fail( 'Imagick: the finished file could not be moved into place' );
			}

			return Jaksar_Converter_Converter_Result::ok(
				$output_path,
				$in_size,
				$out_size
			);
		} catch ( \Throwable $e ) {
			return Jaksar_Converter_Converter_Result::fail( 'Imagick: ' . $e->getMessage() );
		} finally {
			Jaksar_Converter_Temp_File::discard();
			if ( $image instanceof \Imagick ) {
				try {
					$image->clear();
					$image->destroy();
				} catch ( \Throwable $e ) {
					// ignore
				}
			}
		}
	}

	/**
	 * Turns the pixels the way the EXIF orientation asks for.
	 */
	private static function make_upright( \Imagick $image ): void {
		if ( method_exists( $image, 'autoOrient' ) ) {
			$image->autoOrient();
			return;
		}

		// Builds against an old ImageMagick do not have the method.
		switch ( $image->getImageOrientation() ) {
			case \Imagick::ORIENTATION_TOPRIGHT:
				$image->flopImage();
				break;
			case \Imagick::ORIENTATION_BOTTOMRIGHT:
				$image->rotateImage( 'black', 180 );
				break;
			case \Imagick::ORIENTATION_BOTTOMLEFT:
				$image->flipImage();
				break;
			case \Imagick::ORIENTATION_LEFTTOP:
				$image->transposeImage();
				break;
			case \Imagick::ORIENTATION_RIGHTTOP:
				$image->rotateImage( 'black', 90 );
				break;
			case \Imagick::ORIENTATION_RIGHTBOTTOM:
				$image->transverseImage();
				break;
			case \Imagick::ORIENTATION_LEFTBOTTOM:
				$image->rotateImage( 'black', 270 );
				break;
		}
		$image->setImageOrientation( \Imagick::ORIENTATION_TOPLEFT );
	}
}
