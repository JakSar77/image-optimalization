<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

interface Jaksar_Converter_Converter {

	/**
	 * Convert a single source file to the given target format.
	 *
	 * @param string $source_path Absolute path to source image.
	 * @param string $format      'webp' or 'avif'.
	 * @param int    $quality     1..100
	 * @param string $profile     Colour profile the copy has to carry, empty if it looks the same without one.
	 */
	public function convert( string $source_path, string $format, int $quality, string $profile = '' ): Jaksar_Converter_Converter_Result;

	public function supports( string $format ): bool;

	public function name(): string;
}
