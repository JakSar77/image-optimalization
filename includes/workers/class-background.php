<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Works through the queue without a browser: WP-Cron calls tick() every minute for as long as there is something to do.
 *
 * It holds back while a Bulk Convert tab is at work, takes over when that tab is closed, and leaves the rows of the bulk
 * run alone after somebody has pressed Pause.
 */
final class Jaksar_Converter_Background {

	public const HOOK = 'jaksar_converter_cron_tick';

	private const OPTION_PAUSED = 'jaksar_converter_paused';

	private const OPTION_BROWSER = 'jaksar_converter_browser_seen';

	private const OPTION_ROW = 'jaksar_converter_browser_row';

	/** Seconds of work per call, well below the usual time limits. */
	private const BUDGET = 25;

	/** Seconds between two calls. A tab that has not been heard of for that long counts as closed. */
	private const INTERVAL = 60;

	/** When rows of a worker that died are free again. */
	private const RECOVERY = Jaksar_Converter_Queue::PROCESSING_TIMEOUT + self::INTERVAL;

	public static function register(): void {
		add_action( self::HOOK, [ self::class, 'tick' ] );
	}

	/**
	 * One call of WP-Cron, with a PHP process of its own.
	 */
	public static function tick(): void {
		$end = microtime( true ) + self::BUDGET;

		// An image can be too much for the server and end this process. The next call must not depend on it.
		self::schedule( self::RECOVERY );

		while ( ! self::is_browser_at_work() && microtime( true ) < $end ) {
			$row = Jaksar_Converter_Queue::claim_next( self::is_paused() );

			if ( null === $row ) {
				break;
			}

			Jaksar_Converter_Conversion::process( $row );
		}

		self::settle();
	}

	/**
	 * Makes sure that the next call is not further away than that.
	 */
	public static function wake( int $seconds ): void {
		$next = wp_next_scheduled( self::HOOK );

		if ( false === $next || $next > time() + $seconds ) {
			self::schedule( $seconds );
		}
	}

	/**
	 * Rows of uploads and of Regenerate do not wait for Start, not even after Pause.
	 */
	public static function wake_for_urgent(): void {
		if ( Jaksar_Converter_Queue::has_urgent() ) {
			self::wake( 30 );
		}
	}

	/**
	 * A tab is about to convert an image. The background keeps quiet for a while, but a call is ready in case the tab
	 * does not come back.
	 */
	public static function browser_at_work(): void {
		update_option( self::OPTION_BROWSER, time(), false );
		self::wake( self::INTERVAL );
	}

	/**
	 * The tab has taken this row. As long as it is converting it, the background keeps quiet, even if that takes longer
	 * than a minute: two large images at a time can be too much for the memory of the server.
	 */
	public static function browser_converts( int $id ): void {
		update_option( self::OPTION_ROW, $id, false );
	}

	/**
	 * Somebody has pressed Start.
	 */
	public static function start(): void {
		delete_option( self::OPTION_PAUSED );
	}

	/**
	 * Somebody has pressed Pause.
	 */
	public static function pause(): void {
		update_option( self::OPTION_PAUSED, 1, false );
		self::browser_done();
	}

	/**
	 * The tab has nothing left to do.
	 *
	 * Its last row stays known: after Pause, or when another tab finds nothing, its request may still be converting
	 * it. is_browser_at_work() lets go of the row once its conversion is over.
	 */
	public static function browser_done(): void {
		delete_option( self::OPTION_BROWSER );
		self::settle();
	}

	/**
	 * Decides when the next call is due, if at all.
	 */
	private static function settle(): void {
		$stats   = Jaksar_Converter_Queue::stats();
		$waiting = self::is_paused() ? Jaksar_Converter_Queue::has_urgent() : $stats[ Jaksar_Converter_Queue::STATUS_PENDING ] > 0;

		if ( $waiting ) {
			self::schedule( self::INTERVAL );
		} elseif ( $stats[ Jaksar_Converter_Queue::STATUS_PROCESSING ] > 0 ) {
			// Another worker has them, and it may have died.
			self::schedule( self::RECOVERY );
		} else {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * Whether the queue is being worked off without this browser.
	 *
	 * @param array<string,int> $stats Counts of the queue.
	 */
	public static function is_running( array $stats ): bool {
		return $stats[ Jaksar_Converter_Queue::STATUS_PENDING ] > 0 && false !== wp_next_scheduled( self::HOOK ) && ! self::is_paused();
	}

	public static function is_paused(): bool {
		return 1 === (int) self::read( self::OPTION_PAUSED );
	}

	/**
	 * Forgets everything, for an empty queue.
	 */
	public static function reset(): void {
		delete_option( self::OPTION_PAUSED );
		self::unschedule();
	}

	/**
	 * For a plugin that is switched off. A pause stays: otherwise the first upload after switching the plugin on again
	 * would also carry on with the bulk run that somebody has stopped.
	 */
	public static function unschedule(): void {
		delete_option( self::OPTION_BROWSER );
		delete_option( self::OPTION_ROW );

		// wp_clear_scheduled_hook() would miss events that were scheduled with arguments.
		wp_unschedule_hook( self::HOOK );
	}

	private static function is_browser_at_work(): bool {
		if ( time() - (int) self::read( self::OPTION_BROWSER ) < self::INTERVAL ) {
			return true;
		}

		$row = (int) self::read( self::OPTION_ROW );

		return $row > 0 && Jaksar_Converter_Queue::is_in_work( $row );
	}

	/** Moves the next call there, because WordPress refuses a second one that is less than ten minutes away. */
	private static function schedule( int $seconds ): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_schedule_single_event( time() + $seconds, self::HOOK );
	}

	/** Straight from the database: in a process that has been working for a while, the caches do not show what others changed. */
	private static function read( string $option ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
	}
}
