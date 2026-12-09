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

	const OPT               = 'feathercache_settings';
	const SNAPSHOT_OPT      = 'feathercache_settings_snapshot';
	const SAFE_SNAPSHOT_OPT = 'feathercache_safe_mode_snapshot';
	const SAFE_MODE_OPT     = 'feathercache_safe_mode';

	/**
	 * Rule/list keys supporting safe append/remove line operations via REST/CLI.
	 */
	const APPENDABLE_RULE_KEYS = array(
		'exclude_urls',
		'js_delay_exclude',
		'css_exclude',
		'cookie_exclude',
		'query_whitelist',
		'query_ignore',
		'custom_path_aliases',
	);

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
		'api_key_enabled',
		'noec_public',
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
			'api_key_enabled'       => 1,
			'noec_public'           => 0,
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
	 * One-click performance & compatibility presets (never overwrite user rules/excludes/API key).
	 *
	 * @return array<string,array{label:string,badge:string,desc:string,settings:array<string,mixed>}>
	 */
	public static function presets(): array {
		return array(
			'turbo'      => array(
				'label'    => '极速双 100',
				'badge'    => '推荐',
				'desc'     => '开启全套静态缓存、Critical CSS、JS 交互延迟与多断点 AVIF/WebP，面向现代 AI 建站与主流主题。',
				'settings' => array(
					'page_cache'            => 1,
					'minify_html'           => 1,
					'css_minify'            => 1,
					'css_defer'             => 1,
					'css_inline_optimize'   => 1,
					'css_auto_critical'     => 1,
					'css_rucss_core'        => 1,
					'css_font_display'      => 1,
					'no_trans_boot'         => 1,
					'js_mode'               => 'delay',
					'js_delay_timeout'      => 12000,
					'img_lazy'              => 1,
					'img_lcp'               => 1,
					'img_resize'            => 1,
					'img_dimensions'        => 1,
					'img_sizes_fix'         => 1,
					'img_avif_webp'         => 1,
					'embed_facade'          => 1,
					'fonts_preconnect'      => 1,
					'fonts_preload'         => 1,
					'fonts_metric_override' => 1,
					'fonts_hero_optional'   => 0,
					'section_cv_auto'       => 1,
					'speculation_rules'     => 0,
					'a11y_fix'              => 1,
				),
			),
			'balanced'   => array(
				'label'    => '稳健兼容模式',
				'badge'    => '老站 / 重插件',
				'desc'     => '保留整页缓存、CSS 压缩、JS 仅外链 Defer 与图片懒加载/尺寸补全；关闭 Critical CSS、JS 延迟与 <picture> 改写。',
				'settings' => array(
					'page_cache'            => 1,
					'minify_html'           => 1,
					'css_minify'            => 1,
					'css_defer'             => 0,
					'css_inline_optimize'   => 0,
					'css_auto_critical'     => 0,
					'css_rucss_core'        => 0,
					'css_font_display'      => 1,
					'no_trans_boot'         => 0,
					'js_mode'               => 'defer',
					'img_lazy'              => 1,
					'img_lcp'               => 1,
					'img_resize'            => 0,
					'img_dimensions'        => 1,
					'img_sizes_fix'         => 1,
					'img_avif_webp'         => 0,
					'embed_facade'          => 1,
					'fonts_preconnect'      => 1,
					'fonts_preload'         => 0,
					'fonts_metric_override' => 0,
					'fonts_hero_optional'   => 0,
					'section_cv_auto'       => 0,
					'speculation_rules'     => 0,
					'a11y_fix'              => 1,
				),
			),
			'cache_only' => array(
				'label'    => '纯净缓存（安全模式）',
				'badge'    => '零改写止血',
				'desc'     => '仅保留静态整页缓存与 Brotli/Gzip 极速直出，关闭全部 CSS / JS / 图片 / 字体改写，100% 不破坏任何页面。',
				'settings' => array(
					'page_cache'            => 1,
					'minify_html'           => 0,
					'css_minify'            => 0,
					'css_defer'             => 0,
					'css_inline_optimize'   => 0,
					'css_auto_critical'     => 0,
					'css_rucss_core'        => 0,
					'css_font_display'      => 0,
					'no_trans_boot'         => 0,
					'js_mode'               => 'off',
					'img_lazy'              => 0,
					'img_lcp'               => 0,
					'img_resize'            => 0,
					'img_dimensions'        => 0,
					'img_sizes_fix'         => 0,
					'img_avif_webp'         => 0,
					'embed_facade'          => 0,
					'fonts_preconnect'      => 0,
					'fonts_preload'         => 0,
					'fonts_metric_override' => 0,
					'fonts_hero_optional'   => 0,
					'section_cv_auto'       => 0,
					'speculation_rules'     => 0,
					'a11y_fix'              => 0,
				),
			),
		);
	}

	/**
	 * Detect which preset matches the given (or current) settings: turbo | balanced | cache_only | custom.
	 */
	public static function detectPreset( ?array $s = null ): string {
		$cur     = null === $s ? self::all() : $s;
		$presets = self::presets();
		foreach ( $presets as $slug => $meta ) {
			$matched = true;
			foreach ( $meta['settings'] as $k => $expected ) {
				$actual = $cur[ $k ] ?? null;
				if ( in_array( $k, self::BOOL_KEYS, true ) ) {
					$actual = empty( $actual ) ? 0 : 1;
				} elseif ( isset( self::INT_RANGES[ $k ] ) ) {
					$actual = (int) $actual;
				}
				if ( $actual !== $expected ) {
					$matched = false;
					break;
				}
			}
			if ( $matched ) {
				return $slug;
			}
		}
		return 'custom';
	}

	/**
	 * Save a rollback snapshot of current settings (strictly excluding api_key).
	 *
	 * @return array{saved_at:int,reason:string,preset:string,settings:array<string,mixed>}
	 */
	public static function saveSnapshot( string $reason = 'manual', ?array $settings = null ): array {
		$cur = null === $settings ? self::all() : $settings;
		unset( $cur['api_key'] );
		$snap = array(
			'saved_at' => time(),
			'reason'   => sanitize_key( $reason ) ?: 'manual',
			'preset'   => self::detectPreset( $cur ),
			'settings' => $cur,
		);
		update_option( self::SNAPSHOT_OPT, $snap, false );
		return $snap;
	}

	/**
	 * Fetch the latest saved settings snapshot, or null if none exists.
	 *
	 * @return array{saved_at:int,reason:string,preset:string,settings:array<string,mixed>}|null
	 */
	public static function getSnapshot(): ?array {
		$snap = get_option( self::SNAPSHOT_OPT, null );
		if ( ! is_array( $snap ) || empty( $snap['settings'] ) || ! is_array( $snap['settings'] ) ) {
			return null;
		}
		unset( $snap['settings']['api_key'] );
		return array(
			'saved_at' => (int) ( $snap['saved_at'] ?? 0 ),
			'reason'   => (string) ( $snap['reason'] ?? 'manual' ),
			'preset'   => (string) ( $snap['preset'] ?? 'custom' ),
			'settings' => $snap['settings'],
		);
	}

	/**
	 * Whether Emergency Safe Mode is currently active.
	 */
	public static function isSafeMode(): bool {
		return ! empty( get_option( self::SAFE_MODE_OPT, 0 ) );
	}

	/**
	 * Whether any frontend HTML/CSS/JS/Image/Font/Section/A11y optimization toggle is enabled.
	 */
	public static function hasFrontendOptimizationsEnabled( ?array $s = null ): bool {
		$cur = null === $s ? self::all() : $s;
		if ( 'off' !== (string) ( $cur['js_mode'] ?? 'delay' ) ) {
			return true;
		}
		$optBoolKeys = array(
			'minify_html',
			'css_minify',
			'css_defer',
			'css_inline_optimize',
			'css_auto_critical',
			'css_rucss_core',
			'css_font_display',
			'no_trans_boot',
			'img_lazy',
			'img_lcp',
			'img_resize',
			'img_dimensions',
			'img_sizes_fix',
			'img_avif_webp',
			'embed_facade',
			'fonts_preconnect',
			'fonts_preload',
			'fonts_metric_override',
			'fonts_hero_optional',
			'section_cv_auto',
			'speculation_rules',
			'a11y_fix',
		);
		foreach ( $optBoolKeys as $k ) {
			if ( ! empty( $cur[ $k ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Clear the safe-mode flag & its dedicated emergency backup (e.g. when the user manually re-enables optimizations).
	 */
	public static function clearSafeModeFlag(): void {
		if ( self::isSafeMode() ) {
			update_option( self::SAFE_MODE_OPT, 0, false );
		}
		delete_option( self::SAFE_SNAPSHOT_OPT );
	}

	/**
	 * Apply a named preset (turbo | balanced | cache_only) while preserving user exclusions & API key.
	 */
	public static function applyPreset( string $preset, bool $saveSnapshot = true, string $reason = 'preset' ): ?array {
		$presets = self::presets();
		if ( ! isset( $presets[ $preset ] ) ) {
			return null;
		}
		if ( $saveSnapshot ) {
			self::saveSnapshot( $reason );
		}
		$clean = self::patch( $presets[ $preset ]['settings'] );
		if ( 'cache_only' !== $preset ) {
			self::clearSafeModeFlag();
		}
		return $clean;
	}

	/**
	 * Enter Emergency Safe Mode: snapshots pre-emergency settings into a dedicated isolated key
	 * (`SAFE_SNAPSHOT_OPT`, never overwritten by regular REST patches or repeated clicks),
	 * disables all frontend rewrites, and preserves the site's original `page_cache` switch
	 * (so "frontend-only" sites with page_cache=0 do NOT have page caching forcibly enabled).
	 */
	public static function enterSafeMode( string $reason = 'safe_mode' ): array {
		$cur = self::all();
		if ( ! self::isSafeMode() ) {
			$snapSettings = $cur;
			unset( $snapSettings['api_key'] );
			$snap = array(
				'saved_at' => time(),
				'reason'   => sanitize_key( $reason ) ?: 'safe_mode',
				'preset'   => self::detectPreset( $snapSettings ),
				'settings' => $snapSettings,
			);
			update_option( self::SAFE_SNAPSHOT_OPT, $snap, false );
			// Also mirror to general snapshot so UI shows a valid rollback entry immediately.
			update_option( self::SNAPSHOT_OPT, $snap, false );
		}
		$presets               = self::presets();
		$safePatch             = $presets['cache_only']['settings'];
		$safePatch['page_cache'] = empty( $cur['page_cache'] ) ? 0 : 1;
		$clean                 = self::patch( $safePatch );
		update_option( self::SAFE_MODE_OPT, 1, false );
		return $clean;
	}

	/**
	 * Exit Emergency Safe Mode (idempotent):
	 * - If NOT currently in Safe Mode, returns current settings untouched (never corrupts active config).
	 * - Otherwise restores the dedicated pre-emergency snapshot (preserving current API key AND any
	 *   exclusion/whitelist rules added or edited during Safe Mode troubleshooting).
	 */
	public static function exitSafeMode(): array {
		if ( ! self::isSafeMode() ) {
			return self::all();
		}

		$cur      = self::all();
		$safeSnap = get_option( self::SAFE_SNAPSHOT_OPT, null );
		$snap     = ( is_array( $safeSnap ) && ! empty( $safeSnap['settings'] ) && is_array( $safeSnap['settings'] ) )
			? $safeSnap
			: self::getSnapshot();

		if ( is_array( $snap ) && ! empty( $snap['settings'] ) && is_array( $snap['settings'] ) ) {
			$target = $snap['settings'];
			unset( $target['api_key'] );
			// Preserve any exclusion/whitelist adjustments made during Safe Mode troubleshooting.
			foreach ( self::APPENDABLE_RULE_KEYS as $rk ) {
				$curVal  = (string) ( $cur[ $rk ] ?? '' );
				$origVal = (string) ( $target[ $rk ] ?? '' );
				if ( $curVal !== $origVal ) {
					$target[ $rk ] = $curVal;
				}
			}
			$restored = self::patch( $target );
			self::clearSafeModeFlag();
			return $restored;
		}

		$presets               = self::presets();
		$fallback              = $presets['turbo']['settings'];
		$fallback['page_cache'] = empty( $cur['page_cache'] ) ? 0 : 1;
		$clean                 = self::patch( $fallback );
		self::clearSafeModeFlag();
		return $clean;
	}

	/**
	 * Restore the latest settings snapshot (preserving current API key) and always exit Safe Mode cleanly.
	 */
	public static function restoreSnapshot(): ?array {
		$snap = self::getSnapshot();
		if ( null === $snap ) {
			return null;
		}
		$restored = self::patch( $snap['settings'] );
		self::clearSafeModeFlag();
		return $restored;
	}

	/**
	 * Build a partial rule-key update by deduplicated line append (safe for AI white-listing).
	 *
	 * @param array<string,mixed> $appendMap Map of rule_key => string|string[].
	 * @return array<string,string>
	 */
	public static function buildAppendedRules( array $appendMap, ?array $current = null ): array {
		$cur = null === $current ? self::all() : $current;
		$out = array();
		foreach ( $appendMap as $key => $val ) {
			if ( ! in_array( (string) $key, self::APPENDABLE_RULE_KEYS, true ) ) {
				continue;
			}
			$existing = self::parseLines( (string) ( $cur[ $key ] ?? '' ) );
			$incoming = is_array( $val )
				? self::parseLines( implode( "\n", array_map( 'strval', $val ) ) )
				: self::parseLines( (string) $val );
			$merged   = array_values( array_unique( array_merge( $existing, $incoming ) ) );
			$out[ (string) $key ] = implode( "\n", $merged );
		}
		return $out;
	}

	/**
	 * Build a partial rule-key update by removing exact trimmed lines.
	 *
	 * @param array<string,mixed> $removeMap Map of rule_key => string|string[].
	 * @return array<string,string>
	 */
	public static function buildRemovedRules( array $removeMap, ?array $current = null ): array {
		$cur = null === $current ? self::all() : $current;
		$out = array();
		foreach ( $removeMap as $key => $val ) {
			if ( ! in_array( (string) $key, self::APPENDABLE_RULE_KEYS, true ) ) {
				continue;
			}
			$existing = self::parseLines( (string) ( $cur[ $key ] ?? '' ) );
			$targets  = is_array( $val )
				? self::parseLines( implode( "\n", array_map( 'strval', $val ) ) )
				: self::parseLines( (string) $val );
			$dropSet  = array_flip( $targets );
			$kept     = array();
			foreach ( $existing as $line ) {
				if ( ! isset( $dropSet[ $line ] ) ) {
					$kept[] = $line;
				}
			}
			$out[ (string) $key ] = implode( "\n", $kept );
		}
		return $out;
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
		// Neutralize closing </style and embedded HTML/script/XSS vectors.
		$css = (string) preg_replace( '#<\s*/\s*style#i', '<\\/style', $css );
		$css = (string) preg_replace( '#<\s*/?\s*(?:script|iframe|object|embed)\b#i', '/*blocked*/', $css );
		$css = (string) preg_replace( '/\bexpression\s*\(/i', '/*blocked*/(', $css );
		$css = (string) preg_replace( '/(?:java|vb)script\s*:/i', 'blocked:', $css );
		$css = (string) preg_replace( '/data\s*:\s*text\/html/i', 'blocked:', $css );
		// Cap manually entered critical CSS at 64 KB to keep <head> sane.
		if ( strlen( $css ) > 65536 ) {
			$css = substr( $css, 0, 65536 );
		}
		return trim( $css );
	}

	/**
	 * Site-specific 12-hex diagnostic bypass token derived via HMAC from api_key.
	 * Rotates automatically whenever the API key rotates; zero extra DB options.
	 */
	public static function noecToken(): string {
		return substr( hash_hmac( 'sha256', 'ec-noec-v1', self::ensureApiKey() ), 0, 12 );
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
