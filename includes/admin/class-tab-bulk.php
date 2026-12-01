<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Image_Optim_Tab_Bulk {

	public function render(): void {
		$stats   = Image_Optim_Queue::stats();
		$pending = (int) $stats['pending'];
		?>

		<div class="io-bulk-steps">

			<!-- Step 1: Media Library scan -->
			<div class="io-bulk-step">
				<h3><span class="dashicons dashicons-admin-media" aria-hidden="true"></span><?php esc_html_e( 'Scan Media Library', 'image-optimalization' ); ?></h3>
				<p><?php esc_html_e( 'Enqueues every image attachment and all its generated sizes.', 'image-optimalization' ); ?></p>
				<label style="display:inline-flex;gap:6px;align-items:center;margin-right:12px">
					<input type="checkbox" id="image-optim-only-missing" checked>
					<?php esc_html_e( 'Only images without an existing .webp/.avif sibling', 'image-optimalization' ); ?>
				</label>
				<button type="button" class="button button-secondary" id="image-optim-scan-media">
					<?php esc_html_e( 'Scan Media Library', 'image-optimalization' ); ?>
				</button>
			</div>

			<!-- Step 2: Folder picker (optional) -->
			<div class="io-bulk-step">
				<h3><span class="dashicons dashicons-category" aria-hidden="true"></span><?php esc_html_e( 'Or pick custom folders', 'image-optimalization' ); ?></h3>
				<p><?php esc_html_e( 'Scans any folder under the WordPress root (subfolders included). Use this for images outside the Media Library.', 'image-optimalization' ); ?></p>
				<div id="image-optim-jstree" class="image-optim-jstree"></div>
				<button type="button" class="button button-secondary" id="image-optim-scan-folders">
					<?php esc_html_e( 'Scan selected folders', 'image-optimalization' ); ?>
				</button>
			</div>

			<!-- Step 3: Run -->
			<div class="io-bulk-step">
				<h3><span class="dashicons dashicons-controls-play" aria-hidden="true"></span><?php esc_html_e( 'Run the queue', 'image-optimalization' ); ?></h3>
				<p>
					<?php esc_html_e( 'Processed one image per HTTP request. You can close this tab — background WP-Cron keeps going. For fastest bulk use WP-CLI:', 'image-optimalization' ); ?>
					<code>wp image-optim run</code>
				</p>
				<p>
					<button type="button" class="button button-primary" id="image-optim-start" <?php disabled( $pending === 0 ); ?>>
						<?php esc_html_e( 'Start converting', 'image-optimalization' ); ?>
					</button>
					<button type="button" class="button" id="image-optim-stop" disabled>
						<?php esc_html_e( 'Pause', 'image-optimalization' ); ?>
					</button>
				</p>

				<div class="io-progress <?php echo $pending === 0 ? 'is-idle' : ''; ?>">
					<div class="io-progress__meta">
						<span id="image-optim-status">
							<?php echo $pending > 0
								? esc_html__( 'Queue has pending items. Press "Start converting".', 'image-optimalization' )
								: esc_html__( 'Idle.', 'image-optimalization' ); ?>
						</span>
						<span id="image-optim-eta" data-eta></span>
					</div>
					<div class="io-progress__bar"><div class="io-progress__bar-fill" data-progress-bar style="width:0%"></div></div>
					<div class="io-progress__current" id="image-optim-current" style="display:none">
						<?php esc_html_e( 'Now:', 'image-optimalization' ); ?>
						<strong data-current-format></strong>
						<span data-current-file></span>
					</div>
				</div>

				<ul class="io-log" id="image-optim-log"></ul>
			</div>
		</div>
		<?php
	}
}
