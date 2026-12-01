<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Image_Optim_Tab_Tools {

	public function render(): void {
		if ( isset( $_POST['image_optim_tools_action'] ) ) {
			check_admin_referer( 'image_optim_tools' );
			$action = sanitize_key( (string) $_POST['image_optim_tools_action'] );
			$this->handle_action( $action );
		}
		?>

		<div class="io-grid">

			<!-- Nginx snippet card -->
			<div class="io-card" style="grid-column: 1 / -1;">
				<h3 class="io-card__title"><span class="dashicons dashicons-editor-code" aria-hidden="true"></span><?php esc_html_e( 'Nginx snippet', 'image-optimalization' ); ?></h3>
				<p class="io-card__desc">
					<?php esc_html_e( 'Paste into your Nginx config if you set Serving method to None. The map goes into http {}, the location into server {}.', 'image-optimalization' ); ?>
				</p>
				<textarea readonly rows="14" id="image-optim-nginx-snippet" style="width:100%;font-family:ui-monospace,Consolas,monospace;font-size:12px"><?php echo esc_textarea( Image_Optim_Server_Config::nginx_snippet() ); ?></textarea>
				<p style="margin-top:10px">
					<button type="button" class="button" id="image-optim-copy-nginx"><?php esc_html_e( 'Copy to clipboard', 'image-optimalization' ); ?></button>
					<span id="image-optim-copy-feedback" aria-live="polite" style="margin-left:8px;color:#46b450;font-weight:600"></span>
				</p>
			</div>

			<form method="post" action="" style="grid-column: 1 / -1; margin: 0;">
				<?php wp_nonce_field( 'image_optim_tools' ); ?>

				<div class="io-grid">
					<div class="io-card io-card--danger">
						<h3 class="io-card__title"><span class="dashicons dashicons-trash" aria-hidden="true"></span><?php esc_html_e( 'Delete output files', 'image-optimalization' ); ?></h3>
						<p class="io-card__desc">
							<?php esc_html_e( 'Removes the generated .webp / .avif files inside uploads. Originals, images you uploaded as WebP or AVIF, and files whose original no longer exists are kept. Use before uninstalling if you want a clean slate.', 'image-optimalization' ); ?>
						</p>
						<p>
							<button type="submit" name="image_optim_tools_action" value="delete_webp" class="button button-link-delete"
								onclick="return confirm('<?php echo esc_js( __( 'Delete all generated .webp files in uploads/?', 'image-optimalization' ) ); ?>');">
								<?php esc_html_e( 'Delete generated .webp', 'image-optimalization' ); ?>
							</button>
							<button type="submit" name="image_optim_tools_action" value="delete_avif" class="button button-link-delete"
								onclick="return confirm('<?php echo esc_js( __( 'Delete all generated .avif files in uploads/?', 'image-optimalization' ) ); ?>');">
								<?php esc_html_e( 'Delete generated .avif', 'image-optimalization' ); ?>
							</button>
						</p>
					</div>

					<div class="io-card">
						<h3 class="io-card__title"><span class="dashicons dashicons-sos" aria-hidden="true"></span><?php esc_html_e( 'Error log', 'image-optimalization' ); ?></h3>
						<p class="io-card__desc">
							<?php esc_html_e( 'Recent conversion errors and skips. Rotates automatically.', 'image-optimalization' ); ?>
						</p>
						<p>
							<button type="submit" name="image_optim_tools_action" value="clear_log" class="button"><?php esc_html_e( 'Clear log', 'image-optimalization' ); ?></button>
						</p>
					</div>
				</div>
			</form>
		</div>

		<div class="io-card" style="margin-top: 16px;">
			<h3 class="io-card__title"><span class="dashicons dashicons-text-page" aria-hidden="true"></span><?php esc_html_e( 'Log entries', 'image-optimalization' ); ?></h3>
			<?php $log = Image_Optim_Logger::recent( 200 ); ?>
			<?php if ( ! $log ) : ?>
				<p style="color:#6b7280;margin:0"><em><?php esc_html_e( 'No log entries.', 'image-optimalization' ); ?></em></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th style="width:160px"><?php esc_html_e( 'When', 'image-optimalization' ); ?></th>
							<th style="width:70px"><?php esc_html_e( 'Level', 'image-optimalization' ); ?></th>
							<th style="width:70px"><?php esc_html_e( 'Fmt', 'image-optimalization' ); ?></th>
							<th><?php esc_html_e( 'File', 'image-optimalization' ); ?></th>
							<th><?php esc_html_e( 'Message', 'image-optimalization' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $log as $r ) : ?>
							<tr>
								<td><?php echo esc_html( (string) $r['created_at'] ); ?></td>
								<td>
									<span class="io-badge io-badge--<?php echo esc_attr( $r['level'] === 'error' ? 'failed' : 'processing' ); ?>">
										<?php echo esc_html( (string) $r['level'] ); ?>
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
				$deleted = Image_Optim_Variants::delete_all_in( (string) $upload['basedir'], $ext );
				printf(
					'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
					esc_html( sprintf( __( 'Deleted %d .%s files.', 'image-optimalization' ), $deleted, $ext ) )
				);
				break;
			case 'clear_log':
				Image_Optim_Logger::clear();
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Log cleared.', 'image-optimalization' ) . '</p></div>';
				break;
		}
	}
}
