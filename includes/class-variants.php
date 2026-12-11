<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * The one place that deletes originals and variants (photo.jpg -> photo.jpg.webp, photo.jpg.avif).
 *
 * A single rule runs through it: on its own initiative the plugin never deletes the last usable copy of an image.
 * A variant may go only while its source is there to be converted again, a source only while a variant stays behind.
 * When WordPress itself deletes the source, that is the end of the image and its variants leave with it.
 */
final class Jaksar_Converter_Variants {

	/** Formats the plugin generates; each one is also the suffix of its files. */
	public const FORMATS = [ 'webp', 'avif' ];

	/** Convertible images. NUL bytes make file functions throw; [Ii] because Turkish locales do not pair the two. */
	private const SOURCE_NAME = '/^[^\0]+\.(?:jpe?g|png|g[Ii]f)$/iD';

	/** Deletions of our own in progress. A counter, because callbacks of other plugins may nest them. */
	private static int $own_deletions = 0;

	/** The suffix is appended, not swapped, so that photo.jpg and photo.png can never share a variant. */
	public static function path( string $source, string $format ): string {
		return $source . '.' . $format;
	}

	/** Comes last, so that a veto or a changed path from any other plugin is already known. */
	public static function register(): void {
		add_filter( 'wp_delete_file', [ self::class, 'on_delete_file' ], PHP_INT_MAX );
	}

	/**
	 * Removes the variants of a source image that WordPress is about to delete.
	 *
	 * Untyped, because other plugins may pass on anything. Returned as it came, because whether the source goes is
	 * not for us to decide.
	 *
	 * @param mixed $file Path core is going to unlink; empty if another plugin vetoed the deletion.
	 * @return mixed The very same value.
	 */
	public static function on_delete_file( $file ) {
		$is_source = is_string( $file ) && self::is_source_name( $file ) && ! is_dir( $file );

		if ( $is_source && 0 === self::$own_deletions ) {
			foreach ( self::FORMATS as $format ) {
				$variant = self::path( $file, $format );

				if ( ! Jaksar_Converter_Attachment_Guard::is_attachment( $variant ) ) {
					self::erase( $variant );
				}
			}
		}

		return $file;
	}

	/**
	 * Deletes a source image on purpose and leaves its variants alone.
	 *
	 * Refuses while no usable variant would stay behind, so that a mistake of the caller cannot cost an image. Refuses
	 * as well for a file outside the uploads folder: the plugin never converted it, and has no business deleting it.
	 *
	 * @return bool True if the source is gone afterwards, no matter who deleted it.
	 */
	public static function delete_original( string $source ): bool {
		if ( Jaksar_Converter_Folders::contains( $source ) && self::usable_formats( $source ) ) {
			self::erase( $source );
		}

		return ! self::exists( $source );
	}

	/**
	 * Whether the image could be served from its variants alone, in each of the given formats.
	 *
	 * @param string[] $formats
	 */
	public static function all_present( string $source, array $formats ): bool {
		return [] !== $formats && [] === array_diff( $formats, self::usable_formats( $source ) );
	}

