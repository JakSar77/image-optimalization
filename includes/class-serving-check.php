<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Asks the site for one of its own converted images, the way a browser does, and says whether the right file comes back.
 *
 * Converting an image is only half of the work: the web server has to answer a request for photo.jpg with photo.jpg.avif
 * or photo.jpg.webp. When it does not (Nginx without the snippet, rules that Apache does not read, a cache that ignores
 * the Accept header), nothing breaks and nothing says so: visitors simply keep getting the heavy original.
 *
 * The check reads one image per format and changes nothing. Every request is a plain GET of a file in the uploads folder.
 */
final class Jaksar_Converter_Serving_Check {

	/** Where the last result is kept, so that Site Health can show it without making requests of its own. */
	private const OPTION = 'jaksar_converter_serving_check';

	/** Formats and their types. The order is the order of the rules. */
	private const TYPES = [
		'avif' => 'image/avif',
		'webp' => 'image/webp',
	];

	/** Types of the source images, to tell an original from a copy by what the server answered. */
	private const SOURCE_TYPES = [
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
	];

	/** Headers that only a cache or a CDN in front of the site adds, and who adds them. */
	private const CACHE_HEADERS = [
		'cf-cache-status'   => 'Cloudflare',
		'x-sucuri-cache'    => 'Sucuri',
		'x-varnish'         => 'Varnish',
		'x-litespeed-cache' => 'LiteSpeed Cache',
		'x-cache'           => '',
		'x-proxy-cache'     => '',
	];

	/** Results of the whole check and of its lines. */
	public const STATUS_ERROR       = 'error';
	public const STATUS_WARNING     = 'warning';
	public const STATUS_OK          = 'ok';
	public const STATUS_UNAVAILABLE = 'unavailable';
	public const STATUS_NO_SAMPLE   = 'no-sample';

	/** Seconds one request may take. Up to four are made, and a web page has about half a minute. */
	private const TIMEOUT = 8;

	/**
	 * Runs the check and keeps the result.
	 *
	 * @return array{status:string,summary:string,time:int,checks:array<int,array<string,string>>,advice:string[]}
	 */
	public static function run(): array {
		$result         = self::evaluate();
		$result['time'] = time();

		update_site_option( self::OPTION, $result );

		return $result;
	}

	/**
	 * The result of the last run, or null when there is none.
	 *
	 * @return array{status:string,summary:string,time:int,checks:array<int,array<string,string>>,advice:string[]}|null
	 */
	public static function last(): ?array {
		$stored = get_site_option( self::OPTION, null );

		return is_array( $stored ) && isset( $stored['status'], $stored['summary'], $stored['time'] ) ? $stored : null;
	}

	/**
	 * Forgets the last result, because it was about settings that are no longer there.
	 */
	public static function forget(): void {
		delete_site_option( self::OPTION );
	}

	/**
	 * The result of the last run as a test of Site Health. It makes no request: that page loads all its tests at once.
	 */
	public static function register(): void {
		add_filter( 'site_status_tests', [ self::class, 'add_site_health_test' ] );
	}

	/**
	 * @param mixed $tests Tests of Site Health. Untyped, because other plugins may pass on anything.
	 * @return mixed
	 */
	public static function add_site_health_test( $tests ) {
		// Without a result there is nothing to report, and a test that always asks to be run would nag every site.
		$last = self::last();

		if ( is_array( $tests ) && null !== $last && in_array( $last['status'], [ self::STATUS_OK, self::STATUS_WARNING, self::STATUS_ERROR ], true ) ) {
			$tests['direct']['jaksar_converter_serving'] = [
				'label' => __( 'JakSar WebP & AVIF Converter serves the converted images', 'jaksar-webp-avif-converter' ),
				'test'  => [ self::class, 'site_health_result' ],
			];
		}

		return $tests;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function site_health_result(): array {
		$last   = self::last() ?? [ 'status' => self::STATUS_UNAVAILABLE, 'summary' => '', 'time' => 0, 'advice' => [] ];
		$ok     = self::STATUS_OK === $last['status'];
		$tools  = admin_url( 'upload.php?page=jaksar-webp-avif-converter&tab=tools' );
		$when   = (int) $last['time'] > 0 ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] ) : '';
		$advice = array_map( 'strval', (array) ( $last['advice'] ?? [] ) );

