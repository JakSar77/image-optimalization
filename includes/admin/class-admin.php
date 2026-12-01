<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Image_Optim_Admin {

	private const PAGE_SLUG = 'image-optimalization';

	private string $hook_suffix = '';

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_filter( 'plugin_action_links_' . IMAGE_OPTIM_BASENAME, [ $this, 'action_links' ] );
	}

	public function menu(): void {
		$this->hook_suffix = (string) add_submenu_page(
			'upload.php',
			__( 'Image Optimalization', 'image-optimalization' ),
			__( 'Image Optimalization', 'image-optimalization' ),
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render_page' ]
		);
	}

	/**
	 * @param array<string,string> $links
	 * @return array<string,string>
	 */
	public function action_links( array $links ): array {
		$settings = '<a href="' . esc_url( admin_url( 'upload.php?page=' . self::PAGE_SLUG ) ) . '">' . esc_html__( 'Settings', 'image-optimalization' ) . '</a>';
		array_unshift( $links, $settings );
		return $links;
	}

	public function enqueue( string $hook ): void {
		if ( $hook !== $this->hook_suffix ) {
			return;
		}
		wp_enqueue_style(
			'image-optim-jstree',
			IMAGE_OPTIM_URL . 'assets/jstree/themes/default/style.min.css',
			[],
			'3.3.17'
		);
		wp_enqueue_style(
			'image-optim-admin',
			IMAGE_OPTIM_URL . 'assets/admin.css',
			[ 'image-optim-jstree' ],
			IMAGE_OPTIM_VERSION
		);
		wp_enqueue_script(
			'image-optim-jstree',
			IMAGE_OPTIM_URL . 'assets/jstree/jstree.min.js',
			[ 'jquery' ],
			'3.3.17',
			true
		);
		wp_enqueue_script(
			'image-optim-admin',
			IMAGE_OPTIM_URL . 'assets/admin.js',
			[ 'jquery', 'image-optim-jstree' ],
			IMAGE_OPTIM_VERSION,
			true
		);
		wp_localize_script( 'image-optim-admin', 'ImageOptim', [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( Image_Optim_Ajax_Worker::NONCE ),
			'strings' => [
				'starting'        => __( 'Starting…', 'image-optimalization' ),
				'idle'            => __( 'Queue is empty. Done.', 'image-optimalization' ),
				'working'         => __( 'Working…', 'image-optimalization' ),
				'stopped'         => __( 'Stopped.', 'image-optimalization' ),
				'error'           => __( 'Error: ', 'image-optimalization' ),
				'confirmReset'    => __( 'This will empty the queue. Continue?', 'image-optimalization' ),
				'noFoldersPicked' => __( 'Pick at least one folder in the tree.', 'image-optimalization' ),
				'scanning'        => __( 'Scanning folders…', 'image-optimalization' ),
				'scannedTpl'      => __( 'Scanned %1$d files, enqueued %2$d images.', 'image-optimalization' ),
				'enqueuedTpl'     => __( 'Enqueued %d items.', 'image-optimalization' ),
				'nothingNew'      => __( 'Nothing new to enqueue.', 'image-optimalization' ),
				'etaSeconds'      => __( '%s left', 'image-optimalization' ),
				'queueReady'      => __( 'Queue ready — press "Start converting".', 'image-optimalization' ),
				'allCaughtUp'     => __( 'All caught up. No pending items.', 'image-optimalization' ),
				'copied'          => __( '✓ Copied', 'image-optimalization' ),
				'copyHint'        => __( 'Press Ctrl+C', 'image-optimalization' ),
			],
		] );
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( (string) $_GET['tab'] ) : 'general';
		if ( ! in_array( $tab, [ 'general', 'bulk', 'queue', 'tools' ], true ) ) {
			$tab = 'general';
		}

		if ( $tab === 'general' && isset( $_POST['image_optim_general_submit'] ) ) {
			check_admin_referer( 'image_optim_general' );
			Image_Optim_Settings::save( $_POST );
			Image_Optim_Server_Config::flush();
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'image-optimalization' ) . '</p></div>';
		}

		echo '<div class="wrap image-optim-wrap">';
		$this->render_hero();
		$this->render_dashbar();
		$this->render_tabs( $tab );

		switch ( $tab ) {
			case 'bulk':
				require IMAGE_OPTIM_DIR . 'includes/admin/class-tab-bulk.php';
				( new Image_Optim_Tab_Bulk() )->render();
				break;
			case 'queue':
				require IMAGE_OPTIM_DIR . 'includes/admin/class-tab-queue.php';
				( new Image_Optim_Tab_Queue() )->render();
				break;
			case 'tools':
				require IMAGE_OPTIM_DIR . 'includes/admin/class-tab-tools.php';
				( new Image_Optim_Tab_Tools() )->render();
				break;
			case 'general':
			default:
				require IMAGE_OPTIM_DIR . 'includes/admin/class-tab-general.php';
				( new Image_Optim_Tab_General() )->render();
		}

		echo '</div>';
	}

	/**
	 * Gradient hero header with plugin logo, title, tagline and primary CTA.
	 */
	private function render_hero(): void {
		$icon_url = IMAGE_OPTIM_URL . 'assets/icon.svg';
		$bulk     = admin_url( 'upload.php?page=' . self::PAGE_SLUG . '&tab=bulk' );
		$stats    = Image_Optim_Queue::stats();
		$pending  = (int) $stats['pending'];
		?>
		<div class="io-hero">
			<div class="io-hero__logo">
				<img src="<?php echo esc_url( $icon_url ); ?>" alt="" width="64" height="64">
			</div>
			<div class="io-hero__text">
				<div class="io-hero__titlebar">
					<h1 class="io-hero__title"><?php esc_html_e( 'Image Optimalization', 'image-optimalization' ); ?></h1>
					<span class="io-hero__version">v<?php echo esc_html( IMAGE_OPTIM_VERSION ); ?></span>
				</div>
				<p class="io-hero__tagline">
					<?php esc_html_e( 'Convert JPG / PNG / GIF to WebP and AVIF. Stable on large files, no cloud, no API keys.', 'image-optimalization' ); ?>
				</p>
			</div>
			<div class="io-hero__cta">
				<a href="<?php echo esc_url( $bulk ); ?>" class="io-btn io-btn--hero">
					<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
					<span>
						<?php if ( $pending > 0 ) : ?>
							<?php printf( esc_html__( 'Convert %s pending', 'image-optimalization' ), '<strong>' . esc_html( number_format_i18n( $pending ) ) . '</strong>' ); ?>
						<?php else : ?>
							<?php esc_html_e( 'Bulk Convert', 'image-optimalization' ); ?>
						<?php endif; ?>
					</span>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * Always-visible stats bar. Numbers update live via JS polling.
	 */
	private function render_dashbar(): void {
		$stats   = Image_Optim_Queue::stats();
		$savings = size_format( Image_Optim_Queue::total_savings() ) ?: '0 B';
		$pending = (int) $stats['pending'];
		?>
		<div class="io-dashbar" data-io-dashbar>
			<div class="io-dashbar__cell is-savings">
				<span class="io-dashbar__icon dashicons dashicons-database-view" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Saved', 'image-optimalization' ); ?></span>
					<span class="io-dashbar__value" data-stat="savings"><?php echo esc_html( $savings ); ?></span>
				</span>
			</div>
			<div class="io-dashbar__cell is-done">
				<span class="io-dashbar__icon dashicons dashicons-yes-alt" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Done', 'image-optimalization' ); ?></span>
					<span class="io-dashbar__value" data-stat="done"><?php echo esc_html( number_format_i18n( (int) $stats['done'] ) ); ?></span>
				</span>
			</div>
			<div class="io-dashbar__cell is-pending">
				<span class="io-dashbar__icon dashicons dashicons-clock" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Pending', 'image-optimalization' ); ?></span>
					<span class="io-dashbar__value" data-stat="pending"><?php echo esc_html( number_format_i18n( $pending ) ); ?></span>
				</span>
			</div>
			<div class="io-dashbar__cell is-processing">
				<span class="io-dashbar__icon dashicons dashicons-update" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Processing', 'image-optimalization' ); ?></span>
					<span class="io-dashbar__value">
						<span class="io-pulse-dot" data-processing-dot style="display:none"></span><span data-stat="processing"><?php echo esc_html( number_format_i18n( (int) $stats['processing'] ) ); ?></span>
					</span>
				</span>
			</div>
			<div class="io-dashbar__cell is-skipped">
				<span class="io-dashbar__icon dashicons dashicons-controls-skipforward" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Skipped', 'image-optimalization' ); ?></span>
					<span class="io-dashbar__value" data-stat="skipped"><?php echo esc_html( number_format_i18n( (int) $stats['skipped'] ) ); ?></span>
				</span>
			</div>
			<div class="io-dashbar__cell is-failed">
				<span class="io-dashbar__icon dashicons dashicons-warning" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Failed', 'image-optimalization' ); ?></span>
					<span class="io-dashbar__value" data-stat="failed"><?php echo esc_html( number_format_i18n( (int) $stats['failed'] ) ); ?></span>
				</span>
			</div>
		</div>
		<?php
	}

	private function render_tabs( string $current ): void {
		$tabs = [
			'general' => [ __( 'Settings', 'image-optimalization' ),    'admin-settings' ],
			'bulk'    => [ __( 'Bulk Convert', 'image-optimalization' ), 'images-alt2' ],
			'queue'   => [ __( 'Queue', 'image-optimalization' ),        'list-view' ],
			'tools'   => [ __( 'Tools', 'image-optimalization' ),        'admin-tools' ],
		];
		echo '<h2 class="nav-tab-wrapper io-tabs">';
		foreach ( $tabs as $slug => $meta ) {
			[ $label, $icon ] = $meta;
			$class = 'nav-tab' . ( $slug === $current ? ' nav-tab-active' : '' );
			$url   = add_query_arg( [ 'page' => self::PAGE_SLUG, 'tab' => $slug ], admin_url( 'upload.php' ) );
			printf(
				'<a class="%s" href="%s"><span class="dashicons dashicons-%s" aria-hidden="true"></span>%s</a>',
				esc_attr( $class ),
				esc_url( $url ),
				esc_attr( $icon ),
				esc_html( $label )
			);
		}
		echo '</h2>';
	}

	/**
	 * Small helper for emitting a ℹ tooltip next to a setting label.
	 */
	public static function hint( string $text ): string {
		return '<span class="io-hint" tabindex="0" data-tip="' . esc_attr( $text ) . '">i</span>';
	}
}
