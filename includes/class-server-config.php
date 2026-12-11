<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Builds the Apache rules for .htaccess and a ready-to-paste Nginx snippet.
 *
 * Both do the same thing: the address in the browser stays as it is, only the file the server
 * answers with changes.
 */
final class Jaksar_Converter_Server_Config {

	/**
	 * Source extensions and their types. Settings are reduced to these keys, because they end up
	 * inside regular expressions of a file that can take the whole site down.
	 */
	private const SOURCES = [
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
	];

	/**
	 * Variant formats and their types. The order is the order of preference.
	 */
	private const VARIANTS = [
		'avif' => 'image/avif',
		'webp' => 'image/webp',
	];

	/**
	 * Environment variable by which the Apache rules recognise their own internal redirect.
	 */
	private const MARK = 'JAKSAR_CONVERTER_VARIANT';

	/**
	 * Adds our rules to everything WordPress writes between its markers in .htaccess.
	 */
	public static function register(): void {
		add_filter( 'mod_rewrite_rules', [ self::class, 'inject' ] );
	}

	/**
	 * Puts the block in front of the WordPress rules, so that an image whose original is gone is
	 * looked up here before the front controller takes the request over.
	 *
	 * @param mixed $default_rules Rules WordPress is about to write. Untyped, because other plugins may pass on anything.
	 */
	public static function inject( $default_rules ): string {
		$default_rules = is_string( $default_rules ) ? $default_rules : '';
		$block         = self::generate();

		if ( '' === $block ) {
			return $default_rules;
		}

		return rtrim( $block, "\r\n" ) . "\n\n" . $default_rules;
	}

	/**
	 * Returns the Apache block, or an empty string when there is nothing to serve through rules.
	 */
	public static function generate(): string {
		if ( ! get_site_option( 'jaksar_converter_active', 0 ) || 'rewrite' !== Jaksar_Converter_Settings::get( 'serve_method' ) ) {
			return '';
		}

		$extensions = self::enabled( 'extensions', self::SOURCES );
		$formats    = self::enabled( 'formats', self::VARIANTS );

		if ( [] === $extensions || [] === $formats ) {
			return '';
		}

		$lines = [ '# BEGIN JakSar WebP & AVIF Converter', '<IfModule mod_rewrite.c>', 'RewriteEngine On' ];

		foreach ( $formats as $format ) {
			array_push( $lines, ...self::type_rule( $format ) );
		}

		foreach ( $formats as $format ) {
			array_push( $lines, ...self::variant_rule( $format, $extensions ) );
		}

		array_push( $lines, ...self::vary_rule( $extensions, $formats ) );
		array_push( $lines, '</IfModule>', '# END JakSar WebP & AVIF Converter' );

		/**
		 * Filters the Apache block before it is written to .htaccess.
		 *
		 * @param string $block Complete block including the BEGIN and END comments.
		 */
		return (string) apply_filters( 'jaksar_converter_htaccess', implode( "\n", $lines ) );
	}

	/**
	 * Makes WordPress write .htaccess again, with or without our block.
	 */
	public static function flush(): void {
		flush_rewrite_rules( true );
	}

	/**
	 * Returns the configuration an administrator of an Nginx server has to paste by hand.
	 *
	 * The first variable holds the best accepted suffix and the second one the next best. Empty
	 * suffixes (meaning the original) therefore only ever come after all accepted variants; one
	 * variable per format would let an unaccepted AVIF try the original before the WebP file.
	 *
	 * A format the address leaves out with ?no_avif or ?no_webp counts as not accepted, as in the
	 * Apache rules. The formats left out come first in the key, so the patterns get by without
	 * lookarounds: "avif:" lets only WebP through, "webp:" only AVIF, "avif webp:" neither.
	 */
	public static function nginx_snippet(): string {
		$extensions = self::enabled( 'extensions', self::SOURCES );

		if ( [] === $extensions ) {
			return '# No image extension is enabled in the plugin settings, there is nothing to serve.';
		}

		$lines = [
			'# Part 1: paste into http { }, outside of any server { }.',
			'# Formats the address leaves out: ?no_avif, ?no_webp, or both for the original file.',
			'map $args $jaksar_converter_skip {',
			"\t" . 'default "";',
			"\t" . '"~no_avif.*no_webp|no_webp.*no_avif" "avif webp";',
			"\t" . '"~no_avif" "avif";',
			"\t" . '"~no_webp" "webp";',
			'}',
			'# Picks file suffixes by the Accept header, an empty one means the original file.',
			'map "$jaksar_converter_skip:$http_accept" $jaksar_converter_first {',
			"\t" . 'default "";',
			"\t" . '"~*^(?:webp)?:.*image/avif" ".avif";',
			"\t" . '"~*^(?:avif)?:.*image/webp" ".webp";',
			'}',
			'map "$jaksar_converter_skip:$http_accept" $jaksar_converter_second {',
			"\t" . 'default "";',
			"\t" . '"~*^(?:avif)?:.*image/webp" ".webp";',
			'}',
			'',
			'# Part 2: paste into server { } of this site, above any other location for images.',
			'location ~* "\.(?:' . implode( '|', $extensions ) . ')$" {',
			"\t" . '# Not every Nginx version knows the type of AVIF and WebP files.',
			"\t" . 'types {',
		];

		foreach ( self::extensions_by_type( $extensions ) as $type => $suffixes ) {
			$lines[] = "\t\t" . $type . ' ' . implode( ' ', $suffixes ) . ';';
		}

		array_push(
			$lines,
			"\t" . '}',
			"\t" . '# Headers added in server { } do not apply here, repeat those you need.',
			"\t" . 'add_header Vary Accept always;',
			"\t" . 'try_files $uri$jaksar_converter_first $uri$jaksar_converter_second $uri =404;',
			'}'
		);

		return implode( "\n", $lines );
	}

