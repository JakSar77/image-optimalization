<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Jaksar_Converter_Tab_Tools {

	public function render(): void {
		if ( isset( $_POST['jaksar_converter_tools_action'] ) ) {
			check_admin_referer( 'jaksar_converter_tools' );
			$action = sanitize_key( (string) $_POST['jaksar_converter_tools_action'] );
			$this->handle_action( $action );
		}
		?>

		<div class="io-grid">

			<!-- Nginx snippet card -->
			<div class="io-card" style="grid-column: 1 / -1;">
				<h3 class="io-card__title"><span class="dashicons dashicons-editor-code" aria-hidden="true"></span><?php esc_html_e( 'Nginx snippet', 'jaksar-webp-avif-converter' ); ?></h3>
				<p class="io-card__desc">
					<?php esc_html_e( 'Paste into your Nginx config if you set Serving method to None. The map goes into http {}, the location into server {}.', 'jaksar-webp-avif-converter' ); ?>
				</p>
				<textarea readonly rows="14" id="jaksar-converter-nginx-snippet" style="width:100%;font-family:ui-monospace,Consolas,monospace;font-size:12px"><?php echo esc_textarea( Jaksar_Converter_Server_Config::nginx_snippet() ); ?></textarea>
				<p style="margin-top:10px">
					<button type="button" class="button" id="jaksar-converter-copy-nginx"><?php esc_html_e( 'Copy to clipboard', 'jaksar-webp-avif-converter' ); ?></button>
					<span id="jaksar-converter-copy-feedback" aria-live="polite" style="margin-left:8px;color:#46b450;font-weight:600"></span>
				</p>
			</div>

			<form method="post" action="" style="grid-column: 1 / -1; margin: 0;">
				<?php wp_nonce_field( 'jaksar_converter_tools' ); ?>

				<div class="io-grid">
					<div class="io-card io-card--danger">
						<h3 class="io-card__title"><span class="dashicons dashicons-trash" aria-hidden="true"></span><?php esc_html_e( 'Delete output files', 'jaksar-webp-avif-converter' ); ?></h3>
						<p class="io-card__desc">
							<?php esc_html_e( 'Removes the generated .webp / .avif files inside uploads. Originals, images you uploaded as WebP or AVIF, and files whose original no longer exists are kept. Use before uninstalling if you want a clean slate.', 'jaksar-webp-avif-converter' ); ?>
						</p>
						<p>
							<button type="submit" name="jaksar_converter_tools_action" value="delete_webp" class="button button-link-delete"
								onclick="return confirm('<?php echo esc_js( __( 'Delete all generated .webp files in uploads/?', 'jaksar-webp-avif-converter' ) ); ?>');">
								<?php esc_html_e( 'Delete generated .webp', 'jaksar-webp-avif-converter' ); ?>
							</button>
							<button type="submit" name="jaksar_converter_tools_action" value="delete_avif" class="button button-link-delete"
								onclick="return confirm('<?php echo esc_js( __( 'Delete all generated .avif files in uploads/?', 'jaksar-webp-avif-converter' ) ); ?>');">
								<?php esc_html_e( 'Delete generated .avif', 'jaksar-webp-avif-converter' ); ?>
							</button>
						</p>
					</div>

					<div class="io-card">
						<h3 class="io-card__title"><span class="dashicons dashicons-sos" aria-hidden="true"></span><?php esc_html_e( 'Error log', 'jaksar-webp-avif-converter' ); ?></h3>
						<p class="io-card__desc">
							<?php esc_html_e( 'Recent conversion errors and skips. Rotates automatically.', 'jaksar-webp-avif-converter' ); ?>
						</p>
						<p>
							<button type="submit" name="jaksar_converter_tools_action" value="clear_log" class="button"><?php esc_html_e( 'Clear log', 'jaksar-webp-avif-converter' ); ?></button>
						</p>
					</div>
				</div>
			</form>
		</div>

		<div class="io-card" style="margin-top: 16px;">
			<h3 class="io-card__title"><span class="dashicons dashicons-text-page" aria-hidden="true"></span><?php esc_html_e( 'Log entries', 'jaksar-webp-avif-converter' ); ?></h3>
			<?php $log = Jaksar_Converter_Logger::recent( 200 ); ?>
			<?php if ( ! $log ) : ?>
				<p style="color:#6b7280;margin:0"><em><?php esc_html_e( 'No log entries.', 'jaksar-webp-avif-converter' ); ?></em></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th style="width:160px"><?php esc_html_e( 'When', 'jaksar-webp-avif-converter' ); ?></th>
							<th style="width:70px"><?php esc_html_e( 'Level', 'jaksar-webp-avif-converter' ); ?></th>
							<th style="width:70px"><?php esc_html_e( 'Fmt', 'jaksar-webp-avif-converter' ); ?></th>
							<th><?php esc_html_e( 'File', 'jaksar-webp-avif-converter' ); ?></th>
							<th><?php esc_html_e( 'Message', 'jaksar-webp-avif-converter' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $log as $r ) : ?>
							<tr>
								<td><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (string) $r['created_at'] ) ); ?></td>
								<td>
									<span class="io-badge io-badge--<?php echo esc_attr( $r['level'] === 'error' ? 'failed' : 'processing' ); ?>">
										<?php echo esc_html( 'error' === $r['level'] ? __( 'Error', 'jaksar-webp-avif-converter' ) : __( 'Info', 'jaksar-webp-avif-converter' ) ); ?>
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
				$deleted = Jaksar_Converter_Variants::delete_all_in( (string) $upload['basedir'], $ext );
				printf(
					'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
					/* translators: 1: number of files, 2: file extension, webp or avif */
					esc_html( sprintf( __( 'Deleted %1$d .%2$s files.', 'jaksar-webp-avif-converter' ), $deleted, $ext ) )
				);
				break;
			case 'clear_log':
				Jaksar_Converter_Logger::clear();
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Log cleared.', 'jaksar-webp-avif-converter' ) . '</p></div>';
				break;
		}
	}
}
