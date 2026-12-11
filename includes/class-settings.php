<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Jaksar_Converter_Settings {

	private const OPTION_KEY = 'jaksar_converter_settings';

	/** @var array<string,mixed>|null */
	private static ?array $cache = null;

	/**
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return [
			'formats'          => [ 'webp', 'avif' ],
			'extensions'       => [ 'jpg', 'jpeg', 'png', 'gif' ],
			'webp_quality'     => 82,
			'avif_quality'     => 60,
			'method'           => 'auto',
			'upload_convert'   => 1,
			'delete_originals' => 0,
			'skip_larger'      => 1,
			'max_source_mb'    => 20,
			'force_large'      => 0,
			'serve_method'     => 'rewrite',
			'log_enabled'      => 1,
			'log_max_rows'     => 1000,
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		if ( self::$cache === null ) {
			$stored      = get_site_option( self::OPTION_KEY, [] );
			$stored      = is_array( $stored ) ? $stored : [];
			self::$cache = array_merge( self::defaults(), $stored );
		}
		return self::$cache;
	}

	/**
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * The formats to make: those of the settings that this server can write.
	 *
	 * Many servers cannot write AVIF. Queued anyway, every image would leave a failed row behind.
	 *
	 * @return string[]
	 */
	public static function formats(): array {
		return self::producible( (array) self::get( 'formats' ) );
	}

	/**
	 * @param string[] $formats Formats asked for.
	 * @return string[] Those of them that this server can write, in the usual order.
	 */
	public static function producible( array $formats ): array {
		$known = array_intersect( Jaksar_Converter_Variants::FORMATS, $formats );

		return array_values( array_filter( $known, [ 'Jaksar_Converter_Preflight', 'can_produce' ] ) );
	}

	/**
	 * @param array<string,mixed> $input
	 */
	public static function save( array $input ): void {
		$clean = self::sanitize( $input );
		update_site_option( self::OPTION_KEY, $clean );
		self::$cache = $clean;
	}

	public static function save_defaults_if_missing(): void {
		if ( ! get_site_option( self::OPTION_KEY ) ) {
			update_site_option( self::OPTION_KEY, self::defaults() );
		}
	}

	/**
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $input ): array {
		$defaults          = self::defaults();
		$allowed_formats   = [ 'webp', 'avif' ];
		$allowed_ext       = [ 'jpg', 'jpeg', 'png', 'gif' ];
		$allowed_methods   = [ 'auto', 'gd', 'imagick' ];
		$allowed_serve     = [ 'rewrite', 'picture', 'none' ];

		$out = [];

		$formats       = isset( $input['formats'] ) && is_array( $input['formats'] ) ? $input['formats'] : $defaults['formats'];
		$out['formats'] = array_values( array_intersect( $allowed_formats, array_map( 'sanitize_key', $formats ) ) );
		if ( ! $out['formats'] ) {
			$out['formats'] = $defaults['formats'];
		}

		$exts            = isset( $input['extensions'] ) && is_array( $input['extensions'] ) ? $input['extensions'] : $defaults['extensions'];
		$out['extensions'] = array_values( array_intersect( $allowed_ext, array_map( 'sanitize_key', $exts ) ) );
		if ( ! $out['extensions'] ) {
			$out['extensions'] = $defaults['extensions'];
		}

		$out['webp_quality'] = self::clamp_int( $input['webp_quality'] ?? $defaults['webp_quality'], 1, 100 );
		$out['avif_quality'] = self::clamp_int( $input['avif_quality'] ?? $defaults['avif_quality'], 1, 100 );

		$method          = sanitize_key( (string) ( $input['method'] ?? $defaults['method'] ) );
		$out['method']   = in_array( $method, $allowed_methods, true ) ? $method : 'auto';

		$out['upload_convert']   = ! empty( $input['upload_convert'] ) ? 1 : 0;
		$out['delete_originals'] = ! empty( $input['delete_originals'] ) ? 1 : 0;
		$out['skip_larger']      = ! empty( $input['skip_larger'] ) ? 1 : 0;
		$out['force_large']      = ! empty( $input['force_large'] ) ? 1 : 0;
		$out['log_enabled']      = ! empty( $input['log_enabled'] ) ? 1 : 0;

		$out['max_source_mb'] = self::clamp_int( $input['max_source_mb'] ?? $defaults['max_source_mb'], 1, 1024 );
		$out['log_max_rows']  = self::clamp_int( $input['log_max_rows'] ?? $defaults['log_max_rows'], 10, 100000 );

		$serve           = sanitize_key( (string) ( $input['serve_method'] ?? $defaults['serve_method'] ) );
		$out['serve_method'] = in_array( $serve, $allowed_serve, true ) ? $serve : 'rewrite';

		return $out;
	}

	/**
	 * @param mixed $value
	 */
	private static function clamp_int( $value, int $min, int $max ): int {
		$int = (int) $value;
		if ( $int < $min ) {
			return $min;
		}
		if ( $int > $max ) {
			return $max;
		}
		return $int;
	}

	public static function flush_cache(): void {
		self::$cache = null;
	}
}
