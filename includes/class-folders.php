<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of the directories below the WordPress root, for the folder picker.
 *
 * The browser names a folder by its path relative to the root. That path is untrusted, so it is never handed to
 * the file system in one piece: it is walked name by name, and every step has to end in a directory inside the
 * root. Whatever a crafted path or a symbolic link points at, there is no step that leads out.
 */
final class Image_Optim_Folders {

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
	 * The directory the picker must never leave.
	 */
	public static function root(): string {
		$path = apply_filters( 'image_optim_abspath', ABSPATH );

		// realpath() takes an empty string for the current directory and throws on a NUL byte.
		if ( ! is_string( $path ) || '' === $path || false !== strpos( $path, "\0" ) ) {
			$path = ABSPATH;
		}

		$real = self::real_path( $path );
		if ( null !== $real ) {
			return $real;
		}

		// The two slashes a Windows network share starts with are the only ones that may follow each other.
		$path = (string) preg_replace( '~(?<!^)/{2,}~', '/', str_replace( '\\', '/', $path ) );

		return self::without_trailing_slash( $path );
	}

	/**
	 * Absolute path of a folder the browser asked for, or null unless it is a directory inside the root.
	 */
	public static function resolve( string $relative ): ?string {
		// Nothing longer can exist, and splitting megabytes of slashes would only exhaust the memory.
		if ( strlen( $relative ) > PHP_MAXPATHLEN ) {
			return null;
		}

		// PHP reuses realpath() results for minutes; the directory may have become a symbolic link in the meantime.
		clearstatcache( true );

		$root   = self::root();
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
	 * Answers a request of the tree. Nonce and capability are the business of the AJAX handler that calls this.
	 *
	 * @return array<int, array{id: string, text: string, children: bool}>
	 */
	public static function tree_response(): array {
		// Cleaning a path up would turn it into a different path; resolve() decides whether it is acceptable.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$folder = isset( $_REQUEST['folder'] ) ? wp_unslash( $_REQUEST['folder'] ) : '#';

		if ( ! is_string( $folder ) ) {
			return [];
		}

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
	 * Asks for "no match" instead of "not a match": if the expression cannot be evaluated the name is refused.
	 */
	private static function is_name( string $name ): bool {
		return 0 === preg_match( self::NEVER_A_NAME, $name )
			&& ( '\\' !== DIRECTORY_SEPARATOR || 0 === preg_match( self::NEVER_A_NAME_ON_WINDOWS, $name ) );
	}

	/**
	 * Whether the browser can send an id back as it got it: JSON cannot carry bytes that are not UTF-8, and "#" is
	 * what the tree calls the root.
	 */
	private static function survives_round_trip( string $id ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode() would alter the name instead of failing.
		return '#' !== $id && false !== json_encode( $id );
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
