<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Jaksar_Converter_Tab_Queue {

	public function render(): void {
		// Only filters the list, and only by one of the statuses below.
		$filter = isset( $_GET['status'] ) ? sanitize_key( (string) $_GET['status'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A link that filters a list changes nothing.
		if ( ! in_array( $filter, [ '', 'pending', 'processing', 'done', 'failed', 'skipped' ], true ) ) {
			$filter = '';
		}

		$stats = Jaksar_Converter_Queue::stats();
		$rows  = Jaksar_Converter_Queue::recent( $filter, 200 );
		$base  = admin_url( 'upload.php?page=jaksar-webp-avif-converter&tab=queue' );

		$filters = [
			''           => __( 'All', 'jaksar-webp-avif-converter' ),
			'pending'    => __( 'Pending', 'jaksar-webp-avif-converter' ),
			'processing' => __( 'Processing', 'jaksar-webp-avif-converter' ),
			'done'       => __( 'Done', 'jaksar-webp-avif-converter' ),
			'skipped'    => __( 'Skipped', 'jaksar-webp-avif-converter' ),
			'failed'     => __( 'Failed', 'jaksar-webp-avif-converter' ),
		];
		?>
		<div class="io-card">
			<h3 class="io-card__title"><span class="dashicons dashicons-list-view" aria-hidden="true"></span><?php esc_html_e( 'Queue rows', 'jaksar-webp-avif-converter' ); ?></h3>

			<div class="io-filters">
				<?php foreach ( $filters as $key => $label ) :
					$count = $key === '' ? array_sum( $stats ) : (int) ( $stats[ $key ] ?? 0 );
					$url   = $key === '' ? $base : add_query_arg( 'status', $key, $base );
					$cls   = $key === $filter ? 'current' : '';
				?>
					<a href="<?php echo esc_url( $url ); ?>" class="<?php echo esc_attr( $cls ); ?>">
						<?php echo esc_html( $label ); ?>
						<span class="count"><?php echo (int) $count; ?></span>
					</a>
				<?php endforeach; ?>
			</div>

			<p>
				<button type="button" class="button" id="jaksar-converter-retry-failed"><?php esc_html_e( 'Retry failed', 'jaksar-webp-avif-converter' ); ?></button>
				<button type="button" class="button" id="jaksar-converter-clear-done"><?php esc_html_e( 'Clear done & skipped', 'jaksar-webp-avif-converter' ); ?></button>
				<button type="button" class="button button-link-delete" id="jaksar-converter-reset-all"><?php esc_html_e( 'Reset whole queue', 'jaksar-webp-avif-converter' ); ?></button>
			</p>

			<table class="widefat striped io-queue-table">
				<thead>
					<tr>
						<th style="width:60px"><?php esc_html_e( 'ID', 'jaksar-webp-avif-converter' ); ?></th>
						<th><?php esc_html_e( 'File', 'jaksar-webp-avif-converter' ); ?></th>
						<th style="width:70px"><?php esc_html_e( 'Fmt', 'jaksar-webp-avif-converter' ); ?></th>
						<th style="width:110px"><?php esc_html_e( 'Status', 'jaksar-webp-avif-converter' ); ?></th>
						<th style="width:60px"><?php esc_html_e( 'Tries', 'jaksar-webp-avif-converter' ); ?></th>
						<th style="width:180px"><?php esc_html_e( 'Size before → after', 'jaksar-webp-avif-converter' ); ?></th>
						<th><?php esc_html_e( 'Message', 'jaksar-webp-avif-converter' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $rows ) : ?>
						<tr><td colspan="7"><em><?php esc_html_e( 'Nothing in this filter.', 'jaksar-webp-avif-converter' ); ?></em></td></tr>
					<?php else : ?>
						<?php foreach ( $rows as $r ) : ?>
							<tr>
								<td><?php echo (int) $r['id']; ?></td>
								<td><code><?php echo esc_html( self::shorten_path( (string) $r['source_path'] ) ); ?></code></td>
								<td><?php echo esc_html( strtoupper( (string) $r['target_format'] ) ); ?></td>
								<td><span class="io-badge io-badge--<?php echo esc_attr( (string) $r['status'] ); ?>"><?php echo esc_html( $filters[ (string) $r['status'] ] ?? (string) $r['status'] ); ?></span></td>
								<td><?php echo (int) $r['attempts']; ?></td>
								<td>
									<?php if ( $r['size_before'] && $r['size_after'] ) :
										$diff = (int) $r['size_before'] - (int) $r['size_after'];
										$pct  = $r['size_before'] > 0 ? round( $diff * 100 / $r['size_before'] ) : 0;
									?>
										<?php echo esc_html( size_format( (int) $r['size_before'] ) ); ?>
										→
										<?php echo esc_html( size_format( (int) $r['size_after'] ) ); ?>
										<?php if ( $diff > 0 ) : ?>
											<small style="color:#46b450">(&minus;<?php echo (int) $pct; ?>%)</small>
										<?php endif; ?>
									<?php else : ?>
										<span style="color:#9ca3af">—</span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( (string) ( $r['last_error'] ?? '' ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function shorten_path( string $path ): string {
		$path    = wp_normalize_path( $path );
		$uploads = wp_get_upload_dir();
		// Paths from the Media Library are stored as WordPress spells them, paths from a folder scan are real paths.
		foreach ( [ Jaksar_Converter_Folders::root(), wp_normalize_path( (string) ( $uploads['basedir'] ?? '' ) ) ] as $root ) {
			// Without an uploads folder there is nothing to strip, and "/" would cut the first slash of every path.
			if ( '' === $root ) {
				continue;
			}
			$root = trailingslashit( $root );
			if ( strpos( $path, $root ) === 0 ) {
				return (string) substr( $path, strlen( $root ) );
			}
		}
		return $path;
	}
}
