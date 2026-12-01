<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Image_Optim_Tab_Queue {

	public function render(): void {
		$filter = isset( $_GET['status'] ) ? sanitize_key( (string) $_GET['status'] ) : '';
		if ( ! in_array( $filter, [ '', 'pending', 'processing', 'done', 'failed', 'skipped' ], true ) ) {
			$filter = '';
		}

		$stats = Image_Optim_Queue::stats();
		$rows  = Image_Optim_Queue::recent( $filter, 200 );
		$base  = admin_url( 'upload.php?page=image-optimalization&tab=queue' );

		$filters = [
			''           => __( 'All', 'image-optimalization' ),
			'pending'    => __( 'Pending', 'image-optimalization' ),
			'processing' => __( 'Processing', 'image-optimalization' ),
			'done'       => __( 'Done', 'image-optimalization' ),
			'skipped'    => __( 'Skipped', 'image-optimalization' ),
			'failed'     => __( 'Failed', 'image-optimalization' ),
		];
		?>
		<div class="io-card">
			<h3 class="io-card__title"><span class="dashicons dashicons-list-view" aria-hidden="true"></span><?php esc_html_e( 'Queue rows', 'image-optimalization' ); ?></h3>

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
				<button type="button" class="button" id="image-optim-retry-failed"><?php esc_html_e( 'Retry failed', 'image-optimalization' ); ?></button>
				<button type="button" class="button" id="image-optim-clear-done"><?php esc_html_e( 'Clear done & skipped', 'image-optimalization' ); ?></button>
				<button type="button" class="button button-link-delete" id="image-optim-reset-all"><?php esc_html_e( 'Reset whole queue', 'image-optimalization' ); ?></button>
			</p>

			<table class="widefat striped io-queue-table">
				<thead>
					<tr>
						<th style="width:60px">ID</th>
						<th><?php esc_html_e( 'File', 'image-optimalization' ); ?></th>
						<th style="width:70px"><?php esc_html_e( 'Fmt', 'image-optimalization' ); ?></th>
						<th style="width:110px"><?php esc_html_e( 'Status', 'image-optimalization' ); ?></th>
						<th style="width:60px"><?php esc_html_e( 'Tries', 'image-optimalization' ); ?></th>
						<th style="width:180px"><?php esc_html_e( 'Size before → after', 'image-optimalization' ); ?></th>
						<th><?php esc_html_e( 'Message', 'image-optimalization' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $rows ) : ?>
						<tr><td colspan="7"><em><?php esc_html_e( 'Nothing in this filter.', 'image-optimalization' ); ?></em></td></tr>
					<?php else : ?>
						<?php foreach ( $rows as $r ) : ?>
							<tr>
								<td><?php echo (int) $r['id']; ?></td>
								<td><code><?php echo esc_html( self::shorten_path( (string) $r['source_path'] ) ); ?></code></td>
								<td><?php echo esc_html( strtoupper( (string) $r['target_format'] ) ); ?></td>
								<td><span class="io-badge io-badge--<?php echo esc_attr( (string) $r['status'] ); ?>"><?php echo esc_html( (string) $r['status'] ); ?></span></td>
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
		$path = wp_normalize_path( $path );
		// Paths from the Media Library are stored as WordPress spells them, paths from a folder scan are real paths.
		foreach ( [ Image_Optim_Folders::root(), wp_normalize_path( ABSPATH ) ] as $root ) {
			$root = trailingslashit( $root );
			if ( strpos( $path, $root ) === 0 ) {
				return (string) substr( $path, strlen( $root ) );
			}
		}
		return $path;
	}
}
