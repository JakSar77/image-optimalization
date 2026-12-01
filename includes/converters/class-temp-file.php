<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Hidden file a converter writes into before the result gets its final name.
 *
 * Whatever happens in between (a full disk, an encoder error, a killed request), there is never half a file under the
 * name the web server looks for, and a good file from an earlier conversion stays as it was.
 */
final class Image_Optim_Temp_File {

	/** File in progress: a fatal error skips finally, the shutdown handler does not. */
	private static string $pending = '';

	/** When it was created, by the clock of the file system. */
	private static int $started = 0;

	private static bool $guarded = false;

	/**
	 * Creates the empty file. In the directory of the target, because only there rename() is atomic, and before the
	 * source is read, see publish().
	 *
	 * @throws RuntimeException If the directory cannot be written to.
	 */
	public static function create( string $directory ): string {
		$path = $directory . '/.imgopt-' . bin2hex( random_bytes( 8 ) ) . '.tmp';

		// fopen() applies the umask (tempnam() would force 0600), mode x refuses to reuse an existing file.
		$handle = @fopen( $path, 'x' );

		if ( ! $handle ) {
			throw new RuntimeException( 'no temporary file could be created in the target directory.' );
		}

		self::$pending = $path;
		fclose( $handle );
		self::$started = (int) filemtime( $path );

		// Running out of memory or time ends the request without reaching finally.
		if ( ! self::$guarded ) {
			self::$guarded = true;
			register_shutdown_function( [ self::class, 'discard' ] );
		}

		return $path;
	}

	/**
	 * Gives the finished file its final name in one step, so that visitors never see a half written one.
	 *
	 * It is dated back to create(). If the source has been replaced in the meantime, the file is older than the new one
	 * and does not count as a copy of it.
	 */
	public static function publish( string $target ): bool {
		// An image uploaded under the name of a converted file is not ours to replace.
		if ( '' === self::$pending || Image_Optim_Attachment_Guard::is_attachment( $target ) ) {
			return false;
		}

		@touch( self::$pending, self::$started );

		if ( ! @rename( self::$pending, $target ) ) {
			return false;
		}

		self::$pending = '';
		clearstatcache( true, $target );

		return true;
	}

	/**
	 * Removes the file unless it has been published.
	 */
	public static function discard(): void {
		if ( '' === self::$pending ) {
			return;
		}

		clearstatcache( true, self::$pending );

		if ( is_file( self::$pending ) ) {
			@unlink( self::$pending );
		}

		self::$pending = '';
	}

	/**
	 * Size from the disk: image libraries write without refreshing PHP's stat cache.
	 */
	public static function bytes( string $path ): int {
		clearstatcache( true, $path );

		return is_file( $path ) ? (int) filesize( $path ) : 0;
	}
}
