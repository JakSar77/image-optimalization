<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Hidden file a converter writes into before the result gets its final name.
 *
 * Whatever happens in between (a full disk, an encoder error, a killed request), there is never half a file under the
 * name the web server looks for, and a good file from an earlier conversion stays as it was.
 */
final class Lighter_Images_Temp_File {

	/** File in progress: a fatal error skips finally, the shutdown handler does not. */
	private static string $pending = '';

	/** When it was created, by the clock of the file system. */
	private static int $started = 0;

	private static bool $guarded = false;

	/** WP-Cron event that looks through a folder in which a worker died, see sweep_later(). */
	public const SWEEP_HOOK = 'lighter_images_sweep_temp';

	/** A file that nobody has written to for this long has no worker any more: no conversion takes nearly as long. */
	private const ABANDONED = 12 * HOUR_IN_SECONDS;

	public static function register(): void {
		add_action( self::SWEEP_HOOK, [ self::class, 'sweep' ] );
	}

	/**
	 * Creates the empty file. In the directory of the target, because only there rename() is atomic, and before the
	 * source is read, see publish().
	 *
	 * @throws RuntimeException If the directory cannot be written to.
	 */
	public static function create( string $directory ): string {
		$path = $directory . '/.lighter-images-' . bin2hex( random_bytes( 8 ) ) . '.tmp';

		// fopen() applies the umask (tempnam() would force 0600), mode x refuses to reuse an existing file.
		$handle = @fopen( $path, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( ! $handle ) {
			throw new RuntimeException( 'no temporary file could be created in the target directory.' );
		}

		self::$pending = $path;
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		self::$started = (int) filemtime( $path );

		// Running out of memory or time ends the request without reaching finally.
		if ( ! self::$guarded ) {
			self::$guarded = true;
			register_shutdown_function( [ self::class, 'discard' ] );
		}

		return $path;
	}

	/**
	 * Has a folder looked through in which a worker died. Killed from outside, by the out-of-memory killer or a time
	 * limit of PHP-FPM, it reached neither finally nor the shutdown handler, and its file stayed.
	 *
	 * Not at once: the queue also gives up a worker that is only slow, and that one still writes its file. A day
	 * later none does. WP-Cron refuses the same event within ten minutes of another one, the files of workers that
	 * died in that time are still older than ABANDONED by then.
	 */
	public static function sweep_later( string $directory ): void {
		wp_schedule_single_event( time() + DAY_IN_SECONDS, self::SWEEP_HOOK, [ $directory ] );
	}

	/**
	 * Removes the files in the folder that nobody has written to for a long time.
	 *
	 * @param mixed $directory As the event was scheduled.
	 */
	public static function sweep( $directory ): void {
		$handle = is_string( $directory ) ? @opendir( $directory ) : false;

		if ( ! $handle ) {
			return;
		}

		// Not glob(), which would read brackets in the name of the folder as a pattern.
		for ( $name = readdir( $handle ); false !== $name; $name = readdir( $handle ) ) {
			if ( 0 !== strpos( $name, '.lighter-images-' ) || '.tmp' !== substr( $name, -4 ) ) {
				continue;
			}

			$file    = $directory . '/' . $name;
			$changed = @filemtime( $file );

			if ( false !== $changed && time() - $changed >= self::ABANDONED ) {
				@unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}

		closedir( $handle );
	}

	/**
	 * Gives the finished file its final name in one step, so that visitors never see a half written one.
	 *
	 * It is dated back to create(). If the source has been replaced in the meantime, the file is older than the new one
	 * and does not count as a copy of it.
	 */
	public static function publish( string $target ): bool {
		// An image uploaded under the name of a converted file is not ours to replace.
		if ( '' === self::$pending || Lighter_Images_Attachment_Guard::is_attachment( $target ) ) {
			return false;
		}

		@touch( self::$pending, self::$started ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch

		// WP_Filesystem::move() would delete the target first, rename() replaces it in one step.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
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
			// This also runs after a fatal error, when only the bare minimum should: no filters of other plugins.
			@unlink( self::$pending ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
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
