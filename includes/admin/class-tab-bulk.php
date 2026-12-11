<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Jaksar_Converter_Tab_Bulk {

	public function render(): void {
		$stats      = Jaksar_Converter_Queue::stats();
		$pending    = (int) $stats['pending'];
		$background = Jaksar_Converter_Background::is_running( $stats );
		$status     = __( 'Idle.', 'jaksar-webp-avif-converter' );

		if ( $background ) {
			$status = __( 'Working in the background…', 'jaksar-webp-avif-converter' );
		} elseif ( $pending > 0 ) {
			$status = __( 'Queue has pending items. Press "Start converting".', 'jaksar-webp-avif-converter' );
		}
		?>

		<div class="io-bulk-steps">

			<!-- Step 1: Media Library scan -->
			<div class="io-bulk-step">
				<h3><span class="dashicons dashicons-admin-media" aria-hidden="true"></span><?php esc_html_e( 'Scan Media Library', 'jaksar-webp-avif-converter' ); ?></h3>
				<p><?php esc_html_e( 'Enqueues every image attachment and all its generated sizes.', 'jaksar-webp-avif-converter' ); ?></p>
				<label style="display:inline-flex;gap:6px;align-items:center;margin-right:12px">
					<input type="checkbox" id="jaksar-converter-only-missing" checked>
					<?php esc_html_e( 'Only images without an existing .webp/.avif sibling', 'jaksar-webp-avif-converter' ); ?>
				</label>
				<button type="button" class="button button-secondary" id="jaksar-converter-scan-media">
					<?php esc_html_e( 'Scan Media Library', 'jaksar-webp-avif-converter' ); ?>
				</button>
			</div>

			<!-- Step 2: Folder picker (optional) -->
			<div class="io-bulk-step">
				<h3><span class="dashicons dashicons-category" aria-hidden="true"></span><?php esc_html_e( 'Or pick folders in the uploads folder', 'jaksar-webp-avif-converter' ); ?></h3>
				<p><?php esc_html_e( 'For images that are not in the Media Library, for example uploaded by FTP or created by other plugins. Pick folders inside the uploads folder; their sub-folders are included. The converted files are stored next to the originals. Images outside the uploads folder, such as those of a theme or a plugin, are not converted.', 'jaksar-webp-avif-converter' ); ?></p>
				<div id="jaksar-converter-jstree" class="jaksar-converter-jstree"></div>
				<button type="button" class="button button-secondary" id="jaksar-converter-scan-folders">
					<?php esc_html_e( 'Scan selected folders', 'jaksar-webp-avif-converter' ); ?>
				</button>
			</div>

			<!-- Step 3: Run -->
			<div class="io-bulk-step">
				<h3><span class="dashicons dashicons-controls-play" aria-hidden="true"></span><?php esc_html_e( 'Run the queue', 'jaksar-webp-avif-converter' ); ?></h3>
				<p>
					<?php esc_html_e( 'Processed one image per HTTP request. You can close this tab: WP-Cron takes over in the background, only more slowly. For fastest bulk use WP-CLI:', 'jaksar-webp-avif-converter' ); ?>
					<code>wp jaksar-converter run</code>
				</p>
				<p>
					<button type="button" class="button button-primary" id="jaksar-converter-start" <?php disabled( $pending === 0 ); ?>>
						<?php esc_html_e( 'Start converting', 'jaksar-webp-avif-converter' ); ?>
					</button>
					<button type="button" class="button" id="jaksar-converter-stop" <?php disabled( ! $background ); ?>>
						<?php esc_html_e( 'Pause', 'jaksar-webp-avif-converter' ); ?>
					</button>
				</p>

				<div class="io-progress <?php echo $pending === 0 ? 'is-idle' : ''; ?>">
					<div class="io-progress__meta">
						<span id="jaksar-converter-status"><?php echo esc_html( $status ); ?></span>
						<span id="jaksar-converter-eta" data-eta></span>
					</div>
					<div class="io-progress__bar"><div class="io-progress__bar-fill" data-progress-bar style="width:0%"></div></div>
					<div class="io-progress__current" id="jaksar-converter-current" style="display:none">
						<?php esc_html_e( 'Now:', 'jaksar-webp-avif-converter' ); ?>
						<strong data-current-format></strong>
						<span data-current-file></span>
					</div>
				</div>

				<ul class="io-log" id="jaksar-converter-log" data-empty="<?php esc_attr_e( 'No activity yet.', 'jaksar-webp-avif-converter' ); ?>"></ul>
			</div>
		</div>
		<?php
	}
}