	/**
	 * Reads a list from the settings and keeps only values we know, in our own order.
	 *
	 * @param string                $setting Settings key.
	 * @param array<string, string> $known   Allowed values as keys.
	 * @return string[]
	 */
	private static function enabled( string $setting, array $known ): array {
		$chosen = array_filter( (array) Jaksar_Converter_Settings::get( $setting ), 'is_string' );

		return array_values( array_intersect( array_keys( $known ), $chosen ) );
	}

	/**
	 * Rule for the second pass, when a picked variant comes back as an internal redirect.
	 *
	 * Apache forgets a type that is set together with a per-directory redirect. Setting it here
	 * also works without mod_mime, and the mark keeps direct requests for variants untouched. The
	 * mark is renewed, so it survives if other rules redirect the request once more.
	 *
	 * @param string $format Variant format.
	 * @return string[]
	 */
	private static function type_rule( string $format ): array {
		$flags = 'T=' . self::VARIANTS[ $format ] . ',E=' . self::MARK . ':' . $format;

		return [
			'',
			'# ' . $format . ': type of the file picked below',
			'RewriteCond %{ENV:REDIRECT_' . self::MARK . '} =' . $format,
			'RewriteRule \.' . $format . '$ - [' . $flags . ']',
		];
	}

	/**
	 * Rule that answers with one variant if the visitor accepts it and the file is there.
	 *
	 * Only a file with content counts: an empty one, left behind by some other tool, would show
	 * nothing. The plugin itself never leaves one.
	 *
	 * The target is made of the requested path, so it fits whatever RewriteBase, aliases or the
	 * document root look like. Three details are needed for that:
	 *
	 * - The path and the file must end with the same name. They do not when there is extra path
	 *   info or when an earlier rule or an alias has led the request to a different file.
	 * - Apache decodes the target once more, so a path with "%", "?" or "#" is escaped by the second
	 *   OR branch. Common paths take the first one and get by without the expression.
	 *   OpenLiteSpeed does not know the expression; the condition after it then keeps the original.
	 * - "/." in front of the path vanishes again, but it keeps Apache from taking a path that begins
	 *   like the directory on disk for a file path.
	 *
	 * @param string   $format     Variant format.
	 * @param string[] $extensions Enabled source extensions.
	 * @return string[]
	 */
	private static function variant_rule( string $format, array $extensions ): array {
		$flags = 'NC,NS,L,E=' . self::MARK . ':' . $format;

		return [
			'',
			'# ' . $format . ': pick the file',
			'RewriteCond %{HTTP_ACCEPT} ' . self::VARIANTS[ $format ] . ' [NC]',
			'RewriteCond %{QUERY_STRING} !no_' . $format,
			'RewriteCond %{REQUEST_FILENAME}.' . $format . ' -s',
			'RewriteCond %{REQUEST_FILENAME}::%{REQUEST_URI} /([^/]+)::.*/\1$ [NC]',
			'RewriteCond %{REQUEST_URI} ^([^%?#]+)$ [OR]',
			'RewriteCond expr "escape(%{REQUEST_URI}) =~ m#^(.+)$#"',
			'RewriteCond %1 ^(/[\s\S]+)$',
			'RewriteRule \.(?:' . implode( '|', $extensions ) . ')$ /.%1.' . $format . ' [' . $flags . ']',
		];
	}

	/**
	 * Marks every answer for the address of an original as depending on the Accept header.
	 *
	 * mod_rewrite adds "Vary: Accept" only when one of the rules above answers with a variant, and
	 * older versions of Apache lose even that when the request moves on to the variant. A cache in
	 * between would otherwise keep one answer and hand it to everybody: an original that a visitor
	 * without AVIF or WebP got, also once the variant exists, or a variant for browsers that cannot
	 * show it.
	 *
	 * mod_headers says so for the originals and the variants; "merge" leaves a header that is there
	 * already as it is. Many servers run without it, the official WordPress image of Docker among
	 * them. There, a rule that reads the header and always matches makes mod_rewrite add it to the
	 * originals: mod_rewrite names every request header that a matching rule looked at, if the
	 * request has it, and browsers always send this one. The rule rewrites nothing, and the variants
	 * never reach it, so they do not get the header twice.
	 *
	 * @param string[] $extensions Enabled source extensions.
	 * @param string[] $formats    Enabled variant formats.
	 * @return string[]
	 */
	private static function vary_rule( array $extensions, array $formats ): array {
		$originals = '\.(?:' . implode( '|', $extensions ) . ')';

		return [
			'',
			'# Originals and the files picked above: the answer depends on the Accept header',
			'<IfModule mod_headers.c>',
			'<FilesMatch "(?i)' . $originals . '(?:\.(?:' . implode( '|', $formats ) . '))?$">',
			'Header merge Vary Accept',
			'</FilesMatch>',
			'</IfModule>',
			'<IfModule !mod_headers.c>',
			'RewriteCond %{HTTP_ACCEPT} ^',
			'RewriteRule ' . $originals . '$ - [NC]',
			'</IfModule>',
		];
	}

	/**
	 * Groups extensions by type the way the Nginx "types" block wants them.
	 *
	 * That block replaces the inherited one, so the originals have to be listed as well.
	 *
	 * @param string[] $extensions Enabled source extensions.
	 * @return array<string, string[]>
	 */
	private static function extensions_by_type( array $extensions ): array {
		$types = [];

		foreach ( self::VARIANTS as $format => $type ) {
			$types[ $type ][] = $format;
		}

		foreach ( $extensions as $extension ) {
			$types[ self::SOURCES[ $extension ] ][] = $extension;
		}

		return $types;
	}
}
