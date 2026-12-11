<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * The uploads folder as the only place the plugin works in, and a read-only view of its directories for the folder
 * picker.
 *
 * Every image the plugin reads to convert it, and every file it writes, lies inside the uploads folder that
 * wp_get_upload_dir() names: see contains(). Nothing else is ever read for conversion, written, or renamed.
 *
 * The browser names a folder by its path relative to the uploads folder. That path is untrusted, so it is never
 * handed to the file system in one piece: it is walked name by name, and every step has to end in a directory inside
 * the uploads folder. Whatever a crafted path or a symbolic link points at, there is no step that leads out.
 */
final class Jaksar_Converter_Folders {

	/**
	 * Parts of a path that are not the name of a directory on any platform: nothing, "." and "..", whatever starts
	 * like a drive letter or contains a separator (the Windows one included) or a NUL byte.
	 */
	private const NEVER_A_NAME = '~^\.{0,2}$|^[a-z]:|[/\\\\\x00]~iD';

	/**
	 * Windows looks up < > " ? and * as wildcards, opens streams with ":" and drops trailing dots and blanks, so
	 * these would be a second spelling of some other directory.
	 */
	private const NEVER_A_NAME_ON_WINDOWS = '~[\x01-\x1f<>:"|?*]|[. ]$~D';

	/**
	 * Number of directory entries one listing may look at just to find out which of its folders can be expanded.
	 */
	private const LOOK_AHEAD = 5000;

	/**
	 * The directory the plugin never leaves: the uploads folder of wp_get_upload_dir(), with symbolic links resolved
	 * and forward slashes on every platform. Only the root of a file system keeps a slash at the end.
	 *
	 * An empty string when WordPress names no uploads folder or there is none on disk. No path lies inside it then,
	 * so everything that asks first fails closed.
	 */
	public static function root(): string {
		$path = self::uploads_path();

		return '' === $path ? '' : (string) self::real_directory( $path );
	}

	/**
	 * Whether a file or directory is the uploads folder or lies inside it.
	 *
	 * The check behind every read of an image for conversion and every write of the plugin. It looks at where the path
	 * really leads, so a symbolic link out of the uploads folder does not pass, and it says no to whatever is not
	 * plainly inside: an empty or relative path, a NUL byte, ".." and anything that cannot be resolved.
	 *
	 * Something that is not there yet, such as a converted image about to be written, counts when the directory it is
	 * going to be in does. A link to nowhere never counts.
	 *
	 * @param string $path Absolute path, with the slashes of the platform.
	 */
	public static function contains( string $path ): bool {
		// realpath() takes an empty string for the current directory and throws on a NUL byte.
		if ( '' === $path || strlen( $path ) > PHP_MAXPATHLEN || false !== strpos( $path, "\0" ) ) {
			return false;
		}

		if ( ! self::is_absolute( $path ) || self::climbs( $path ) ) {
			return false;
		}

		// As in resolve(): PHP reuses realpath() results for minutes, and a directory may have become a link since.
		clearstatcache( true );

		$root = self::root();

		// Without an uploads folder nothing is inside it. Empty, the root would stand for everything below.
		if ( '' === $root ) {
			return false;
		}

		$real = self::real_path( $path );

		if ( null === $real && ! is_link( $path ) ) {
			$real = self::real_directory( dirname( $path ) );
		}

		// Comparing with a slash at the end of both keeps /srv/www-evil out of /srv/www and lets "/" contain everything.
		return null !== $real && 0 === strpos( $real . '/', rtrim( $root, '/' ) . '/' );
	}

	/**
	 * Absolute path of a folder the browser asked for, or null unless it is a directory inside the uploads folder.
	 */
	public static function resolve( string $relative ): ?string {
		// Nothing longer can exist, and splitting megabytes of slashes would only exhaust the memory.
		if ( strlen( $relative ) > PHP_MAXPATHLEN ) {
			return null;
		}

		// PHP reuses realpath() results for minutes; the directory may have become a symbolic link in the meantime.
		clearstatcache( true );

		$root = self::root();

		if ( '' === $root ) {
			return null;
		}

		$folder = self::real_directory( $root );
		$names  = '' === $relative ? [] : explode( '/', rtrim( $relative, '/' ) );

		foreach ( $names as $name ) {
			if ( null === $folder ) {
				break;
			}
			$folder = self::enter( $folder, $name, $root );
		}

		return $folder;
	}

	/**
	 * Sub-directories of a folder, ready to become nodes of the tree.
	 *
	 * Ids are built from the path that was asked for, not from the resolved one: a symbolic link would otherwise
	 * give two nodes the same id. Names are plain text, escaping them is up to whoever prints them.
	 *
	 * @return array<int, array{id: string, text: string, children: bool}>
	 */
	public static function children( string $relative ): array {
		$folder = self::resolve( $relative );
		if ( null === $folder ) {
			return [];
		}

		$root   = self::root();
		$prefix = '' === $relative ? '' : rtrim( $relative, '/' ) . '/';
		$found  = [];

		foreach ( self::names_in( $folder ) as $name ) {
			$path = self::enter( $folder, $name, $root );
			if ( null !== $path && self::survives_round_trip( $prefix . $name ) ) {
				$found[] = [ $name, $path ];
			}
		}

		usort(
			$found,
			static function ( array $a, array $b ): int {
				// The second comparison gives "Photos" and "photos" a fixed order; sorting is not stable before PHP 8.
				return strnatcasecmp( $a[0], $b[0] ) ?: strcmp( $a[0], $b[0] );
			}
		);

		$share = max( 20, intdiv( self::LOOK_AHEAD, max( 1, count( $found ) ) ) );
		$nodes = [];

		foreach ( $found as [ $name, $path ] ) {
			$nodes[] = [
				'id'       => $prefix . $name,
				'text'     => $name,
				'children' => self::may_have_children( $path, $root, $share ),
			];
		}

		return $nodes;
	}

