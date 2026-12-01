<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Lighter_Images_Tab_Bulk {

	public function render(): void {
		$stats      = Lighter_Images_Queue::stats();
		$pending    = (int) $stats['pending'];
		$background = Lighter_Images_Background::is_running( $stats );
		$status     = __( 'Idle.', 'lighter-images' );

		if ( $background ) {
			$status = __( 'Working in the background…', 'lighter-images' );
		} elseif ( $pending > 0 ) {
			$status = __( 'Queue has pending items. Press "Start converting".', 'lighter-images' );
		}
		?>

		<div class="io-bulk-steps">

			<!-- Step 1: Media Library scan -->
			<div class="io-bulk-step">
				<h3><span class="dashicons dashicons-admin-media" aria-hidden="true"></span><?php esc_html_e( 'Scan Media Library', 'lighter-images' ); ?></h3>
				<p><?php esc_html_e( 'Enqueues every image attachment and all its generated sizes.', 'lighter-images' ); ?></p>
				<label style="display:inline-flex;gap:6px;align-items:center;margin-right:12px">
					<input type="checkbox" id="lighter-images-only-missing" checked>
					<?php esc_html_e( 'Only images without an existing .webp/.avif sibling', 'lighter-images' ); ?>
				</label>
				<button type="button" class="button button-secondary" id="lighter-images-scan-media">
					<?php esc_html_e( 'Scan Media Library', 'lighter-images' ); ?>
				</button>
			</div>

			<!-- Step 2: Folder picker (optional) -->
			<div class="io-bulk-step">
				<h3><span class="dashicons dashicons-category" aria-hidden="true"></span><?php esc_html_e( 'Or pick custom folders', 'lighter-images' ); ?></h3>
				<p><?php esc_html_e( 'Scans any folder under the WordPress root (subfolders included). Use this for images outside the Media Library.', 'lighter-images' ); ?></p>
				<div id="lighter-images-jstree" class="lighter-images-jstree"></div>
				<button type="button" class="button button-secondary" id="lighter-images-scan-folders">
					<?php esc_html_e( 'Scan selected folders', 'lighter-images' ); ?>
				</button>
			</div>

			<!-- Step 3: Run -->
			<div class="io-bulk-step">
				<h3><span class="dashicons dashicons-controls-play" aria-hidden="true"></span><?php esc_html_e( 'Run the queue', 'lighter-images' ); ?></h3>
				<p>
					<?php esc_html_e( 'Processed one image per HTTP request. You can close this tab: WP-Cron takes over in the background, only more slowly. For fastest bulk use WP-CLI:', 'lighter-images' ); ?>
					<code>wp lighter-images run</code>
				</p>
				<p>
					<button type="button" class="button button-primary" id="lighter-images-start" <?php disabled( $pending === 0 ); ?>>
						<?php esc_html_e( 'Start converting', 'lighter-images' ); ?>
					</button>
					<button type="button" class="button" id="lighter-images-stop" <?php disabled( ! $background ); ?>>
						<?php esc_html_e( 'Pause', 'lighter-images' ); ?>
					</button>
				</p>

				<div class="io-progress <?php echo $pending === 0 ? 'is-idle' : ''; ?>">
					<div class="io-progress__meta">
						<span id="lighter-images-status"><?php echo esc_html( $status ); ?></span>
						<span id="lighter-images-eta" data-eta></span>
					</div>
					<div class="io-progress__bar"><div class="io-progress__bar-fill" data-progress-bar style="width:0%"></div></div>
					<div class="io-progress__current" id="lighter-images-current" style="display:none">
						<?php esc_html_e( 'Now:', 'lighter-images' ); ?>
						<strong data-current-format></strong>
						<span data-current-file></span>
					</div>
				</div>

				<ul class="io-log" id="lighter-images-log" data-empty="<?php esc_attr_e( 'No activity yet.', 'lighter-images' ); ?>"></ul>
			</div>
		</div>
		<?php
	}
}
