<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Lighter_Images_Tab_General {

	public function render(): void {
		$s    = Lighter_Images_Settings::all();
		$caps = Lighter_Images_Preflight::capabilities();
		?>
		<div class="io-card">
			<h3 class="io-card__title"><span class="dashicons dashicons-desktop" aria-hidden="true"></span><?php esc_html_e( 'Server capabilities', 'lighter-images' ); ?></h3>
			<p class="io-card__desc">
				<?php esc_html_e( 'Detected by running a real 1×1 encode test on your server, not just header checks.', 'lighter-images' ); ?>
			</p>
			<ul class="io-caps">
				<li class="<?php echo $caps['gd'] ? 'is-ok' : 'is-fail'; ?>"><span class="io-dot"></span>GD</li>
				<li class="<?php echo $caps['gd_webp'] ? 'is-ok' : 'is-fail'; ?>"><span class="io-dot"></span>GD · WebP</li>
				<li class="<?php echo $caps['gd_avif'] ? 'is-ok' : 'is-fail'; ?>"><span class="io-dot"></span>GD · AVIF</li>
				<li class="<?php echo $caps['imagick'] ? 'is-ok' : 'is-fail'; ?>"><span class="io-dot"></span>Imagick</li>
				<li class="<?php echo $caps['imagick_webp'] ? 'is-ok' : 'is-fail'; ?>"><span class="io-dot"></span>Imagick · WebP</li>
				<li class="<?php echo $caps['imagick_avif'] ? 'is-ok' : 'is-fail'; ?>"><span class="io-dot"></span>Imagick · AVIF</li>
				<li>PHP <?php echo esc_html( (string) $caps['php_version'] ); ?></li>
				<li>memory_limit <?php echo esc_html( size_format( (int) $caps['memory_limit'] ) ?: '—' ); ?></li>
				<li>max_execution_time <?php echo esc_html( (string) $caps['max_execution'] ); ?>s</li>
			</ul>
		</div>

		<form method="post" action="">
			<?php wp_nonce_field( 'lighter_images_general' ); ?>
			<input type="hidden" name="lighter_images_general_submit" value="1">

			<div class="io-grid">
				<!-- Output formats card -->
				<div class="io-card">
					<h3 class="io-card__title"><span class="dashicons dashicons-format-image" aria-hidden="true"></span><?php esc_html_e( 'Output formats', 'lighter-images' ); ?></h3>
					<p class="io-card__desc"><?php esc_html_e( 'Pick the formats to generate alongside your originals. Browsers choose the best one automatically.', 'lighter-images' ); ?></p>

					<div class="io-field">
						<div class="io-field__label"><?php esc_html_e( 'Generate', 'lighter-images' ); ?></div>
						<div class="io-field__control">
							<label>
								<input type="checkbox" name="formats[]" value="webp" <?php checked( in_array( 'webp', $s['formats'], true ) ); ?>
									<?php disabled( ! Lighter_Images_Preflight::can_produce( 'webp' ) ); ?>>
								WebP
								<?php if ( ! Lighter_Images_Preflight::can_produce( 'webp' ) ) : ?>
									<small style="color:#d63638"><?php esc_html_e( '(not supported)', 'lighter-images' ); ?></small>
								<?php endif; ?>
							</label>
							<label>
								<input type="checkbox" name="formats[]" value="avif" <?php checked( in_array( 'avif', $s['formats'], true ) ); ?>
									<?php disabled( ! Lighter_Images_Preflight::can_produce( 'avif' ) ); ?>>
								AVIF
								<?php if ( ! Lighter_Images_Preflight::can_produce( 'avif' ) ) : ?>
									<small style="color:#d63638"><?php esc_html_e( '(not supported)', 'lighter-images' ); ?></small>
								<?php endif; ?>
							</label>
						</div>
					</div>

					<div class="io-field">
						<div class="io-field__label">
							<label for="webp_quality"><?php esc_html_e( 'WebP quality', 'lighter-images' ); ?></label>
							<?php Lighter_Images_Admin::print_hint( __( 'Higher = bigger file, better quality. 80–85 is a good balance.', 'lighter-images' ) ); ?>
						</div>
						<div class="io-field__control">
							<input type="number" name="webp_quality" id="webp_quality" min="1" max="100" step="1" value="<?php echo esc_attr( (string) $s['webp_quality'] ); ?>">
							<span class="io-unit">%</span>
						</div>
					</div>

					<div class="io-field">
						<div class="io-field__label">
							<label for="avif_quality"><?php esc_html_e( 'AVIF quality', 'lighter-images' ); ?></label>
							<?php Lighter_Images_Admin::print_hint( __( 'AVIF uses a different scale than WebP. 55–65 already matches WebP 80–85 quality visually.', 'lighter-images' ) ); ?>
						</div>
						<div class="io-field__control">
							<input type="number" name="avif_quality" id="avif_quality" min="1" max="100" step="1" value="<?php echo esc_attr( (string) $s['avif_quality'] ); ?>">
							<span class="io-unit">%</span>
						</div>
					</div>

					<div class="io-field">
						<div class="io-field__label"><?php esc_html_e( 'Convert extensions', 'lighter-images' ); ?></div>
						<div class="io-field__control">
							<?php
							// Listed from the defaults, not from the saved value: an unticked extension must stay available.
							foreach ( Lighter_Images_Settings::defaults()['extensions'] as $extension ) :
								?>
								<label>
									<input type="checkbox" name="extensions[]" value="<?php echo esc_attr( $extension ); ?>"<?php checked( in_array( $extension, $s['extensions'], true ) ); ?>>
									<?php echo esc_html( strtoupper( $extension ) ); ?>
								</label>
							<?php endforeach; ?>
						</div>
					</div>
				</div>

				<!-- Processing card -->
				<div class="io-card">
					<h3 class="io-card__title"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><?php esc_html_e( 'Processing', 'lighter-images' ); ?></h3>
					<p class="io-card__desc"><?php esc_html_e( 'How and when conversions run on your server.', 'lighter-images' ); ?></p>

					<div class="io-field">
						<div class="io-field__label">
							<label for="method"><?php esc_html_e( 'Engine', 'lighter-images' ); ?></label>
							<?php Lighter_Images_Admin::print_hint( __( 'Imagick is usually better with large files. Auto picks whichever is available.', 'lighter-images' ) ); ?>
						</div>
						<div class="io-field__control">
							<select name="method" id="method">
								<option value="auto" <?php selected( $s['method'], 'auto' ); ?>><?php esc_html_e( 'Auto (prefer Imagick)', 'lighter-images' ); ?></option>
								<option value="imagick" <?php selected( $s['method'], 'imagick' ); ?> <?php disabled( ! $caps['imagick'] ); ?>>Imagick</option>
								<option value="gd" <?php selected( $s['method'], 'gd' ); ?> <?php disabled( ! $caps['gd'] ); ?>>GD</option>
							</select>
						</div>
					</div>

					<div class="io-field">
						<div class="io-field__label"><?php esc_html_e( 'Convert on upload', 'lighter-images' ); ?></div>
						<div class="io-field__control">
							<label>
								<input type="checkbox" name="upload_convert" value="1" <?php checked( (int) $s['upload_convert'], 1 ); ?>>
								<?php esc_html_e( 'Enqueue automatically on new uploads', 'lighter-images' ); ?>
							</label>
							<p class="io-field__help"><?php esc_html_e( 'Runs in the background via cron. Upload itself stays snappy.', 'lighter-images' ); ?></p>
						</div>
					</div>

					<div class="io-field">
						<div class="io-field__label"><?php esc_html_e( 'Skip if output is larger', 'lighter-images' ); ?></div>
						<div class="io-field__control">
							<label>
								<input type="checkbox" name="skip_larger" value="1" <?php checked( (int) $s['skip_larger'], 1 ); ?>>
								<?php esc_html_e( 'Discard the converted file if it is not smaller than the original', 'lighter-images' ); ?>
							</label>
						</div>
					</div>

					<div class="io-field">
						<div class="io-field__label">
							<label for="max_source_mb"><?php esc_html_e( 'Max source size', 'lighter-images' ); ?></label>
							<?php Lighter_Images_Admin::print_hint( __( 'Files above this are skipped before loading, to avoid PHP OOM on huge originals.', 'lighter-images' ) ); ?>
						</div>
						<div class="io-field__control">
							<input type="number" name="max_source_mb" id="max_source_mb" min="1" max="1024" step="1" value="<?php echo esc_attr( (string) $s['max_source_mb'] ); ?>">
							<span class="io-unit">MB</span>
							<label style="display:block;margin-top:8px">
								<input type="checkbox" name="force_large" value="1" <?php checked( (int) $s['force_large'], 1 ); ?>>
								<?php esc_html_e( 'Force convert anyway (may crash PHP)', 'lighter-images' ); ?>
							</label>
						</div>
					</div>
				</div>

				<!-- Serving card -->
				<div class="io-card">
					<h3 class="io-card__title"><span class="dashicons dashicons-networking" aria-hidden="true"></span><?php esc_html_e( 'Serving', 'lighter-images' ); ?></h3>
					<p class="io-card__desc"><?php esc_html_e( 'Which variant visitors get. Original URLs never change.', 'lighter-images' ); ?></p>

					<div class="io-field">
						<div class="io-field__label">
							<label for="serve_method"><?php esc_html_e( 'Method', 'lighter-images' ); ?></label>
							<?php Lighter_Images_Admin::print_hint( __( 'Apache mod_rewrite is the recommended default. For Nginx, switch to None and see the snippet in Tools.', 'lighter-images' ) ); ?>
						</div>
						<div class="io-field__control">
							<select name="serve_method" id="serve_method">
								<option value="rewrite" <?php selected( $s['serve_method'], 'rewrite' ); ?>><?php esc_html_e( 'Apache rewrite (.htaccess)', 'lighter-images' ); ?></option>
								<option value="none" <?php selected( $s['serve_method'], 'none' ); ?>><?php esc_html_e( 'None — I handle it (Nginx, custom, CDN)', 'lighter-images' ); ?></option>
							</select>
							<p class="io-field__help"><?php esc_html_e( 'Browsers that support AVIF get AVIF; others get WebP; the rest get the original.', 'lighter-images' ); ?></p>
						</div>
					</div>
				</div>

				<!-- Logging card -->
				<div class="io-card">
					<h3 class="io-card__title"><span class="dashicons dashicons-media-text" aria-hidden="true"></span><?php esc_html_e( 'Logging', 'lighter-images' ); ?></h3>
					<div class="io-field">
						<div class="io-field__label"><?php esc_html_e( 'Error log', 'lighter-images' ); ?></div>
						<div class="io-field__control">
							<label>
								<input type="checkbox" name="log_enabled" value="1" <?php checked( (int) $s['log_enabled'], 1 ); ?>>
								<?php esc_html_e( 'Write errors and skips to the database log', 'lighter-images' ); ?>
							</label>
							<label style="display:block;margin-top:8px">
								<?php esc_html_e( 'Keep at most', 'lighter-images' ); ?>
								<input type="number" name="log_max_rows" min="10" max="100000" step="10" value="<?php echo esc_attr( (string) $s['log_max_rows'] ); ?>">
								<?php esc_html_e( 'rows', 'lighter-images' ); ?>
							</label>
						</div>
					</div>
				</div>
			</div>

			<!-- Danger zone -->
			<div class="io-card io-card--danger">
				<h3 class="io-card__title"><span class="dashicons dashicons-warning" aria-hidden="true"></span><?php esc_html_e( 'Danger zone', 'lighter-images' ); ?></h3>
				<div class="io-field">
					<div class="io-field__label"><?php esc_html_e( 'Delete originals', 'lighter-images' ); ?></div>
					<div class="io-field__control">
						<label>
							<input type="checkbox" name="delete_originals" value="1" <?php checked( (int) $s['delete_originals'], 1 ); ?>>
							<?php esc_html_e( 'Delete JPG/PNG/GIF once all enabled formats exist', 'lighter-images' ); ?>
						</label>
						<?php // Nothing in the plugin can undo this, so the consequences are spelled out before the box is ticked. ?>
						<p class="io-field__help">
							<strong><?php esc_html_e( 'Warning:', 'lighter-images' ); ?></strong>
							<?php esc_html_e( 'Once the originals are deleted, your pictures exist only as the converted files. Visitors reach those files through the rules this plugin writes, so the pictures stop loading when you switch the plugin off, and a browser that supports neither WebP nor AVIF shows nothing. Make a backup first, because the plugin cannot bring the originals back.', 'lighter-images' ); ?>
						</p>
					</div>
				</div>
			</div>

			<p class="submit">
				<button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Save changes', 'lighter-images' ); ?></button>
			</p>
		</form>
		<?php
	}
}