	/**
	 * Answers a request of the tree: the sub-folders of a folder, or of the root for "#". Nonce and capability are the
	 * business of the AJAX handler that calls this.
	 *
	 * @return array<int, array{id: string, text: string, children: bool}>
	 */
	public static function tree_response( string $folder ): array {
		return self::children( '#' === $folder ? '' : $folder );
	}

	/**
	 * Real path of a sub-directory, or null when there is none or when it lies outside the root. Both resolving and
	 * listing pass through here, so everything the tree shows can be asked for and nothing else can.
	 */
	private static function enter( string $folder, string $name, string $root ): ?string {
		if ( ! self::is_name( $name ) ) {
			return null;
		}

		$path = self::real_directory( rtrim( $folder, '/' ) . '/' . $name );

		// Comparing with a slash at the end of both keeps /srv/www-evil out of /srv/www and lets "/" contain everything.
		return null !== $path && 0 === strpos( $path . '/', rtrim( $root, '/' ) . '/' ) ? $path : null;
	}

	/**
	 * The uploads folder as WordPress spells it, or an empty string if it names none.
	 */
	private static function uploads_path(): string {
		$upload = wp_get_upload_dir();
		$path   = is_array( $upload ) ? ( $upload['basedir'] ?? null ) : null;

		return is_string( $path ) && false === strpos( $path, "\0" ) ? $path : '';
	}

	/**
	 * Whether a path starts at the root of a drive or of the file system, not at the current directory.
	 */
	private static function is_absolute( string $path ): bool {
		return '/' === $path[0] || ( '\\' === DIRECTORY_SEPARATOR && 1 === preg_match( '~^(?:[a-z]:[/\\\\]|\\\\)~i', $path ) );
	}

	/**
	 * Whether a path has a ".." in it, with either kind of slash. That is no reason to trust the rest: the path is
	 * resolved as well. A ".." in the spelling of the uploads folder itself is fine, a site may set it to "../media".
	 */
	private static function climbs( string $path ): bool {
		// Without a slash at the end, so that the uploads folder matches however it is spelled, and however a caller
		// joins a file name to it: "../media/" and "../media" both match "../media//a.jpg" and "../media/a.jpg".
		$base = rtrim( self::uploads_path(), '/\\' );

		if ( '' !== $base && 0 === strpos( $path, $base ) && in_array( (string) substr( $path, strlen( $base ), 1 ), [ '', '/', '\\' ], true ) ) {
			$path = (string) substr( $path, strlen( $base ) );
		}

		return in_array( '..', (array) preg_split( '~[/\\\\]~', $path ), true );
	}

	/**
	 * Asks for "no match" instead of "not a match": if the expression cannot be evaluated the name is refused.
	 */
	private static function is_name( string $name ): bool {
		return 0 === preg_match( self::NEVER_A_NAME, $name )
			&& ( '\\' !== DIRECTORY_SEPARATOR || 0 === preg_match( self::NEVER_A_NAME_ON_WINDOWS, $name ) );
	}

	/**
	 * Whether the browser can send an id back as it got it: JSON cannot carry bytes that are not UTF-8, "#" is what
	 * the tree calls the root, and the AJAX handlers refuse an id that sanitizing changes. Such a folder, say one
	 * with "<" or "%20" in its name, is still scanned as part of its parent.
	 */
	private static function survives_round_trip( string $id ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode() would alter the name instead of failing.
		return '#' !== $id && false !== json_encode( $id ) && sanitize_text_field( $id ) === $id;
	}

	/**
	 * A cheap guess that only errs towards "yes": opening an empty folder is harmless, whereas a folder that cannot
	 * be opened hides everything below it.
	 */
	private static function may_have_children( string $folder, string $root, int $limit ): bool {
		foreach ( self::names_in( $folder ) as $name ) {
			if ( $limit-- <= 0 || null !== self::enter( $folder, $name, $root ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Entries of a directory one at a time, so that looking at the first few of a huge one does not read them all.
	 *
	 * @return Generator<int, string>
	 */
	private static function names_in( string $folder ): Generator {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A folder that must not be read is simply empty.
		$handle = @opendir( $folder );
		if ( false === $handle ) {
			return;
		}

		try {
			for ( $name = readdir( $handle ); false !== $name; $name = readdir( $handle ) ) {
				yield $name;
			}
		} finally {
			closedir( $handle );
		}
	}

	/**
	 * Silent, because an open_basedir restriction would otherwise print its warning into the JSON response.
	 */
	private static function real_directory( string $path ): ?string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return @is_dir( $path ) ? self::real_path( $path ) : null;
	}

	/**
	 * The realpath() of PHP, with forward slashes on every platform.
	 */
	private static function real_path( string $path ): ?string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- See real_directory().
		$real = @realpath( $path );

		return false === $real ? null : self::without_trailing_slash( str_replace( DIRECTORY_SEPARATOR, '/', $real ) );
	}

	/**
	 * Only the root of a file system keeps its slash; "" is no path and "C:" is the current directory of that drive.
	 */
	private static function without_trailing_slash( string $path ): string {
		$bare = rtrim( $path, '/' );

		return '' === $bare || 1 === preg_match( '~^[a-z]:$~iD', $bare ) ? $bare . '/' : $bare;
	}
}