	/**
	 * Whether a file stands where a copy in one of the formats belongs without being a usable copy of the source:
	 * older than the source, incomplete, or an image of its own. The rules would serve it all the same.
	 *
	 * @param string[] $formats
	 */
	public static function any_unusable( string $source, array $formats ): bool {
		$usable = self::usable_formats( $source );

		foreach ( array_intersect( self::FORMATS, $formats ) as $format ) {
			if ( self::exists( self::path( $source, $format ) ) && ! in_array( $format, $usable, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a file found on disk is a generated variant that another conversion would bring back.
	 *
	 * That excludes native uploads (no source in the name of photo.webp, or an attachment of its own that is called
	 * photo.jpg.webp) and variants that outlived their source.
	 */
	public static function is_disposable( string $path, string $format ): bool {
		$source = (string) substr( $path, 0, -1 - strlen( $format ) );

		return in_array( $format, self::FORMATS, true )
			&& 0 === strcasecmp( self::path( $source, $format ), $path )
			&& self::is_convertible( $source )
			&& ! is_dir( $path )
			&& ! Jaksar_Converter_Attachment_Guard::is_attachment( $path );
	}

	/**
	 * Deletes every disposable variant of one format below a directory.
	 *
	 * The root may be a link (uploads often is); links found below it are not followed, they can lead anywhere.
	 *
	 * @return int Number of files that are really gone.
	 */
	public static function delete_all_in( string $root, string $format ): int {
		$deleted = 0;
		$pending = in_array( $format, self::FORMATS, true ) && is_dir( $root ) ? [ $root ] : [];

		while ( $pending ) {
			$directory = rtrim( array_pop( $pending ), '/' ) . '/';

			// scandir() returns a complete snapshot, so deleting the entries cannot disturb the loop over them.
			$names = is_readable( $directory ) ? scandir( $directory, SCANDIR_SORT_NONE ) : false;

			foreach ( array_diff( $names ?: [], [ '.', '..' ] ) as $name ) {
				$path = $directory . $name;

				if ( is_dir( $path ) && ! is_link( $path ) ) {
					$pending[] = $path;
				} elseif ( self::is_disposable( $path, $format ) && self::erase( $path ) ) {
					++$deleted;
				}
			}
		}

		return $deleted;
	}

	/**
	 * Clears the way for a new conversion of a source image.
	 *
	 * @param string[] $formats
	 * @return bool False if there is nothing to convert from; the variants are then the only copies and stay.
	 */
	public static function delete_for_rebuild( string $source, array $formats ): bool {
		if ( ! self::is_convertible( $source ) ) {
			return false;
		}

		foreach ( array_intersect( self::FORMATS, $formats ) as $format ) {
			$variant = self::path( $source, $format );

			// Asked again for each file: a callback may have taken the source away while the previous one was deleted.
			if ( self::is_disposable( $variant, $format ) ) {
				self::erase( $variant );
			}
		}

		return true;
	}

	/**
	 * Formats in which a usable copy of the image exists. Only source images can have any: photo.webp.avif next to a
	 * native photo.webp is none of our files. One that is older than its source shows what the image used to look like.
	 *
	 * @return string[]
	 */
	private static function usable_formats( string $source ): array {
		$usable  = [];
		$changed = self::exists( $source ) && is_file( $source ) ? (int) filemtime( $source ) : 0;

		foreach ( self::is_source_name( $source ) ? self::FORMATS : [] as $format ) {
			$variant = self::path( $source, $format );

			if ( self::has_content( $variant ) && filemtime( $variant ) >= $changed && self::is_usable( $variant, $format ) ) {
				$usable[] = $format;
			}
		}

		return $usable;
	}

	/** Neither the beginning of a file nor a different image that happens to have the name is a copy of the source. */
	private static function is_usable( string $variant, string $format ): bool {
		return Jaksar_Converter_Variant_File::is_complete( $variant, $format )
			&& ! Jaksar_Converter_Attachment_Guard::is_attachment( $variant );
	}

	/** Only a source that can be converted again makes its variants expendable, and the plugin converts only inside the uploads folder. */
	private static function is_convertible( string $source ): bool {
		return self::is_source_name( $source ) && self::has_content( $source ) && Jaksar_Converter_Folders::contains( $source );
	}

	/** Judges by the name alone, because the file itself may be gone already. */
	private static function is_source_name( string $path ): bool {
		return 1 === preg_match( self::SOURCE_NAME, $path );
	}

	/** A link is not a copy of the image: it may point at the very file that is about to be deleted. */
	private static function has_content( string $file ): bool {
		return self::exists( $file ) && is_file( $file ) && ! is_link( $file ) && filesize( $file ) > 0;
	}

	/** Asks the disk instead of PHP's caches, because other processes delete files as well. */
	private static function exists( string $file ): bool {
		clearstatcache( true, $file );

		return file_exists( $file ) || is_link( $file );
	}

	/**
	 * Deletes one file through core, with our own filter callback muted for the time being.
	 *
	 * Other plugins may veto, fail or throw here. None of that may leave the callback muted or stop the caller half
	 * way, so what counts is only whether the file is still there afterwards.
	 */
	private static function erase( string $file ): bool {
		// Every deletion of the plugin passes here, and none reaches beyond the uploads folder: a variant that an
		// earlier version left elsewhere stays where it is.
		if ( ! self::exists( $file ) || is_dir( $file ) || ! Jaksar_Converter_Folders::contains( $file ) ) {
			return false;
		}

		++self::$own_deletions;

		try {
			wp_delete_file( $file );
		} catch ( Throwable $problem ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- it ends here, so leave a trace.
			error_log( sprintf( 'Jaksar_Converter_Variants could not delete %s: %s', $file, $problem->getMessage() ) );
		} finally {
			--self::$own_deletions;
		}

		return ! self::exists( $file );
	}
}
