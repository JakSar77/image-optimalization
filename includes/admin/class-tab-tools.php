<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Lighter_Images_Tab_Tools {

	public function render(): void {
		if ( isset( $_POST['lighter_images_tools_action'] ) ) {
			check_admin_referer( 'lighter_images_tools' );
			$action = sanitize_key( (string) $_POST['lighter_images_tools_action'] );
			$this->handle_action( $action );
		}
		?>

		<div class="io-grid">

			<!-- Nginx snippet card -->
			<div class="io-card" style="grid-column: 1 / -1;">
				<h3 class="io-card__title"><span class="dashicons dashicons-editor-code" aria-hidden="true"></span><?php esc_html_e( 'Nginx snippet', 'lighter-images' ); ?></h3>
				<p class="io-card__desc">
					<?php esc_html_e( 'Paste into your Nginx config if you set Serving method to None. The map goes into http {}, the location into server {}.', 'lighter-images' ); ?>
				</p>
				<textarea readonly rows="14" id="lighter-images-nginx-snippet" style="width:100%;font-family:ui-monospace,Consolas,monospace;font-size:12px"><?php echo esc_textarea( Lighter_Images_Server_Config::nginx_snippet() ); ?></textarea>
				<p style="margin-top:10px">
					<button type="button" class="button" id="lighter-images-copy-nginx"><?php esc_html_e( 'Copy to clipboard', 'lighter-images' ); ?></button>
					<span id="lighter-images-copy-feedback" aria-live="polite" style="margin-left:8px;color:#46b450;font-weight:600"></span>
				</p>
			</div>

			<form method="post" action="" style="grid-column: 1 / -1; margin: 0;">
				<?php wp_nonce_field( 'lighter_images_tools' ); ?>

				<div class="io-grid">
					<div class="io-card io-card--danger">
						<h3 class="io-card__title"><span class="dashicons dashicons-trash" aria-hidden="true"></span><?php esc_html_e( 'Delete output files', 'lighter-images' ); ?></h3>
						<p class="io-card__desc">
							<?php esc_html_e( 'Removes the generated .webp / .avif files inside uploads. Originals, images you uploaded as WebP or AVIF, and files whose original no longer exists are kept. Use before uninstalling if you want a clean slate.', 'lighter-images' ); ?>
						</p>
						<p>
							<button type="submit" name="lighter_images_tools_action" value="delete_webp" class="button button-link-delete"
								onclick="return confirm('<?php echo esc_js( __( 'Delete all generated .webp files in uploads/?', 'lighter-images' ) ); ?>');">
								<?php esc_html_e( 'Delete generated .webp', 'lighter-images' ); ?>
							</button>
							<button type="submit" name="lighter_images_tools_action" value="delete_avif" class="button button-link-delete"
								onclick="return confirm('<?php echo esc_js( __( 'Delete all generated .avif files in uploads/?', 'lighter-images' ) ); ?>');">
								<?php esc_html_e( 'Delete generated .avif', 'lighter-images' ); ?>
							</button>
						</p>
					</div>

					<div class="io-card">
						<h3 class="io-card__title"><span class="dashicons dashicons-sos" aria-hidden="true"></span><?php esc_html_e( 'Error log', 'lighter-images' ); ?></h3>
						<p class="io-card__desc">
							<?php esc_html_e( 'Recent conversion errors and skips. Rotates automatically.', 'lighter-images' ); ?>
						</p>
						<p>
							<button type="submit" name="lighter_images_tools_action" value="clear_log" class="button"><?php esc_html_e( 'Clear log', 'lighter-images' ); ?></button>
						</p>
					</div>
				</div>
			</form>
		</div>

		<div class="io-card" style="margin-top: 16px;">
			<h3 class="io-card__title"><span class="dashicons dashicons-text-page" aria-hidden="true"></span><?php esc_html_e( 'Log entries', 'lighter-images' ); ?></h3>
			<?php $log = Lighter_Images_Logger::recent( 200 ); ?>
			<?php if ( ! $log ) : ?>
				<p style="color:#6b7280;margin:0"><em><?php esc_html_e( 'No log entries.', 'lighter-images' ); ?></em></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th style="width:160px"><?php esc_html_e( 'When', 'lighter-images' ); ?></th>
							<th style="width:70px"><?php esc_html_e( 'Level', 'lighter-images' ); ?></th>
							<th style="width:70px"><?php esc_html_e( 'Fmt', 'lighter-images' ); ?></th>
							<th><?php esc_html_e( 'File', 'lighter-images' ); ?></th>
							<th><?php esc_html_e( 'Message', 'lighter-images' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $log as $r ) : ?>
							<tr>
								<td><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (string) $r['created_at'] ) ); ?></td>
								<td>
									<span class="io-badge io-badge--<?php echo esc_attr( $r['level'] === 'error' ? 'failed' : 'processing' ); ?>">
										<?php echo esc_html( 'error' === $r['level'] ? __( 'Error', 'lighter-images' ) : __( 'Info', 'lighter-images' ) ); ?>
									</span>
								</td>
								<td><?php echo esc_html( strtoupper( (string) $r['target_format'] ) ); ?></td>
								<td><code><?php echo esc_html( (string) $r['source_path'] ); ?></code></td>
								<td><?php echo esc_html( (string) $r['message'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	private function handle_action( string $action ): void {
		switch ( $action ) {
			case 'delete_webp':
			case 'delete_avif':
				$ext     = $action === 'delete_webp' ? 'webp' : 'avif';
				$upload  = wp_upload_dir();
				$deleted = Lighter_Images_Variants::delete_all_in( (string) $upload['basedir'], $ext );
				printf(
					'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
					/* translators: 1: number of files, 2: file extension, webp or avif */
					esc_html( sprintf( __( 'Deleted %1$d .%2$s files.', 'lighter-images' ), $deleted, $ext ) )
				);
				break;
			case 'clear_log':
				Lighter_Images_Logger::clear();
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Log cleared.', 'lighter-images' ) . '</p></div>';
				break;
		}
	}
}
