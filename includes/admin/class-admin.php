<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Jaksar_Converter_Admin {

	private const PAGE_SLUG = 'jaksar-webp-avif-converter';

	private string $hook_suffix = '';

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_filter( 'plugin_action_links_' . JAKSAR_CONVERTER_BASENAME, [ $this, 'action_links' ] );
	}

	public function menu(): void {
		$this->hook_suffix = (string) add_submenu_page(
			'upload.php',
			__( 'JakSar WebP & AVIF Converter', 'jaksar-webp-avif-converter' ),
			__( 'JakSar WebP & AVIF Converter', 'jaksar-webp-avif-converter' ),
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
		$settings = '<a href="' . esc_url( admin_url( 'upload.php?page=' . self::PAGE_SLUG ) ) . '">' . esc_html__( 'Settings', 'jaksar-webp-avif-converter' ) . '</a>';
		array_unshift( $links, $settings );
		return $links;
	}

	public function enqueue( string $hook ): void {
		// The column of the Media Library list.
		if ( 'upload.php' === $hook ) {
			wp_enqueue_style( 'jaksar-converter-media', JAKSAR_CONVERTER_URL . 'assets/media-library.css', [], JAKSAR_CONVERTER_VERSION );
			return;
		}

		if ( $hook !== $this->hook_suffix ) {
			return;
		}
		wp_enqueue_style(
			'jaksar-converter-jstree',
			JAKSAR_CONVERTER_URL . 'assets/jstree/themes/default/style.min.css',
			[],
			'3.3.17'
		);
		wp_enqueue_style(
			'jaksar-converter-admin',
			JAKSAR_CONVERTER_URL . 'assets/admin.css',
			[ 'jaksar-converter-jstree' ],
			JAKSAR_CONVERTER_VERSION
		);
		wp_enqueue_script(
			'jaksar-converter-jstree',
			JAKSAR_CONVERTER_URL . 'assets/jstree/jstree.min.js',
			[ 'jquery' ],
			'3.3.17',
			true
		);
		wp_enqueue_script(
			'jaksar-converter-admin',
			JAKSAR_CONVERTER_URL . 'assets/admin.js',
			[ 'jquery', 'jaksar-converter-jstree' ],
			JAKSAR_CONVERTER_VERSION,
			true
		);
		wp_localize_script( 'jaksar-converter-admin', 'JaksarConverter', [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( Jaksar_Converter_Ajax_Worker::NONCE ),
			'strings' => [
				'starting'        => __( 'Starting…', 'jaksar-webp-avif-converter' ),
				'idle'            => __( 'Queue is empty. Done.', 'jaksar-webp-avif-converter' ),
				'working'         => __( 'Working…', 'jaksar-webp-avif-converter' ),
				'background'      => __( 'Working in the background…', 'jaksar-webp-avif-converter' ),
				'stopping'        => __( 'Stopping…', 'jaksar-webp-avif-converter' ),
				'stopped'         => __( 'Stopped.', 'jaksar-webp-avif-converter' ),
				'expired'         => __( 'This page has expired. Please reload it.', 'jaksar-webp-avif-converter' ),
				'unknownError'    => __( 'unknown error', 'jaksar-webp-avif-converter' ),
				'runDone'         => __( '— done —', 'jaksar-webp-avif-converter' ),
				// The labels in front of the lines of the log.
				'kinds'           => [
					'info' => __( 'Info', 'jaksar-webp-avif-converter' ),
					'ok'   => __( 'OK', 'jaksar-webp-avif-converter' ),
					'skip' => __( 'Skipped', 'jaksar-webp-avif-converter' ),
					'fail' => __( 'Failed', 'jaksar-webp-avif-converter' ),
				],
				'error'           => __( 'Error: ', 'jaksar-webp-avif-converter' ),
				'confirmReset'    => __( 'This will empty the queue. Continue?', 'jaksar-webp-avif-converter' ),
				'noFoldersPicked' => __( 'Pick at least one folder in the tree.', 'jaksar-webp-avif-converter' ),
				'scanning'        => __( 'Scanning folders…', 'jaksar-webp-avif-converter' ),
				/* translators: 1: number of files looked at, 2: number of images added to the queue */
				'scannedTpl'      => __( 'Scanned %1$d files, enqueued %2$d images.', 'jaksar-webp-avif-converter' ),
				/* translators: %d: number of images added to the queue */
				'enqueuedTpl'     => __( 'Enqueued %d items.', 'jaksar-webp-avif-converter' ),
				'nothingNew'      => __( 'Nothing new to enqueue.', 'jaksar-webp-avif-converter' ),
				/* translators: %s: time that is left, for example "3 min" */
				'etaSeconds'      => __( '%s left', 'jaksar-webp-avif-converter' ),
				'queueReady'      => __( 'Queue ready — press "Start converting".', 'jaksar-webp-avif-converter' ),
				'allCaughtUp'     => __( 'All caught up. No pending items.', 'jaksar-webp-avif-converter' ),
				'copied'          => __( '✓ Copied', 'jaksar-webp-avif-converter' ),
				'copyHint'        => __( 'Press Ctrl+C', 'jaksar-webp-avif-converter' ),
			],
		] );
	}

	/**
	 * With plain permalinks WordPress writes nothing between its markers in .htaccess, and so neither our rules.
	 */
	private function render_permalink_notice(): void {
		if ( 'rewrite' !== Jaksar_Converter_Settings::get( 'serve_method' ) || '' !== (string) get_option( 'permalink_structure' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning inline"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'Visitors still get the original images: with plain permalinks, WordPress writes no rules to .htaccess.', 'jaksar-webp-avif-converter' ),
			esc_url( admin_url( 'options-permalink.php' ) ),
			esc_html__( 'Choose another permalink structure', 'jaksar-webp-avif-converter' )
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( (string) $_GET['tab'] ) : 'general';
		if ( ! in_array( $tab, [ 'general', 'bulk', 'queue', 'tools' ], true ) ) {
			$tab = 'general';
		}

		if ( $tab === 'general' && isset( $_POST['jaksar_converter_general_submit'] ) ) {
			check_admin_referer( 'jaksar_converter_general' );

			// Only the fields of the form. Jaksar_Converter_Settings::sanitize() checks each of them against what it may be.
			$input = [];
			foreach ( array_keys( Jaksar_Converter_Settings::defaults() ) as $key ) {
				if ( isset( $_POST[ $key ] ) ) {
					$input[ $key ] = map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_text_field' );
				}
			}
			Jaksar_Converter_Settings::save( $input );
			Jaksar_Converter_Server_Config::flush();
			// What the last check found was about the settings before these.
			Jaksar_Converter_Serving_Check::forget();
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'jaksar-webp-avif-converter' ) . '</p></div>';
		}

		echo '<div class="wrap jaksar-converter-wrap">';
		$this->render_hero();
		$this->render_permalink_notice();
		$this->render_dashbar();
		$this->render_tabs( $tab );

		switch ( $tab ) {
			case 'bulk':
				require JAKSAR_CONVERTER_DIR . 'includes/admin/class-tab-bulk.php';
				( new Jaksar_Converter_Tab_Bulk() )->render();
				break;
			case 'queue':
				require JAKSAR_CONVERTER_DIR . 'includes/admin/class-tab-queue.php';
				( new Jaksar_Converter_Tab_Queue() )->render();
				break;
			case 'tools':
				require JAKSAR_CONVERTER_DIR . 'includes/admin/class-tab-tools.php';
				( new Jaksar_Converter_Tab_Tools() )->render();
				break;
			case 'general':
			default:
				require JAKSAR_CONVERTER_DIR . 'includes/admin/class-tab-general.php';
				( new Jaksar_Converter_Tab_General() )->render();
		}

		echo '</div>';
	}

	/**
	 * Gradient hero header with plugin logo, title, tagline and primary CTA.
	 */
	private function render_hero(): void {
		$icon_url = JAKSAR_CONVERTER_URL . 'assets/icon.svg';
		$bulk     = admin_url( 'upload.php?page=' . self::PAGE_SLUG . '&tab=bulk' );
		$stats    = Jaksar_Converter_Queue::stats();
		$pending  = (int) $stats['pending'];
		?>
		<div class="io-hero">
			<div class="io-hero__logo">
				<img src="<?php echo esc_url( $icon_url ); ?>" alt="" width="64" height="64">
			</div>
			<div class="io-hero__text">
				<div class="io-hero__titlebar">
					<h1 class="io-hero__title"><?php esc_html_e( 'JakSar WebP & AVIF Converter', 'jaksar-webp-avif-converter' ); ?></h1>
					<span class="io-hero__version">v<?php echo esc_html( JAKSAR_CONVERTER_VERSION ); ?></span>
				</div>
				<p class="io-hero__tagline">
					<?php esc_html_e( 'Convert JPG / PNG / GIF to WebP and AVIF. Stable on large files, no cloud, no API keys.', 'jaksar-webp-avif-converter' ); ?>
				</p>
			</div>
			<div class="io-hero__cta">
				<a href="<?php echo esc_url( $bulk ); ?>" class="io-btn io-btn--hero">
					<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
					<span>
						<?php if ( $pending > 0 ) : ?>
							<?php
							/* translators: %s: number of images waiting in the queue */
							printf( esc_html__( 'Convert %s pending', 'jaksar-webp-avif-converter' ), '<strong>' . esc_html( number_format_i18n( $pending ) ) . '</strong>' );
							?>
						<?php else : ?>
							<?php esc_html_e( 'Bulk Convert', 'jaksar-webp-avif-converter' ); ?>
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
		$stats   = Jaksar_Converter_Queue::stats();
		$savings = size_format( Jaksar_Converter_Queue::total_savings() ) ?: '0 B';
		$pending = (int) $stats['pending'];
		?>
		<div class="io-dashbar" data-io-dashbar>
			<div class="io-dashbar__cell is-savings">
				<span class="io-dashbar__icon dashicons dashicons-database-view" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Saved', 'jaksar-webp-avif-converter' ); ?></span>
					<span class="io-dashbar__value" data-stat="savings"><?php echo esc_html( $savings ); ?></span>
				</span>
			</div>
			<div class="io-dashbar__cell is-done">
				<span class="io-dashbar__icon dashicons dashicons-yes-alt" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Done', 'jaksar-webp-avif-converter' ); ?></span>
					<span class="io-dashbar__value" data-stat="done"><?php echo esc_html( number_format_i18n( (int) $stats['done'] ) ); ?></span>
				</span>
			</div>
			<div class="io-dashbar__cell is-pending">
				<span class="io-dashbar__icon dashicons dashicons-clock" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Pending', 'jaksar-webp-avif-converter' ); ?></span>
					<span class="io-dashbar__value" data-stat="pending"><?php echo esc_html( number_format_i18n( $pending ) ); ?></span>
				</span>
			</div>
			<div class="io-dashbar__cell is-processing">
				<span class="io-dashbar__icon dashicons dashicons-update" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Processing', 'jaksar-webp-avif-converter' ); ?></span>
					<span class="io-dashbar__value">
						<span class="io-pulse-dot" data-processing-dot style="display:none"></span><span data-stat="processing"><?php echo esc_html( number_format_i18n( (int) $stats['processing'] ) ); ?></span>
					</span>
				</span>
			</div>
			<div class="io-dashbar__cell is-skipped">
				<span class="io-dashbar__icon dashicons dashicons-controls-skipforward" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Skipped', 'jaksar-webp-avif-converter' ); ?></span>
					<span class="io-dashbar__value" data-stat="skipped"><?php echo esc_html( number_format_i18n( (int) $stats['skipped'] ) ); ?></span>
				</span>
			</div>
			<div class="io-dashbar__cell is-failed">
				<span class="io-dashbar__icon dashicons dashicons-warning" aria-hidden="true"></span>
				<span class="io-dashbar__body">
					<span class="io-dashbar__label"><?php esc_html_e( 'Failed', 'jaksar-webp-avif-converter' ); ?></span>
					<span class="io-dashbar__value" data-stat="failed"><?php echo esc_html( number_format_i18n( (int) $stats['failed'] ) ); ?></span>
				</span>
			</div>
		</div>
		<?php
	}

	private function render_tabs( string $current ): void {
		$tabs = [
			'general' => [ __( 'Settings', 'jaksar-webp-avif-converter' ),    'admin-settings' ],
			'bulk'    => [ __( 'Bulk Convert', 'jaksar-webp-avif-converter' ), 'images-alt2' ],
			'queue'   => [ __( 'Queue', 'jaksar-webp-avif-converter' ),        'list-view' ],
			'tools'   => [ __( 'Tools', 'jaksar-webp-avif-converter' ),        'admin-tools' ],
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
	 * Prints a small ℹ tooltip next to a setting label.
	 */
	public static function print_hint( string $text ): void {
		printf( '<span class="io-hint" tabindex="0" data-tip="%s">i</span>', esc_attr( $text ) );
	}
}