		$description = '<p>' . esc_html( (string) $last['summary'] ) . '</p>';

		foreach ( $advice as $line ) {
			$description .= '<p>' . esc_html( $line ) . '</p>';
		}

		$description .= '<p>' . esc_html(
			/* translators: %s: date and time of the last check */
			sprintf( __( 'Checked on %s.', 'jaksar-webp-avif-converter' ), $when )
		) . '</p>';

		return [
			'label'       => $ok
				? __( 'The converted images are served', 'jaksar-webp-avif-converter' )
				: __( 'The converted images may not reach your visitors', 'jaksar-webp-avif-converter' ),
			'status'      => $ok ? 'good' : 'recommended',
			'badge'       => [
				'label' => __( 'Performance', 'jaksar-webp-avif-converter' ),
				'color' => $ok ? 'green' : 'orange',
			],
			'description' => $description,
			'actions'     => $ok ? '' : sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( $tools ),
				esc_html__( 'Run the check again', 'jaksar-webp-avif-converter' )
			),
			'test'        => 'jaksar_converter_serving',
		];
	}

	/**
	 * @return array{status:string,summary:string,checks:array<int,array<string,string>>,advice:string[]}
	 */
	private static function evaluate(): array {
		$formats = Jaksar_Converter_Settings::formats();

		if ( [] === $formats ) {
			return self::result( self::STATUS_NO_SAMPLE, __( 'No format can be made on this server, so there is nothing to serve.', 'jaksar-webp-avif-converter' ) );
		}

		$checks = [];
		$cache  = '';

		foreach ( $formats as $format ) {
			$sample = self::find_sample( $format );

			if ( null === $sample ) {
				$checks[] = self::line(
					self::STATUS_NO_SAMPLE,
					/* translators: %s: format, WebP or AVIF */
					sprintf( __( '%s: no converted image to ask for yet.', 'jaksar-webp-avif-converter' ), strtoupper( $format ) )
				);
				continue;
			}

			$found = self::check_format( $format, $sample );

			// A site that cannot call itself cannot be judged. One failed request says it for all the others.
			if ( self::STATUS_UNAVAILABLE === $found[0]['status'] ) {
				return self::result( self::STATUS_UNAVAILABLE, $found[0]['message'], [], self::advice_unavailable() );
			}

			array_push( $checks, ...$found );

			if ( '' === $cache ) {
				$cache = self::detect_cache( $sample['headers'] );
			}
		}

		// What the server does about the Vary header is the same for every format: say it once.
		$once = [];

		foreach ( $checks as $line ) {
			$once[ $line['status'] . '|' . $line['message'] ] = $line;
		}

		$checks   = array_values( $once );
		$measured = array_values(
			array_filter(
				$checks,
				static function ( array $line ): bool {
					return self::STATUS_NO_SAMPLE !== $line['status'];
				}
			)
		);

		if ( [] === $measured ) {
			return self::result( self::STATUS_NO_SAMPLE, __( 'Convert at least one image first, then run the check again.', 'jaksar-webp-avif-converter' ), $checks );
		}

		$worst = self::worst( $measured );

		if ( self::STATUS_OK === $worst ) {
			return self::result( self::STATUS_OK, __( 'The server hands out the converted copies.', 'jaksar-webp-avif-converter' ), $checks, self::advice_ok( $cache ) );
		}

		$summary = self::STATUS_ERROR === $worst
			? __( 'Visitors do not get the converted copies. Converting more images will not help until this is fixed.', 'jaksar-webp-avif-converter' )
			: __( 'The copies are handed out, but a cache in front of the site could mix them up.', 'jaksar-webp-avif-converter' );

		return self::result( $worst, $summary, $checks, self::advice( $measured, $cache ) );
	}

	/**
	 * Finds an image that has a usable copy in the format, and the address a browser would use for it.
	 *
	 * The original need not be there: with "Delete originals" the address of the original is answered by the copy alone,
	 * which is what the rules are for.
	 *
	 * @return array{url:string,source_type:string,original_exists:bool,headers:array<string,string>}|null
	 */
	private static function find_sample( string $format ): ?array {
		$upload  = wp_upload_dir( null, false );
		$basedir = isset( $upload['basedir'] ) ? trailingslashit( wp_normalize_path( (string) $upload['basedir'] ) ) : '';
		$baseurl = isset( $upload['baseurl'] ) ? trailingslashit( (string) $upload['baseurl'] ) : '';

		if ( '/' === $basedir || '/' === $baseurl ) {
			return null;
		}

		// Newest first: a recent row is the most likely to still have its file.
		foreach ( Jaksar_Converter_Queue::recent( Jaksar_Converter_Queue::STATUS_DONE, 100 ) as $row ) {
			if ( ( $row['target_format'] ?? '' ) !== $format ) {
				continue;
			}

			$stored    = (string) ( $row['source_path'] ?? '' );
			$path      = wp_normalize_path( $stored );
			$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

			if ( ! isset( self::SOURCE_TYPES[ $extension ] ) || 0 !== strpos( $path, $basedir ) || ! Jaksar_Converter_Folders::contains( $stored ) ) {
				continue;
			}

			if ( ! Jaksar_Converter_Variant_File::is_complete( Jaksar_Converter_Variants::path( $stored, $format ), $format ) ) {
				continue;
			}

			$segments = array_map( 'rawurlencode', explode( '/', substr( $path, strlen( $basedir ) ) ) );

			return [
				'url'             => $baseurl . implode( '/', $segments ),
				'source_type'     => self::SOURCE_TYPES[ $extension ],
				'original_exists' => is_file( $stored ) && filesize( $stored ) > 0,
				'headers'         => [],
			];
		}

		return null;
	}

	/**
	 * Asks for one image as a browser that knows the format, then as one that does not.
	 *
	 * The second request is the one that shows a cache which ignores the Accept header: it gets the copy that the first
	 * request left behind. The address is the plain one visitors use, because a query string would give a cache a
	 * different entry, and the request has no cache headers, because a request that says "no-cache" would walk around
	 * the very cache that is being tested.
	 *
	 * @param array{url:string,source_type:string,original_exists:bool,headers:array<string,string>} $sample Gets the headers of the first answer.
	 * @return array<int,array<string,string>>
	 */
	private static function check_format( string $format, array &$sample ): array {
		$label = strtoupper( $format );
		$type  = self::TYPES[ $format ];
		$lines = [];

		$with = self::fetch( $sample['url'], $type . ',*/*;q=0.5' );

		if ( is_wp_error( $with ) ) {
			return [ self::line( self::STATUS_UNAVAILABLE, $with->get_error_message() ) ];
		}

		$sample['headers'] = $with['headers'];

		if ( 200 !== $with['status'] ) {
			/* translators: 1: format, WebP or AVIF, 2: HTTP status code, for example 404 */
			return [ self::line( self::STATUS_ERROR, sprintf( __( '%1$s: the address of the image answered with status %2$d, not with the file.', 'jaksar-webp-avif-converter' ), $label, $with['status'] ), 'not-served' ) ];
		}

		// The rules never answer with a copy in a format the browser did not ask for. A cache that kept the answer to an
		// earlier request does: here the one to the check of the other format.
		if ( $type !== $with['type'] && in_array( $with['type'], self::TYPES, true ) ) {
			/* translators: 1: format, WebP or AVIF, 2: type the server answered with, for example image/webp */
			return [ self::line( self::STATUS_ERROR, sprintf( __( '%1$s: the server answered with %2$s, a copy in another format. A cache in front of the site ignores the Accept header.', 'jaksar-webp-avif-converter' ), $label, $with['type'] ), 'cache-ignores-accept' ) ];
		}

		if ( $type !== $with['type'] ) {
			$answered = '' === $with['type'] ? __( 'no type', 'jaksar-webp-avif-converter' ) : $with['type'];

			/* translators: 1: format, WebP or AVIF, 2: type the server answered with, for example image/jpeg */
			return [ self::line( self::STATUS_ERROR, sprintf( __( '%1$s: the copy exists, but the server answered with %2$s.', 'jaksar-webp-avif-converter' ), $label, $answered ), 'not-served' ) ];
		}

		/* translators: %s: format, WebP or AVIF */
		$lines[] = self::line( self::STATUS_OK, sprintf( __( '%s: a browser that understands it gets the converted copy.', 'jaksar-webp-avif-converter' ), $label ) );

		// The same for every format, so evaluate() keeps one of these lines.
		if ( ! self::varies_by_accept( $with['vary'] ) ) {
			$lines[] = self::line( self::STATUS_WARNING, __( 'The answer with a converted copy does not say that it depends on the Accept header (no "Vary: Accept").', 'jaksar-webp-avif-converter' ), 'no-vary' );
		}

		// With "Delete originals" there is no original to compare with.
		if ( ! $sample['original_exists'] ) {
			return $lines;
		}

		$without = self::fetch( $sample['url'], '*/*' );

		if ( is_wp_error( $without ) || 200 !== $without['status'] ) {
			return $lines;
		}

		if ( in_array( $without['type'], self::TYPES, true ) ) {
			/* translators: %s: format, WebP or AVIF */
			$lines[] = self::line( self::STATUS_ERROR, sprintf( __( '%s: a browser that does not ask for it got the converted copy as well. A cache in front of the site ignores the Accept header.', 'jaksar-webp-avif-converter' ), $label ), 'cache-ignores-accept' );
			return $lines;
		}

		if ( $without['type'] === $sample['source_type'] ) {
			/* translators: %s: format, WebP or AVIF */
			$lines[] = self::line( self::STATUS_OK, sprintf( __( '%s: a browser that does not ask for it gets the original.', 'jaksar-webp-avif-converter' ), $label ) );

			if ( ! self::varies_by_accept( $without['vary'] ) ) {
				$lines[] = self::line( self::STATUS_WARNING, __( 'The original is answered without "Vary: Accept", so a cache could keep it for browsers that ask for the copy.', 'jaksar-webp-avif-converter' ), 'no-vary' );
			}
		}

		return $lines;
	}

	/**
	 * One GET with the given Accept header. Only the headers of the answer are used.
	 *
	 * @return array{status:int,type:string,vary:string,headers:array<string,string>}|WP_Error
	 */
	private static function fetch( string $url, string $accept ) {
		$response = wp_remote_get(
			$url,
			[
				'timeout'     => self::TIMEOUT,
				'redirection' => 3,
				'headers'     => [ 'Accept' => $accept ],
				// As in the loopback tests of Site Health: a site with a certificate of its own authority fails them all otherwise.
				'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A hook of WordPress core, the one its own loopback requests use.
				'user-agent'  => 'JakSar-WebP-AVIF-Converter-Check/' . JAKSAR_CONVERTER_VERSION,
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$raw     = wp_remote_retrieve_headers( $response );
		$raw     = is_object( $raw ) && method_exists( $raw, 'getAll' ) ? $raw->getAll() : (array) $raw;
		$headers = [];

		foreach ( $raw as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
		}

		return [
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'type'    => strtolower( trim( (string) strtok( $headers['content-type'] ?? '', ';' ) ) ),
			'vary'    => $headers['vary'] ?? '',
			'headers' => $headers,
		];
	}

	/**
	 * "Vary: *" counts as well: it tells a cache that nothing may be reused.
	 */
	private static function varies_by_accept( string $vary ): bool {
		foreach ( explode( ',', strtolower( $vary ) ) as $name ) {
			$name = trim( $name );

			if ( 'accept' === $name || '*' === $name ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Names the cache or CDN in front of the site, if one shows in the headers. Empty when none does.
	 *
	 * @param array<string,string> $headers Lower-case names.
	 */
	private static function detect_cache( array $headers ): string {
		foreach ( self::CACHE_HEADERS as $name => $product ) {
			if ( isset( $headers[ $name ] ) ) {
				return '' !== $product ? $product : __( 'a cache', 'jaksar-webp-avif-converter' );
			}
		}

		if ( isset( $headers['server'] ) && false !== stripos( $headers['server'], 'cloudflare' ) ) {
			return 'Cloudflare';
		}

		return isset( $headers['age'] ) && (int) $headers['age'] > 0 ? __( 'a cache', 'jaksar-webp-avif-converter' ) : '';
	}

	/**
	 * @param array<int,array<string,string>> $lines
	 */
	private static function worst( array $lines ): string {
		$statuses = array_column( $lines, 'status' );

		if ( in_array( self::STATUS_ERROR, $statuses, true ) ) {
			return self::STATUS_ERROR;
		}

		return in_array( self::STATUS_WARNING, $statuses, true ) ? self::STATUS_WARNING : self::STATUS_OK;
	}

	/**
	 * What to do, by what the check found.
	 *
	 * @param array<int,array<string,string>> $checks
	 * @return string[]
	 */
	private static function advice( array $checks, string $cache ): array {
		$codes  = array_column( $checks, 'code' );
		$advice = [];

		if ( in_array( 'not-served', $codes, true ) ) {
			$advice = self::advice_not_served();
		}

		if ( in_array( 'cache-ignores-accept', $codes, true ) ) {
			$advice[] = '' !== $cache
				/* translators: %s: name of the cache or CDN, for example Cloudflare */
				? sprintf( __( 'The answers come through %s. Make it vary the cache by the Accept header, or leave images out of the cache, and purge it afterwards. The FAQ explains it for Cloudflare.', 'jaksar-webp-avif-converter' ), $cache )
				: __( 'A cache in front of the site keeps one answer for everybody. Make it vary the cache by the Accept header, or leave images out of the cache, and purge it afterwards.', 'jaksar-webp-avif-converter' );
		} elseif ( in_array( 'no-vary', $codes, true ) ) {
			$advice[] = __( 'The server did not add "Vary: Accept". Without it a cache or CDN may hand a copy to a browser that cannot show it. On Apache, enable mod_headers; on Nginx, use the snippet from the Tools tab, which adds the header.', 'jaksar-webp-avif-converter' );
		}

		return $advice;
	}

	/**
	 * @return string[]
	 */
	private static function advice_not_served(): array {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$method   = (string) Jaksar_Converter_Settings::get( 'serve_method' );
		$advice   = [];

		if ( false !== stripos( $software, 'nginx' ) ) {
			$advice[] = __( 'This server runs Nginx, which does not read .htaccess. Set Serving method to None in the Settings tab and paste the snippet from the Tools tab into your Nginx configuration.', 'jaksar-webp-avif-converter' );
		} elseif ( 'none' === $method ) {
			$advice[] = __( 'Serving method is None, so the plugin writes no rules. Paste the Nginx snippet from the Tools tab into your server configuration, or set Serving method to Apache rules.', 'jaksar-webp-avif-converter' );
		} else {
			if ( '' === (string) get_option( 'permalink_structure' ) ) {
				$advice[] = __( 'Plain permalinks are on, and with them WordPress writes no rules to .htaccess. Choose another structure under Settings → Permalinks.', 'jaksar-webp-avif-converter' );
			}

			$advice[] = __( 'Check that the Apache rules are in .htaccess (between "# BEGIN JakSar WebP & AVIF Converter" and "# END JakSar WebP & AVIF Converter"), that mod_rewrite is on and that the site may use .htaccess (AllowOverride All). Saving the Settings tab writes the rules again.', 'jaksar-webp-avif-converter' );
		}

		return $advice;
	}

	/**
	 * @return string[]
	 */
	private static function advice_ok( string $cache ): array {
		if ( '' === $cache ) {
			return [];
		}

		return [
			/* translators: %s: name of the cache or CDN, for example Cloudflare */
			sprintf( __( 'The answers come through %s, and it handled the Accept header correctly.', 'jaksar-webp-avif-converter' ), $cache ),
		];
	}

	/**
	 * @return string[]
	 */
	private static function advice_unavailable(): array {
		return [
			__( 'The site could not call itself. Some hosts block that. It does not say whether visitors get the converted copies: open an image of your site in a browser and look at its type under Network in the developer tools.', 'jaksar-webp-avif-converter' ),
		];
	}

	/**
	 * @param array<int,array<string,string>> $checks
	 * @param string[]                        $advice
	 * @return array{status:string,summary:string,checks:array<int,array<string,string>>,advice:string[]}
	 */
	private static function result( string $status, string $summary, array $checks = [], array $advice = [] ): array {
		return [
			'status'  => $status,
			'summary' => $summary,
			'checks'  => $checks,
			'advice'  => $advice,
		];
	}

	/**
	 * @return array<string,string>
	 */
	private static function line( string $status, string $message, string $code = '' ): array {
		return [
			'status'  => $status,
			'message' => $message,
			'code'    => $code,
		];
	}
}
