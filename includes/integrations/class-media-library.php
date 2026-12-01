<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Two visible touches in the WordPress Media Library:
 *
 * 1. Row action "Regenerate WebP/AVIF" on the Media list screen → enqueues the
 *    attachment and every generated size for re-conversion.
 *
 * 2. A read-only field on the attachment edit screen showing which sizes have
 *    valid .webp/.avif siblings, and how much disk was saved.
 *
 * Cleaning up after a deleted attachment is the job of Lighter_Images_Variants.
 */
final class Lighter_Images_Media_Library {

	private const ACTION = 'lighter_images_regen_attachment';

	public static function register(): void {
		add_filter( 'media_row_actions', [ __CLASS__, 'row_actions' ], 10, 2 );
		add_filter( 'attachment_fields_to_edit', [ __CLASS__, 'attachment_field' ], 10, 2 );
		add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'handle_regen' ] );

		// Extra column on the list-mode Media Library.
		add_filter( 'manage_upload_columns', [ __CLASS__, 'register_column' ] );
		add_action( 'manage_media_custom_column', [ __CLASS__, 'render_column' ], 10, 2 );
	}

	/**
	 * @param array<string,string> $cols
	 * @return array<string,string>
	 */
	public static function register_column( array $cols ): array {
		$cols['lighter_images_status'] = __( 'Optimized', 'lighter-images' );
		return $cols;
	}

	public static function render_column( string $column, int $post_id ): void {
		if ( $column !== 'lighter_images_status' ) {
			return;
		}
		$mime = get_post_mime_type( $post_id );
		if ( ! in_array( $mime, [ 'image/jpeg', 'image/png', 'image/gif' ], true ) ) {
			echo '<span style="color:#9ca3af">—</span>';
			return;
		}

		$file = get_attached_file( $post_id );
		if ( ! $file || ! is_file( $file ) ) {
			echo '<span style="color:#9ca3af">—</span>';
			return;
		}

		// Count siblings across the full-size image and every generated size.
		$paths = [ $file ];
		$meta  = wp_get_attachment_metadata( $post_id );
		if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && ! empty( $meta['file'] ) ) {
			$size_dir = trailingslashit( dirname( $file ) );
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$paths[] = $size_dir . $size['file'];
				}
			}
		}
		$paths = array_unique( $paths );
		$total = count( $paths );

		$webp_have = 0;
		$avif_have = 0;
		foreach ( $paths as $p ) {
			if ( file_exists( $p . '.webp' ) ) { $webp_have++; }
			if ( file_exists( $p . '.avif' ) ) { $avif_have++; }
		}

		$enabled = Lighter_Images_Settings::formats();

		echo '<span class="io-ml-col">';

		if ( in_array( 'webp', $enabled, true ) ) {
			$cls = $webp_have === $total ? 'webp' : ( $webp_have === 0 ? 'missing' : 'webp' );
			/* translators: 1: number of sizes of the image that have a copy in this format, 2: number of all its sizes */
			$title = sprintf( _n( '%1$d of %2$d size', '%1$d of %2$d sizes', $total, 'lighter-images' ), $webp_have, $total );
			printf(
				'<span class="io-ml-row" title="%s"><span class="io-ml-tag %s">WEBP</span> %d/%d</span>',
				esc_attr( $title ),
				esc_attr( $cls ),
				(int) $webp_have,
				(int) $total
			);
		}

		if ( in_array( 'avif', $enabled, true ) ) {
			$cls = $avif_have === $total ? 'avif' : ( $avif_have === 0 ? 'missing' : 'avif' );
			/* translators: 1: number of sizes of the image that have a copy in this format, 2: number of all its sizes */
			$title = sprintf( _n( '%1$d of %2$d size', '%1$d of %2$d sizes', $total, 'lighter-images' ), $avif_have, $total );
			printf(
				'<span class="io-ml-row" title="%s"><span class="io-ml-tag %s">AVIF</span> %d/%d</span>',
				esc_attr( $title ),
				esc_attr( $cls ),
				(int) $avif_have,
				(int) $total
			);
		}

		// Quick action link.
		$needs_work = false;
		foreach ( $enabled as $fmt ) {
			$count = $fmt === 'webp' ? $webp_have : $avif_have;
			if ( $count < $total ) { $needs_work = true; break; }
		}
		// The link leads to admin-post.php, which lets only administrators through.
		if ( $needs_work && current_user_can( 'manage_options' ) ) {
			$url = wp_nonce_url(
				add_query_arg(
					[ 'action' => self::ACTION, 'attachment_id' => $post_id ],
					admin_url( 'admin-post.php' )
				),
				self::ACTION . '_' . $post_id
			);
			printf(
				'<a href="%s">%s</a>',
				esc_url( $url ),
				esc_html__( 'Regenerate', 'lighter-images' )
			);
		}

		echo '</span>';
	}

	/**
	 * @param array<string,string> $actions
	 * @return array<string,string>
	 */
	public static function row_actions( array $actions, \WP_Post $post ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $actions;
		}
		$mime = get_post_mime_type( $post );
		if ( ! in_array( $mime, [ 'image/jpeg', 'image/png', 'image/gif' ], true ) ) {
			return $actions;
		}
		$url = wp_nonce_url(
			add_query_arg(
				[
					'action'        => self::ACTION,
					'attachment_id' => $post->ID,
				],
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $post->ID
		);
		$actions['lighter_images_regen'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $url ),
			esc_html__( 'Regenerate WebP/AVIF', 'lighter-images' )
		);
		return $actions;
	}

	/**
	 * @param array<string,array<string,mixed>> $fields
	 * @return array<string,array<string,mixed>>
	 */
	public static function attachment_field( array $fields, \WP_Post $post ): array {
		$mime = get_post_mime_type( $post );
		if ( ! in_array( $mime, [ 'image/jpeg', 'image/png', 'image/gif' ], true ) ) {
			return $fields;
		}

		$file = get_attached_file( $post->ID );
		if ( ! $file || ! is_file( $file ) ) {
			return $fields;
		}

		$formats = Lighter_Images_Settings::formats();
		$rows    = [];
		$rows[]  = self::row_for( basename( $file ), $file, $formats );

		$meta = wp_get_attachment_metadata( $post->ID );
		if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && ! empty( $meta['file'] ) ) {
			$size_dir = trailingslashit( dirname( $file ) );
			foreach ( $meta['sizes'] as $name => $size ) {
				if ( empty( $size['file'] ) ) {
					continue;
				}
				$rows[] = self::row_for( (string) $name, $size_dir . $size['file'], $formats );
			}
		}

		$html  = '<table style="width:100%;border-collapse:collapse" class="lighter-images-media-field">';
		$html .= '<thead><tr><th style="text-align:left">' . esc_html__( 'Size', 'lighter-images' ) . '</th>';
		foreach ( $formats as $f ) {
			$html .= '<th>' . esc_html( strtoupper( $f ) ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$html .= '<tr><td><code>' . esc_html( $row['label'] ) . '</code></td>';
			foreach ( $formats as $f ) {
				$status = $row['formats'][ $f ] ?? '—';
				$html  .= '<td>' . $status . '</td>';
			}
			$html .= '</tr>';
		}
		$html .= '</tbody></table>';

		if ( current_user_can( 'manage_options' ) ) {
			$regen_url = wp_nonce_url(
				add_query_arg(
					[ 'action' => self::ACTION, 'attachment_id' => $post->ID ],
					admin_url( 'admin-post.php' )
				),
				self::ACTION . '_' . $post->ID
			);
			$html .= '<p style="margin-top:.5em"><a class="button" href="' . esc_url( $regen_url ) . '">' . esc_html__( 'Regenerate WebP/AVIF', 'lighter-images' ) . '</a></p>';
		}

		$fields['lighter_images'] = [
			'label' => __( 'Lighter Images', 'lighter-images' ),
			'input' => 'html',
			'html'  => $html,
		];
		return $fields;
	}

	/**
	 * @param string[] $formats
	 * @return array{label:string,formats:array<string,string>}
	 */
	private static function row_for( string $label, string $path, array $formats ): array {
		$out = [ 'label' => $label, 'formats' => [] ];
		$src_size = is_file( $path ) ? (int) filesize( $path ) : 0;
		foreach ( $formats as $fmt ) {
			$sibling = $path . '.' . $fmt;
			if ( ! is_file( $sibling ) ) {
				$out['formats'][ $fmt ] = '<span style="color:#888">—</span>';
				continue;
			}
			$size = (int) filesize( $sibling );
			$pct  = $src_size > 0 ? round( 100 - ( $size * 100 / $src_size ) ) : 0;
			$out['formats'][ $fmt ] = sprintf(
				'<span style="color:#46b450">✓</span> %s <small>(-%d%%)</small>',
				esc_html( size_format( $size ) ),
				(int) $pct
			);
		}
		return $out;
	}

	public static function handle_regen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'lighter-images' ) );
		}
		$attachment_id = isset( $_GET['attachment_id'] ) ? absint( $_GET['attachment_id'] ) : 0;
		if ( ! $attachment_id ) {
			wp_die( esc_html__( 'Missing attachment.', 'lighter-images' ) );
		}
		check_admin_referer( self::ACTION . '_' . $attachment_id );

		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! is_file( $file ) ) {
			wp_die( esc_html__( 'Attachment file not found.', 'lighter-images' ) );
		}

		$paths = [ $file ];
		$meta  = wp_get_attachment_metadata( $attachment_id );
		if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && ! empty( $meta['file'] ) ) {
			$size_dir = trailingslashit( dirname( $file ) );
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$paths[] = $size_dir . $size['file'];
				}
			}
		}

		// Every copy the rules serve goes, also one in a format the server can no longer write: it would go on showing
		// the image as it was. Only the formats the server writes are made again.
		$served  = (array) Lighter_Images_Settings::get( 'formats' );
		$formats = Lighter_Images_Settings::formats();
		$added   = 0;
		foreach ( array_unique( $paths ) as $p ) {
			// Without a source there is nothing to convert from: its variants are the only copies and stay.
			if ( ! Lighter_Images_Variants::delete_for_rebuild( $p, $served ) ) {
				continue;
			}
			foreach ( $formats as $fmt ) {
				Lighter_Images_Queue::enqueue( str_replace( '\\', '/', $p ), $fmt, $attachment_id, 5 );
				$added++;
			}
		}

		Lighter_Images_Background::wake( 10 );

		$back = wp_get_referer() ?: admin_url( 'upload.php' );
		wp_safe_redirect( add_query_arg( 'lighter_images_regen', $added, $back ) );
		exit;
	}
}
