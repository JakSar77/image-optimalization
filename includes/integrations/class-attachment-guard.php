<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the files the plugin creates and the files WordPress knows apart.
 *
 * Core knows an image by its original only. Once that has been deleted on purpose, core would give its name to the
 * next upload and would leave the converted files behind when the attachment is deleted. And somebody can upload an
 * image that is called like a converted file.
 */
final class Jaksar_Converter_Attachment_Guard {

	/** Names of images that are convertible or become a JPEG (HEIC). [Ii] because Turkish locales do not pair the two. */
	private const IMAGE_NAME = '/^(.+)\.(jpe?g|png|g[Ii]f|he[Ii][cf]s?)$/iD';

	/** Names the plugin gives to converted files. */
	private const VARIANT_NAME = '/^(.+)\.((?:jpe?g|png|g[Ii]f)\.(?:webp|avif))$/iD';

	/** @var string[]|null Real paths of the attachments whose own file has such a name; null until they are needed. */
	private static ?array $attachments = null;

	public static function register(): void {
		add_action( 'delete_attachment', [ self::class, 'on_delete_attachment' ] );
		add_filter( 'wp_unique_filename', [ self::class, 'on_unique_filename' ], PHP_INT_MAX, 4 );
	}

	/**
	 * Whether a file that is called like a converted one has been uploaded under that name.
	 */
	public static function is_attachment( string $path ): bool {
		if ( ! preg_match( self::VARIANT_NAME, wp_basename( $path ) ) || ! file_exists( $path ) ) {
			return false;
		}

		if ( null === self::$attachments ) {
			self::$attachments = self::find_attachments();
		}

		return in_array( realpath( $path ), self::$attachments, true );
	}

	/**
	 * Asks for the deletion of files that core would skip, so that their converted files go as well.
	 *
	 * @param mixed $id Attachment about to be deleted.
	 */
	public static function on_delete_attachment( $id ): void {
		$main  = (string) get_attached_file( (int) $id );
		$meta  = (array) wp_get_attachment_metadata( (int) $id );
		$sizes = array_merge( (array) ( $meta['sizes'] ?? [] ), (array) get_post_meta( (int) $id, '_wp_attachment_backup_sizes', true ) );
		$names = array_merge( [ $main, $meta['original_image'] ?? '' ], array_column( array_filter( $sizes, 'is_array' ), 'file' ) );

		foreach ( array_unique( array_filter( $names, 'is_string' ) ) as $name ) {
			$path = dirname( $main ) . '/' . wp_basename( $name );

			if ( '' !== $main && '' !== $name && ! file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}
	}

	/**
	 * Keeps uploads away from names that are taken although core finds them free. A caller that names the file itself
	 * is left alone.
	 *
	 * @param mixed $name     Name core has found to be free.
	 * @param mixed $ext      Extension including the dot.
	 * @param mixed $dir      Directory the file is going to be stored in.
	 * @param mixed $callback Callback of a caller that makes up the name itself.
	 * @return mixed
	 */
	public static function on_unique_filename( $name, $ext = '', $dir = '', $callback = null ) {
		if ( null !== $callback || ! is_string( $name ) || ! is_string( $dir ) || ! is_readable( $dir ) || file_exists( "$dir/$name" ) ) {
			return $name;
		}

		$files = (array) scandir( $dir );

		if ( preg_match( self::IMAGE_NAME, $name, $part ) ) {
			// Converting the new image would overwrite the last copies of an older one whose original was deleted.
			$type  = 'h' === strtolower( $part[2][0] ) ? 'jpe?g' : $part[2];
			$sizes = '(?:-(?:\d+x\d+|scaled|rotated))?';
			$taken = preg_grep( '/^' . preg_quote( $part[1], '/' ) . $sizes . '\.' . $type . '\.(?:webp|avif)$/i', $files );
		} elseif ( preg_match( self::VARIANT_NAME, $name, $part ) ) {
			// A native photo.jpg.webp would be overwritten by converting the photo.jpg next to it.
			$taken = file_exists( "$dir/" . substr( $name, 0, -5 ) );
		} else {
			return $name;
		}

		if ( ! $taken ) {
			return $name;
		}

		// A number is free if no file of any type starts with it; that is stricter than core's own checks.
		for ( $number = 1; preg_grep( '/^' . preg_quote( "$part[1]-$number", '/' ) . '[.-]/i', $files ); ) {
			++$number;
		}

		return "$part[1]-$number.$part[2]";
	}

	/**
	 * Usually there are none, so a single query is cheaper than one for each file.
	 *
	 * @return string[]
	 */
	private static function find_attachments(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core has no function for it, and a cached answer could be out of date.
		$names = $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value REGEXP '[.](jpe?g|png|gif)(-scaled|-rotated)?[.](webp|avif)$'" );
		$base  = wp_get_upload_dir()['basedir'];
		$found = [];

		foreach ( $names as $name ) {
			// Of a big or turned upload, core attaches a copy and keeps the file itself next to it.
			foreach ( [ $name, preg_replace( '/-(?:scaled|rotated)(?=\.[^.]+$)/', '', $name ) ] as $file ) {
				$path = realpath( path_join( $base, $file ) );

				if ( false !== $path ) {
					$found[] = $path;
				}
			}
		}

		return $found;
	}
}
