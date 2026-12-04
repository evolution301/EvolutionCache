<?php
/**
 * Settings schema, defaults, storage and strict type-safe sanitization.
 * Stored as one autoload=no option array. No external requests, no SQL.
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class Options {

	const OPT = 'feathercache_settings';

	/** @var string|null One-shot override used exclusively by rotateApiKey() so WP's sanitize_option filter persists the rotated key. */
	private static $rotatingKey = null;

	/**
	 * Boolean settings (0/1 ints). Missing key in an HTML form POST means 0
	 * (unchecked checkbox) — NEVER reset to default 1.
	 */
	const BOOL_KEYS = array(
		'page_cache',
		'mobile_cache',
		'gzip',
		'brotli',
		'litespeed_bridge',
		'minify_html',
		'serve_header',
		'warmer_enabled',
		'purge_on_save',
		'github_updates',
		// CSS.
		'css_minify',
		'css_defer',
		'css_inline_optimize',
		'css_auto_critical',
		'css_rucss_core',
		'css_font_display',
		'no_trans_boot',
		// Images / Media.
		'img_lazy',
		'img_lcp',
		'img_lcp_preload',
		'img_resize',
		'img_dimensions',
		'img_sizes_fix',
		'img_avif_webp',
		'embed_facade',
		// Fonts / Sections / A11y.
		'fonts_preconnect',
		'fonts_preload',
		'fonts_metric_override',
		'fonts_hero_optional',
		'section_cv_auto',
		'speculation_rules',
		'a11y_fix',
	);

	/**
	 * Numeric integer settings with [min, max] clamps.
	 */
	const INT_RANGES = array(
		'cache_ttl'        => array( 300, 2592000 ),
		'cache_swr'        => array( 0, 604800 ),
		'warmer_limit'     => array( 0, 500 ),
		'js_delay_timeout' => array( 0, 30000 ),
		'img_eager_count'  => array( 0, 10 ),
	);

	/**
	 * Enumerated string settings.
	 */
	const ENUM_KEYS = array(
		'js_mode'    => array( 'off', 'defer', 'delay' ),
		'purge_mode' => array( 'smart', 'full' ),
	);

	/**
	 * Multiline rule/path/keyword fields where percent-encoded sequences (%xx)
	 * and alias arrows (=>) must be preserved verbatim (unlike sanitize_textarea_field()).
	 */
	const RULE_LINE_KEYS = array(
		'exclude_urls',
		'query_whitelist',
		'query_ignore',
		'cookie_exclude',
		'custom_path_aliases',
		'css_exclude',
		'js_delay_exclude',
	);

	/**
	 * Default settings. Zero-config optimal for modern AI-built WordPress sites.
	 */
	public static function defaults(): array {
		return array(
			// Core page cache & delivery.
			'page_cache'            => 1,
			'cache_ttl'             => 86400,
			'cache_swr'             => 86400,
			'mobile_cache'          => 0,
			'gzip'                  => 1,
			'brotli'                => 1,
			'litespeed_bridge'      => 1,
			'purge_mode'            => 'smart',
			'purge_on_save'         => 1,
			'minify_html'           => 1,
			'serve_header'          => 1,
			'warmer_enabled'        => 1,
			'warmer_limit'          => 150,
			'github_updates'        => 1,
			'exclude_urls'          => "/cart\n/checkout\n/my-account",
			'query_whitelist'       => "p\npage_id\npage\npaged\nlang\ntrp-language\npost_type\ncpage",
			'query_ignore'          => self::defaultIgnoredParams(),
			'cookie_exclude'        => '',
			'custom_path_aliases'   => '',
			'api_key'               => '',
			// CSS.
			'css_minify'            => 1,
			'css_defer'             => 1,
			'css_inline_optimize'   => 1,
			'css_auto_critical'     => 1,
			'css_rucss_core'        => 1,
			'css_font_display'      => 1,
			'css_exclude'           => '',
			'critical_css'          => '',
			'no_trans_boot'         => 1,
			// JS.
			'js_mode'               => 'delay',
			'js_delay_timeout'      => 12000,
			'js_delay_exclude'      => '',
			// Images / Media.
			'img_lazy'              => 1,
			'img_lcp'               => 1,
			'img_lcp_preload'       => 1, // Legacy alias synced with img_lcp.
			'img_resize'            => 1,
			'img_dimensions'        => 1,
			'img_sizes_fix'         => 1,
			'img_avif_webp'         => 1,
			'img_eager_count'       => 2,
			'embed_facade'          => 1,
			// Fonts / Sections / A11y.
			'fonts_preconnect'      => 1,
			'fonts_preload'         => 1,
			'fonts_metric_override' => 1,
			'fonts_hero_optional'   => 0,
			'section_cv_auto'       => 1,
			'speculation_rules'     => 0,
			'a11y_fix'              => 1,
		);
	}

	public static function defaultIgnoredParams(): string {
		return implode( "\n", KeyNormalizer::DEFAULT_IGNORED_PARAMS );
	}

	public static function all(): array {
		$stored = get_option( self::OPT, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$merged = array_merge( self::defaults(), $stored );
		// Keep legacy alias img_lcp_preload in sync when only one was set.
		if ( ! array_key_exists( 'img_lcp', $stored ) && array_key_exists( 'img_lcp_preload', $stored ) ) {
			$merged['img_lcp'] = empty( $stored['img_lcp_preload'] ) ? 0 : 1;
		}
		return $merged;
	}

	/**
	 * Whitelist-based sanitizer for full form submissions (WordPress Settings API).
	 * Accepts mixed input (guards against null/non-array POSTs to prevent TypeError).
	 * Unknown keys are dropped; missing BOOL_KEYS become 0 (unchecked checkbox).
	 *
	 * @param mixed $in Raw input from WordPress Settings API or programmatic caller.
	 */
	public static function sanitize( $in ): array {
		if ( ! is_array( $in ) ) {
			$in = array();
		}
		$defaults = self::defaults();
		$out      = array();

		foreach ( $defaults as $key => $default ) {
			if ( 'api_key' === $key ) {
				continue; // Handled below; form never submits secrets.
			}

			if ( in_array( $key, self::BOOL_KEYS, true ) ) {
				$out[ $key ] = empty( $in[ $key ] ) ? 0 : 1;
			} elseif ( isset( self::INT_RANGES[ $key ] ) ) {
				$range = self::INT_RANGES[ $key ];
				$val   = ( array_key_exists( $key, $in ) && null !== $in[ $key ] && '' !== $in[ $key ] )
					? absint( $in[ $key ] )
					: (int) $default;
				$out[ $key ] = min( max( $val, $range[0] ), $range[1] );
			} elseif ( isset( self::ENUM_KEYS[ $key ] ) ) {
				$val         = array_key_exists( $key, $in ) ? (string) $in[ $key ] : (string) $default;
				$out[ $key ] = in_array( $val, self::ENUM_KEYS[ $key ], true ) ? $val : (string) $default;
			} elseif ( 'critical_css' === $key ) {
				$out[ $key ] = array_key_exists( $key, $in ) ? self::sanitizeCss( (string) $in[ $key ] ) : '';
			} elseif ( in_array( $key, self::RULE_LINE_KEYS, true ) ) {
				$out[ $key ] = array_key_exists( $key, $in )
					? self::sanitizeRuleLines( (string) $in[ $key ] )
					: (string) $default;
			} else {
				$out[ $key ] = array_key_exists( $key, $in )
					? str_replace( array( "\r\n", "\r" ), "\n", sanitize_textarea_field( (string) $in[ $key ] ) )
					: (string) $default;
			}
		}

		// Sync legacy img_lcp_preload alias with img_lcp.
		$out['img_lcp_preload'] = $out['img_lcp'];

		// Validate custom regex lines in exclude_urls (#...# form). Invalid ones are dropped.
		$out['exclude_urls'] = self::validateRegexLines( (string) $out['exclude_urls'] );

		// Preserve existing AI secret unless rotateApiKey() explicitly authorized this rotation.
		if ( null !== self::$rotatingKey && '' !== self::$rotatingKey ) {
			$out['api_key'] = self::$rotatingKey;
		} else {
			$stored = get_option( self::OPT, array() );
			if ( is_array( $stored ) && isset( $stored['api_key'] ) && '' !== (string) $stored['api_key'] ) {
				$out['api_key'] = (string) $stored['api_key'];
			} else {
				$out['api_key'] = self::generateSecret();
			}
		}

		return $out;
	}

	/**
	 * Partial programmatic update: preserves all untouched settings instead of
	 * treating omitted BOOL_KEYS as unchecked checkboxes.
	 */
	public static function patch( array $partial ): array {
		$current = self::all();
		unset( $partial['api_key'] ); // Use rotateApiKey() for secrets.
		$merged  = array_merge( $current, $partial );
		$clean   = self::sanitize( $merged );
		update_option( self::OPT, $clean, false );
		return $clean;
	}

	/**
	 * Dedicated multiline rule sanitizer: preserves %xx percent-encoded URL
	 * segments, regex patterns, and '=>' path alias arrows while removing control
	 * bytes and normalizing line endings.
	 */
	public static function sanitizeRuleLines( string $text ): string {
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
		if ( strlen( $text ) > 32768 ) {
			$text = substr( $text, 0, 32768 );
		}
		$lines = self::parseLines( $text );
		return implode( "\n", $lines );
	}

	/**
	 * Dedicated CSS sanitizer: preserves CSS combinators ('>'), quoted data-URI
	 * SVGs, calc(), etc., while stripping null bytes and neutralizing </style>
	 * break-out sequences. NEVER uses sanitize_textarea_field() / strip_tags().
	 */
	public static function sanitizeCss( string $css ): string {
		$css = str_replace( "\x00", '', $css );
		$css = str_replace( array( "\r\n", "\r" ), "\n", $css );
		// Neutralize any </style closing tag sequence (with optional whitespace).
		$css = (string) preg_replace( '#<\s*/\s*style#i', '<\\/style', $css );
		// Cap manually entered critical CSS at 64 KB to keep <head> sane.
		if ( strlen( $css ) > 65536 ) {
			$css = substr( $css, 0, 65536 );
		}
		return trim( $css );
	}

	/**
	 * Machine-to-machine secret for the REST API. Generated once if missing.
	 */
	public static function ensureApiKey(): string {
		$stored = get_option( self::OPT, array() );
		if ( is_array( $stored ) && isset( $stored['api_key'] ) && '' !== (string) $stored['api_key'] ) {
			return (string) $stored['api_key'];
		}
		return self::rotateApiKey();
	}

	/**
	 * Atomically rotate the API key — immediately invalidates the previous key.
	 * Sets a one-shot internal flag so WordPress's register_setting() sanitize_option
	 * callback persists the rotated key instead of reverting it to the old value.
	 */
	public static function rotateApiKey(): string {
		$key               = self::generateSecret();
		$s                 = self::all();
		$s['api_key']      = $key;
		self::$rotatingKey = $key;
		try {
			update_option( self::OPT, $s, false );
		} finally {
			self::$rotatingKey = null;
		}
		return $key;
	}

	/**
	 * Masked representation for REST /settings responses (never expose raw secret).
	 */
	public static function maskedApiKey(): string {
		$stored = get_option( self::OPT, array() );
		$key    = ( is_array( $stored ) && isset( $stored['api_key'] ) ) ? (string) $stored['api_key'] : '';
		if ( strlen( $key ) < 8 ) {
			return '';
		}
		return str_repeat( '*', 12 ) . substr( $key, -4 );
	}

	private static function generateSecret(): string {
		if ( function_exists( 'wp_generate_password' ) ) {
			return (string) wp_generate_password( 48, false, false );
		}
		return bin2hex( random_bytes( 24 ) );
	}

	/**
	 * Split a textarea into trimmed non-empty unique lines.
	 *
	 * @return string[]
	 */
	public static function parseLines( ?string $text ): array {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $text );
		if ( ! is_array( $lines ) ) {
			return array();
		}
		$out = array();
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function validateRegexLines( string $text ): string {
		$ok = array();
		foreach ( self::parseLines( $text ) as $line ) {
			if ( '#' === substr( $line, 0, 1 ) ) {
				if ( false === @preg_match( $line, '' ) ) {
					continue; // Invalid PCRE — drop instead of crashing the drop-in.
				}
			}
			$ok[] = $line;
		}
		return implode( "\n", $ok );
	}
}
