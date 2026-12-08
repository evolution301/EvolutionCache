<?php
/**
 * Interaction-driven JS optimization engine (zero TBT target).
 *
 * Modes:
 *   off   - untouched
 *   defer - add `defer` to blocking external classic scripts (including
 *           explicit type="text/javascript" / application/javascript)
 *   delay - rewrite scripts IN-PLACE to <script type="text/ec-delay"> (no
 *           <template> or <div> wrappers!) and execute them strictly in DOM
 *           order on first real user interaction or after an optional safe
 *           fallback timeout (default 12000ms; 0 = pure interaction, NO timer).
 *
 * v2.0 Red-Team & /boost fixes:
 *  - Fixed timeout=0 emitting setTimeout(e,0) -> timer emitted ONLY if timeout > 0.
 *  - Excluded external scripts in delay mode degrade to `defer` (unless tagged
 *    data-ec-blocking) instead of reverting to parser-blocking sync scripts.
 *  - Automatic WP inline-data pairing: excluding id="foo-js" automatically keeps
 *    paired inline id="foo-js-extra" / "foo-js-before" / "foo-js-after" un-delayed.
 *  - Exclusion matching covers src, id, AND inline script body, plus explicit
 *    data-ec-keep / data-feathercache-keep / gtag('consent','default').
 *  - Shielded via SafeScanner so scripts inside HTML comments / <noscript> /
 *    <template> / <textarea> are NEVER resurrected or corrupted.
 *  - Runtime (~1.8KB): real-interaction triggers (incl. >15px mousemove guard,
 *    form focusin, and post-scroll 300px IntersectionObserver for captchas),
 *    parallel <link rel="preload" as="script">, strict sequential async=false
 *    in-place execution, full DOMContentLoaded/readystatechange/load/pageshow
 *    replay, and first-click capture/replay for interactive UI controls (never
 *    blocking normal <a href="/page"> navigation).
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

use FeatherCache\CacheStore;
use FeatherCache\Html\SafeScanner;
use FeatherCache\Options;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\FeatherCache\\Html\\SafeScanner' ) ) {
	require_once dirname( __DIR__ ) . '/Html/SafeScanner.php';
}

final class Js {

	/** Executable JavaScript MIME types (plus omitted/empty type). */
	const JS_TYPES = array(
		'',
		'text/javascript',
		'application/javascript',
		'text/ecmascript',
		'application/ecmascript',
		'module',
	);

	/** Classic (non-module) JavaScript MIME types eligible for `defer`. */
	const CLASSIC_JS_TYPES = array(
		'',
		'text/javascript',
		'application/javascript',
		'text/ecmascript',
		'application/ecmascript',
	);

	/** Code patterns indicating reliance on delayed libraries (jQuery / Elementor / Swiper). */
	const DEP_CODE_REGEX = '/\b(?:jQuery|elementorFrontend|elementorModules|EvgSwiper)\b|\$\s*\(|\$\./';

	/** Handles / URLs that must NEVER be auto-promoted to `defer`. */
	const BLOCKED_AUTO_DEFER_REGEX = '/(?:^|[\/_-])(?:jquery|elementor-frontend|elementor-pro-frontend|elementor-waypoints|swiper|gtag|gtm|analytics|fbevents|clarity|turnstile|recaptcha|hotjar|lintrk|ttq)(?:[._-]|$|\?)/i';

	/** Maximum local JS file size (bytes) inspected for zero-dependency auto-defer verification. */
	const LOCAL_AUTO_DEFER_MAX_BYTES = 65536;

	/** Lightweight UI / switcher / theme nav handles eligible for zero-dep `defer` promotion. */
	const AUTO_DEFER_HANDLE_REGEX = '/(?:^|[\/_-])(?:trp-clickable(?:-[a-z0-9_-]+)?|trp-(?:frontend-)?language-switcher(?:-[a-z0-9_-]+)?|trp-(?:shortcode|floater|menu)-switcher(?:-[a-z0-9_-]+)?|trp-switcher|hello-frontend|hello-theme-frontend|astra-theme-js|generate-menu|kadence-navigation|nav-menu|menu-toggle|header-menu|site-header-boot|header-boot|site-header|faq-accordion|accordion|lightbox|modal|popup|dialog|drawer|gallery|slider|carousel|tabs|preview-ui|load-more|posts-grid|back-top|hero-lcp|whatsapp-widget)(?:[._\-\s]|$|\?)/i';

	/** Known vanilla zero-dep core switcher/theme handles safe even when URLs are obfuscated and un-deferred. */
	const VANILLA_KNOWN_HANDLE_REGEX = '/(?:^|[\/_-])(?:trp-clickable(?:-[a-z0-9_-]+)?|trp-(?:frontend-)?language-switcher(?:-[a-z0-9_-]+)?|trp-(?:shortcode|floater|menu)-switcher(?:-[a-z0-9_-]+)?|trp-switcher|hello-frontend|hello-theme-frontend|astra-theme-js|generate-menu|kadence-navigation|site-header-boot|header-boot)(?:[._\-\s]|$)/i';

	const MENU_HANDLE_REGEX = '/(?:hello-frontend|hello-theme-frontend|astra-theme-js|generate-menu|kadence-navigation|nav-menu|menu-toggle|header-menu|site-header-boot|header-boot|site-header)/i';

	const TRP_HANDLE_REGEX = '/(?:trp-clickable|trp-(?:frontend-)?language-switcher|trp-(?:shortcode|floater|menu)-switcher|trp-switcher|site-header-boot|header-boot)/i';

	const MODAL_HANDLE_REGEX = '/(?:lightbox|modal|popup|dialog|gallery|preview-ui|load-more)/i';

	const WP_BLOCKED_DEP_REGEX = '/(?:^|[\/_-])(?:jquery|jquery-core|jquery-migrate|elementor-frontend|elementor-pro-frontend|elementor-waypoints|swiper|wc-|woocommerce|wpcf7)(?:[._-]|$)/i';

	/** @var array<string,string> Request-scoped map from opaque marker token (`k1`) to normalized original WP handle base. */
	private static $taggedHandles = array();

	/** @var array<string,string> Request-scoped reverse map from normalized handle base to opaque marker token (`k1`). */
	private static $handleToKey = array();

	/** @var int Monotonic counter for request-scoped marker tokens. */
	private static $taggedHandleSeq = 0;

	/**
	 * Allocate or reuse a request-scoped opaque token (`k1`, `k2`, ...) for a normalized WP handle base
	 * so external `<script>` tags and paired `*-js-extra`/`*-js-before`/`*-js-after` inline blocks stay linked
	 * even when WP Hide obfuscates or strips both `id` attributes.
	 */
	private static function registerHandleToken( string $handleBase ): string {
		$base = strtolower( trim( (string) preg_replace( '/-js$/i', '', $handleBase ) ) );
		if ( '' === $base ) {
			return '';
		}
		if ( isset( self::$handleToKey[ $base ] ) ) {
			return self::$handleToKey[ $base ];
		}
		$key = 'k' . ( ++self::$taggedHandleSeq );
		if ( count( self::$taggedHandles ) >= 200 ) {
			$evictedBase = array_shift( self::$taggedHandles );
			if ( is_string( $evictedBase ) && '' !== $evictedBase ) {
				unset( self::$handleToKey[ $evictedBase ] );
			}
		}
		self::$taggedHandles[ $key ] = $base;
		self::$handleToKey[ $base ]  = $key;
		return $key;
	}

	/**
	 * Look up registered original src and whether `wp_add_inline_script(..., 'after')` is attached.
	 *
	 * @return array{src:string,has_after:bool}
	 */
	private static function inspectRegisteredHandle( string $handle ): array {
		$origSrc  = '';
		$hasAfter = false;
		if ( ! function_exists( 'wp_scripts' ) ) {
			return array( 'src' => '', 'has_after' => false );
		}
		$scripts = wp_scripts();
		if ( ! is_object( $scripts ) || empty( $scripts->registered ) || ! is_array( $scripts->registered ) ) {
			return array( 'src' => '', 'has_after' => false );
		}
		$obj = $scripts->registered[ $handle ] ?? null;
		if ( ! is_object( $obj ) ) {
			return array( 'src' => '', 'has_after' => false );
		}
		if ( isset( $obj->src ) && is_string( $obj->src ) && '' !== $obj->src ) {
			$origSrc = trim( $obj->src );
		}
		if ( isset( $obj->extra ) && is_array( $obj->extra ) && ! empty( $obj->extra['after'] ) && is_array( $obj->extra['after'] ) ) {
			foreach ( $obj->extra['after'] as $chunk ) {
				if ( is_string( $chunk ) && '' !== trim( $chunk ) ) {
					$hasAfter = true;
					break;
				}
			}
		}
		return array( 'src' => $origSrc, 'has_after' => $hasAfter );
	}

	/**
	 * WordPress `script_loader_tag` filter (priority 1, delay mode on optimizable requests only).
	 *
	 * Recognizes real WP script `$handle` values BEFORE obfuscators (WP Hide, Hide My WP Ghost, etc.)
	 * rename `id="..."` and `src="..."` into opaque hashes, stamping a compact internal `data-ec-h`
	 * attribute (opaque single-letter flags, zero plugin names) that `Opt\Js::process()` reads and
	 * strips cleanly from the final HTML.
	 */
	public static function tagScriptHandle( string $tag, string $handle, string $src = '' ): string {
		if ( '' === $handle || false === stripos( $tag, '<script' ) || false !== stripos( $tag, 'data-ec-h' ) ) {
			return $tag;
		}
		if ( defined( 'REST_REQUEST' ) || defined( 'DOING_AJAX' ) || defined( 'XMLRPC_REQUEST' )
			|| ( function_exists( 'is_admin' ) && is_admin() ) ) {
			return $tag;
		}

		$handleLower  = strtolower( trim( $handle ) );
		$regInfo      = self::inspectRegisteredHandle( $handle );
		$origSrc      = $regInfo['src'];
		$hasWpAfter   = $regInfo['has_after'];
		$origSrcLower = strtolower( $origSrc );
		$srcLower     = strtolower( trim( $src ) );
		$token        = trim( $handleLower . ' ' . $origSrcLower . ' ' . $srcLower );
		$flags        = array();

		$sett          = Options::all();
		$delayExcludes = array_map( 'strtolower', Options::parseLines( (string) ( $sett['js_delay_exclude'] ?? '' ) ) );
		foreach ( $delayExcludes as $needle ) {
			if ( '' !== $needle && (
				false !== strpos( $handleLower, $needle )
				|| ( '' !== $origSrcLower && false !== strpos( $origSrcLower, $needle ) )
				|| ( '' !== $srcLower && false !== strpos( $srcLower, $needle ) )
			) ) {
				$flags['e'] = true;
				break;
			}
		}

		if ( 'wp-hooks' === $handleLower ) {
			$flags['h'] = true;
		} elseif ( 'wp-i18n' === $handleLower ) {
			$flags['i'] = true;
		}

		if ( empty( $flags['e'] ) && empty( $flags['h'] ) && empty( $flags['i'] )
			&& ! $hasWpAfter
			&& 1 !== preg_match( self::BLOCKED_AUTO_DEFER_REGEX, $token )
			&& 1 === preg_match( self::AUTO_DEFER_HANDLE_REGEX, $token )
			&& ! self::handleDependsOnBlockedLib( $handle )
		) {
			$candidateSrcs = array();
			if ( '' !== $origSrc ) {
				$candidateSrcs[] = $origSrc;
			}
			if ( '' !== $src && $src !== $origSrc ) {
				$candidateSrcs[] = $src;
			}

			$localPath = null;
			if ( class_exists( '\\FeatherCache\\CacheStore' ) ) {
				foreach ( $candidateSrcs as $cand ) {
					$resolved = CacheStore::urlToPath( $cand );
					if ( null !== $resolved && is_file( $resolved ) && is_readable( $resolved ) ) {
						$localPath = $resolved;
						break;
					}
				}
			}

			if ( null !== $localPath ) {
				$size = @filesize( $localPath );
				$code = ( false !== $size && $size > 0 && $size <= self::LOCAL_AUTO_DEFER_MAX_BYTES ) ? @file_get_contents( $localPath ) : false;
				if ( is_string( $code ) ) {
					$cleanCode = self::stripJsCommentsAndStrings( $code )['clean'];
					if ( 1 !== preg_match( self::DEP_CODE_REGEX, $cleanCode ) ) {
						$flags['a'] = true;
						$flags['z'] = true;
					}
				}
			} else {
				$checkSrc     = '' !== $origSrc ? $origSrc : $src;
				$isThirdParty = false;
				if ( '' !== $checkSrc && ( 0 !== strpos( $checkSrc, '/' ) || 0 === strpos( $checkSrc, '//' ) ) ) {
					$homeHost  = function_exists( 'home_url' ) && function_exists( 'wp_parse_url' )
						? strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) )
						: '';
					$parsedSrc = function_exists( 'wp_parse_url' )
						? wp_parse_url( ( 0 === strpos( $checkSrc, '//' ) ? 'https:' . $checkSrc : $checkSrc ) )
						: parse_url( $checkSrc );
					$srcHost   = is_array( $parsedSrc ) && isset( $parsedSrc['host'] ) ? strtolower( (string) $parsedSrc['host'] ) : '';
					if ( '' !== $srcHost && ( '' === $homeHost || $srcHost !== $homeHost ) ) {
						$isThirdParty = true;
					}
				}
				if ( ! $isThirdParty ) {
					$flags['a'] = true;
					if ( 1 === preg_match( self::VANILLA_KNOWN_HANDLE_REGEX, $handleLower ) ) {
						$flags['z'] = true;
					}
				}
			}
		}

		if ( ! empty( $flags['a'] ) || ! empty( $flags['e'] ) ) {
			if ( 1 === preg_match( self::MENU_HANDLE_REGEX, $token ) ) {
				$flags['m'] = true;
			}
			if ( 1 === preg_match( self::TRP_HANDLE_REGEX, $token ) ) {
				$flags['t'] = true;
			}
			if ( 1 === preg_match( self::MODAL_HANDLE_REGEX, $token ) ) {
				$flags['u'] = true;
			}
		}

		if ( ! empty( $flags ) && $hasWpAfter ) {
			$flags['f'] = true;
		}

		if ( empty( $flags ) ) {
			return $tag;
		}

		$key    = self::registerHandleToken( $handleLower );
		$marker = implode( ',', array_keys( $flags ) ) . ( '' !== $key ? ',' . $key : '' );

		$stamped = false;
		return SafeScanner::replaceTagBlocks(
			$tag,
			'script',
			function ( string $openTag, string $body, string $full ) use ( $marker, &$stamped ) {
				if ( $stamped ) {
					return $full;
				}
				$parsed = SafeScanner::parseOpenTag( $openTag );
				if ( 'script' !== $parsed['tag'] || ! isset( $parsed['attrs']['src'] ) || isset( $parsed['attrs']['data-ec-h'] ) ) {
					return $full;
				}
				$stamped                      = true;
				$parsed['attrs']['data-ec-h'] = array( 'name' => 'data-ec-h', 'value' => $marker );
				return SafeScanner::buildOpenTag( $parsed ) . $body . '</script>';
			},
			array(),
			false
		);
	}

	/**
	 * WordPress `wp_inline_script_attributes` filter (priority 1, delay mode on optimizable requests only).
	 *
	 * Preserves pairing between WP `*-js-extra` / `*-js-before` / `*-js-after` inline scripts and their
	 * owning handle even when WP Hide obfuscates or strips inline `<script id="...">` attributes in OB.
	 *
	 * @param mixed  $attrs
	 * @param string $data
	 * @return mixed
	 */
	public static function tagInlineScriptAttrs( $attrs, string $data = '' ) {
		if ( ! is_array( $attrs ) || isset( $attrs['data-ec-h'] ) || empty( $attrs['id'] ) || ! is_string( $attrs['id'] ) ) {
			return $attrs;
		}
		if ( defined( 'REST_REQUEST' ) || defined( 'DOING_AJAX' ) || defined( 'XMLRPC_REQUEST' )
			|| ( function_exists( 'is_admin' ) && is_admin() ) ) {
			return $attrs;
		}

		$idLower = strtolower( trim( $attrs['id'] ) );
		if ( 1 !== preg_match( '/^(.+?)-js-(extra|before|after)$/', $idLower, $m ) ) {
			return $attrs;
		}
		$base = trim( $m[1] );
		$pos  = $m[2];
		if ( '' === $base ) {
			return $attrs;
		}

		$relevant = isset( self::$handleToKey[ $base ] ) || 'wp-hooks' === $base || 'wp-i18n' === $base;
		if ( ! $relevant ) {
			$regInfo      = self::inspectRegisteredHandle( $base );
			$origSrcLower = strtolower( $regInfo['src'] );
			$token        = trim( $base . ' ' . $origSrcLower );

			$sett          = Options::all();
			$delayExcludes = array_map( 'strtolower', Options::parseLines( (string) ( $sett['js_delay_exclude'] ?? '' ) ) );
			foreach ( $delayExcludes as $needle ) {
				if ( '' !== $needle && ( false !== strpos( $base, $needle ) || ( '' !== $origSrcLower && false !== strpos( $origSrcLower, $needle ) ) ) ) {
					$relevant = true;
					break;
				}
			}
			if ( ! $relevant
				&& 1 !== preg_match( self::BLOCKED_AUTO_DEFER_REGEX, $token )
				&& 1 === preg_match( self::AUTO_DEFER_HANDLE_REGEX, $token )
				&& ! self::handleDependsOnBlockedLib( $base )
			) {
				$relevant = true;
			}
		}

		if ( ! $relevant ) {
			return $attrs;
		}

		$key = self::registerHandleToken( $base );
		if ( '' === $key ) {
			return $attrs;
		}
		$attrs['data-ec-h'] = ( 'after' === $pos ? 'r,' : 'p,' ) . $key;
		return $attrs;
	}

	/**
	 * Fail-open sanitizer stripping any internal `data-ec-h` marker attributes from `<script>` tags.
	 */
	public static function stripHandleMarkers( string $html ): string {
		if ( false === stripos( $html, 'data-ec-h' ) ) {
			return $html;
		}
		return SafeScanner::replaceTagBlocks(
			$html,
			'script',
			function ( string $openTag, string $body, string $full ) {
				if ( false === stripos( $openTag, 'data-ec-h' ) ) {
					return $full;
				}
				$parsed = SafeScanner::parseOpenTag( $openTag );
				if ( 'script' !== $parsed['tag'] || ! isset( $parsed['attrs']['data-ec-h'] ) ) {
					return $full;
				}
				unset( $parsed['attrs']['data-ec-h'] );
				return SafeScanner::buildOpenTag( $parsed ) . $body . '</script>';
			},
			array( 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' ),
			false
		);
	}

	/**
	 * Check recursively whether a registered WP script handle depends on jQuery, Elementor, Swiper, WC, or CF7.
	 */
	private static function handleDependsOnBlockedLib( string $handle ): bool {
		if ( ! function_exists( 'wp_scripts' ) ) {
			return false;
		}
		$scripts = wp_scripts();
		if ( ! is_object( $scripts ) || empty( $scripts->registered ) || ! is_array( $scripts->registered ) ) {
			return false;
		}
		$queue   = array( $handle );
		$visited = array();
		$steps   = 0;
		while ( ! empty( $queue ) && $steps < 64 ) {
			$steps++;
			$cur = array_shift( $queue );
			if ( isset( $visited[ $cur ] ) ) {
				continue;
			}
			$visited[ $cur ] = true;
			if ( ! isset( $scripts->registered[ $cur ] ) || ! is_object( $scripts->registered[ $cur ] ) ) {
				continue;
			}
			$deps = $scripts->registered[ $cur ]->deps ?? array();
			if ( ! is_array( $deps ) ) {
				continue;
			}
			foreach ( $deps as $dep ) {
				if ( ! is_string( $dep ) || '' === $dep ) {
					continue;
				}
				if ( 1 === preg_match( self::WP_BLOCKED_DEP_REGEX, $dep ) ) {
					return true;
				}
				if ( ! isset( $visited[ $dep ] ) ) {
					$queue[] = $dep;
				}
			}
		}
		return false;
	}

	/**
	 * Parse an internal `data-ec-h` marker attribute value into opaque flags and optional original handle base.
	 *
	 * @return array{flags:array<string,bool>,orig_base:string}
	 */
	private static function parseHandleMarker( string $raw ): array {
		$flags    = array();
		$origBase = '';
		if ( '' === $raw ) {
			return array( 'flags' => $flags, 'orig_base' => '' );
		}
		foreach ( explode( ',', $raw ) as $part ) {
			$part = strtolower( trim( $part ) );
			if ( '' === $part ) {
				continue;
			}
			if ( 'k' === $part[0] && strlen( $part ) > 1 && ctype_digit( substr( $part, 1 ) ) ) {
				if ( isset( self::$taggedHandles[ $part ] ) ) {
					$origBase = (string) preg_replace( '/-js$/', '', self::$taggedHandles[ $part ] );
				}
				continue;
			}
			$flags[ $part ] = true;
		}
		return array( 'flags' => $flags, 'orig_base' => $origBase );
	}

	public static function process( string $html, array $sett ): string {
		$mode = (string) ( $sett['js_mode'] ?? 'delay' );
		if ( 'off' === $mode || false === stripos( $html, '<script' ) ) {
			return false !== stripos( $html, 'data-ec-h' ) ? self::stripHandleMarkers( $html ) : $html;
		}

		$delayExcludes = array_map( 'strtolower', Options::parseLines( (string) ( $sett['js_delay_exclude'] ?? '' ) ) );
		$timeout       = isset( $sett['js_delay_timeout'] ) ? (int) $sett['js_delay_timeout'] : 12000;

		// Pass 1 (delay mode): discover WP handles (including obfuscated `data-ec-h` markers), pair
		// inline *-js-extra/*-js-before/*-js-after blocks, detect synchronous *-js-after dependents,
		// promote lightweight zero-dep UI scripts to `defer`, and compute transitive inline dependency closure.
		$pairedInlineIds  = array();
		$pairedSeqs       = array();
		$hasAfterSeqs     = array();
		$autoDeferSeqs    = array();
		$excludedSeqs     = array();
		$closureKeptSeqs  = array();
		$onclickFns       = array();
		$menuBootDeferred = false;
		$uiModalDeferred  = false;
		$trpBootDeferred  = false;
		if ( 'delay' === $mode ) {
			$pairInfo         = self::analyzeScriptPlan( $html, $delayExcludes );
			$pairedInlineIds  = $pairInfo['paired'];
			$pairedSeqs       = $pairInfo['paired_seqs'];
			$hasAfterSeqs     = $pairInfo['has_after_seqs'];
			$autoDeferSeqs    = $pairInfo['auto_defer_seqs'];
			$excludedSeqs     = $pairInfo['excluded_seqs'];
			$closureKeptSeqs  = $pairInfo['closure_kept_seqs'];
			$onclickFns       = $pairInfo['onclick_fns'];
			$menuBootDeferred = ! empty( $pairInfo['menu_deferred'] );
			$uiModalDeferred  = ! empty( $pairInfo['modal_deferred'] );
			$trpBootDeferred  = ! empty( $pairInfo['trp_deferred'] );
		}

		$delayed   = 0;
		$scriptSeq = 0;

		// Pass 2: Safe deterministic <script> rewriting (shields comments, <noscript>, <template>, <textarea>, <pre>, <svg>).
		$html = SafeScanner::replaceTagBlocks(
			$html,
			'script',
			function ( string $openTag, string $body, string $full ) use (
				$mode,
				$delayExcludes,
				$pairedInlineIds,
				$pairedSeqs,
				$hasAfterSeqs,
				$autoDeferSeqs,
				$excludedSeqs,
				$closureKeptSeqs,
				$onclickFns,
				&$scriptSeq,
				&$delayed
			) {
				$seq = $scriptSeq++;
				return self::rewriteScript(
					$openTag,
					$body,
					$full,
					$seq,
					$mode,
					$delayExcludes,
					$pairedInlineIds,
					$pairedSeqs,
					$hasAfterSeqs,
					$autoDeferSeqs,
					$excludedSeqs,
					$closureKeptSeqs,
					$onclickFns,
					$delayed
				);
			},
			array( 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' ),
			false
		);

		// Pass 3: Inject compact high-compatibility delay runtime (+ ATF .elementor-invisible guard when needed) before final </body>.
		if ( 'delay' === $mode && $delayed > 0 ) {
			$runtime = self::buildRuntime( $timeout, $menuBootDeferred, $uiModalDeferred, $trpBootDeferred );
			if ( false !== stripos( $html, 'elementor-invisible' ) ) {
				$runtime = self::buildElementorInvisibleGuard() . $runtime;
			}
			$bodySpan = SafeScanner::findElementSpan( $html, 'body' );
			if ( null !== $bodySpan ) {
				$html = substr( $html, 0, $bodySpan[2] ) . $runtime . substr( $html, $bodySpan[2] );
			}
		}

		return $html;
	}

	/**
	 * Pre-scan <script> tags in delay mode to:
	 *  1) Pair WP inline *-js-extra / *-js-before / *-js-after blocks with excluded owners (incl. obfuscated `data-ec-h`).
	 *  2) Detect synchronous *-js-after dependents for any external script.
	 *  3) Inventory whether jQuery or Elementor frontend is delayed on the page.
	 *  4) Select lightweight, dependency-safe, jQuery-free TRP/header-menu/modal boot scripts for `defer` promotion.
	 *  5) Compute transitive inline dependency closure so sibling zero-dep helper scripts referenced by kept inline scripts stay live.
	 *
	 * @param array<int,string> $delayExcludes
	 * @return array{paired:array<string,bool>,has_after_seqs:array<int,bool>,auto_defer_seqs:array<int,bool>,excluded_seqs:array<int,bool>,closure_kept_seqs:array<int,bool>,onclick_fns:array<string,bool>,menu_deferred:bool,modal_deferred:bool,trp_deferred:bool}
	 */
	private static function analyzeScriptPlan( string $html, array $delayExcludes ): array {
		$paired                 = array();
		$pairedSeqs             = array();
		$pairedByBase           = array();
		$pairedAfterByBase      = array();
		$afterToOwnerSeq        = array();
		$hasAfterBases          = array();
		$inlineBodiesById       = array();
		$inlineBodiesByPairBase = array();
		$inlineScripts          = array();
		$externalScripts        = array();
		$liveInlineBodies       = array();
		$jqueryDelayed          = false;
		$elementorDelayed       = false;
		$hasWpcf7Form           = ( false !== stripos( $html, 'wpcf7-form' ) );
		$onclickFns             = self::extractOnclickFunctionNames( $html );
		$scriptSeq              = 0;

		SafeScanner::replaceTagBlocks(
			$html,
			'script',
			function ( string $openTag, string $body, string $full ) use (
				$delayExcludes,
				$hasWpcf7Form,
				$onclickFns,
				&$scriptSeq,
				&$afterToOwnerSeq,
				&$hasAfterBases,
				&$inlineBodiesById,
				&$inlineBodiesByPairBase,
				&$inlineScripts,
				&$liveInlineBodies,
				&$externalScripts,
				&$jqueryDelayed,
				&$elementorDelayed
			) {
				$seq    = $scriptSeq++;
				$parsed = SafeScanner::parseOpenTag( $openTag );
				if ( isset( $parsed['attrs']['nomodule'] ) ) {
					return $full;
				}
				$rawType = isset( $parsed['attrs']['type']['value'] ) ? strtolower( trim( (string) $parsed['attrs']['type']['value'] ) ) : '';
				$type    = ( false !== strpos( $rawType, ';' ) ) ? trim( (string) strtok( $rawType, ';' ) ) : $rawType;
				if ( ! in_array( $type, self::JS_TYPES, true ) ) {
					return $full;
				}

				$src      = isset( $parsed['attrs']['src']['value'] ) ? trim( (string) $parsed['attrs']['src']['value'] ) : '';
				$srcLower = strtolower( $src );
				$id       = isset( $parsed['attrs']['id']['value'] ) ? strtolower( trim( (string) $parsed['attrs']['id']['value'] ) ) : '';
				$hInfo    = isset( $parsed['attrs']['data-ec-h']['value'] )
					? self::parseHandleMarker( (string) $parsed['attrs']['data-ec-h']['value'] )
					: array( 'flags' => array(), 'orig_base' => '' );
				$hFlags   = $hInfo['flags'];
				$origBase = $hInfo['orig_base'];

				if ( '' === $src ) {
					if ( '' !== $id ) {
						$inlineBodiesById[ $id ] = $body;
					}
					$pairBase = '';
					$pairKind = '';
					if ( '' !== $origBase && ( ! empty( $hFlags['p'] ) || ! empty( $hFlags['r'] ) ) ) {
						$pairBase                             = $origBase;
						$pairKind                             = ! empty( $hFlags['r'] ) ? 'r' : 'p';
						$inlineBodiesByPairBase[ $pairBase ][] = $body;
						if ( 'r' === $pairKind ) {
							$hasAfterBases[ $pairBase ] = true;
						}
					}
					if ( '' !== trim( $body ) ) {
						$isTinyNoTransBoot = ( strlen( $body ) <= 600
							&& ( false !== strpos( $id, 'no-trans' )
								|| ( false !== stripos( $body, 'classList.add' ) && false !== stripos( $body, 'no-trans' ) ) ) );
						$isConsent         = self::isConsentDefaultInline( $body );
						$inlineKeep        = isset( $parsed['attrs']['data-ec-keep'] )
							|| isset( $parsed['attrs']['data-feathercache-keep'] )
							|| 0 === strpos( $id, 'ec-' )
							|| 'feathercache-delay' === $id
							|| $isTinyNoTransBoot
							|| $isConsent
							|| self::hasEcosystemNoDelay( $parsed['attrs'] )
							|| ( 'module' !== $type && self::isZeroDepInteractiveInline( $body, $onclickFns ) );
						if ( ! $inlineKeep && ! empty( $delayExcludes ) ) {
							$bodyLower = strtolower( $body );
							foreach ( $delayExcludes as $needle ) {
								if ( '' !== $needle && ( ( '' !== $id && false !== strpos( $id, $needle ) ) || false !== strpos( $bodyLower, $needle ) ) ) {
									$inlineKeep = true;
									break;
								}
							}
						}
						if ( $inlineKeep ) {
							$liveInlineBodies[] = $id . ' ' . $body;
						}
						$inlineScripts[ $seq ] = array(
							'seq'       => $seq,
							'id'        => $id,
							'pair_base' => $pairBase,
							'pair_kind' => $pairKind,
							'body'      => $body,
							'type'      => $type,
							'kept'      => $inlineKeep,
							'seedable'  => $inlineKeep && 'module' !== $type && 0 !== strpos( $id, 'ec-' ) && ! $isTinyNoTransBoot && ! $isConsent,
							'eligible'  => ( ! $inlineKeep && 'module' !== $type && self::isClosureEligibleInline( $body ) ),
						);
					}
					return $full;
				}

				$explicitKeep = isset( $parsed['attrs']['data-ec-keep'] )
					|| isset( $parsed['attrs']['data-feathercache-keep'] )
					|| 0 === strpos( $id, 'ec-' )
					|| 'feathercache-delay' === $id;

				$hasBlocking = self::hasEcosystemNoDefer( $parsed['attrs'] );
				$isCf7Core   = $hasWpcf7Form && ( 'wp-hooks-js' === $id || 'wp-i18n-js' === $id || ! empty( $hFlags['h'] ) || ! empty( $hFlags['i'] ) );
				$isExcluded  = $explicitKeep || self::hasEcosystemNoDelay( $parsed['attrs'] ) || ! empty( $hFlags['e'] ) || $isCf7Core;
				if ( ! $isExcluded ) {
					foreach ( $delayExcludes as $needle ) {
						if ( '' !== $needle && ( false !== strpos( $srcLower, $needle ) || ( '' !== $id && false !== strpos( $id, $needle ) ) ) ) {
							$isExcluded = true;
							break;
						}
					}
				}

				if ( ! $isExcluded ) {
					if ( preg_match( '/(?:^|[\/_-])jquery(?:-core)?(?:\.min)?\.js(?:\?|$)|^jquery(?:-core)?-js$/i', $srcLower ) || preg_match( '/^jquery(?:-core)?-js$/i', $id ) ) {
						$jqueryDelayed = true;
					}
					if ( preg_match( '/(?:elementor-frontend|elementor\/assets\/js\/frontend)/i', $srcLower . ' ' . $id ) ) {
						$elementorDelayed = true;
					}
				}

				if ( '' !== $id ) {
					$base = preg_replace( '/-js$/', '', $id );
					if ( is_string( $base ) && '' !== $base ) {
						$afterToOwnerSeq[ $base . '-js-after' ] = $seq;
						$afterToOwnerSeq[ $id . '-after' ]      = $seq;
					}
				}
				if ( '' !== $origBase ) {
					$afterToOwnerSeq[ $origBase . '-js-after' ] = $seq;
					$afterToOwnerSeq[ $origBase . '-after' ]    = $seq;
				}

				$externalScripts[] = array(
					'seq'          => $seq,
					'id'           => $id,
					'origBase'     => $origBase,
					'hFlags'       => $hFlags,
					'src'          => $src,
					'srcLower'     => $srcLower,
					'type'         => $type,
					'hasAsync'     => isset( $parsed['attrs']['async'] ),
					'hasDefer'     => isset( $parsed['attrs']['defer'] ),
					'hasBlocking'  => $hasBlocking,
					'explicitKeep' => $explicitKeep,
					'isCf7Core'    => $isCf7Core,
					'isExcluded'   => $isExcluded,
				);

				return $full;
			},
			array( 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' ),
			false
		);

		$hasAfterSeqs = array();
		foreach ( $afterToOwnerSeq as $afterId => $ownerSeq ) {
			if ( isset( $inlineBodiesById[ $afterId ] ) ) {
				$hasAfterSeqs[ $ownerSeq ] = true;
			}
		}

		$autoDeferSeqs    = array();
		$excludedSeqs     = array();
		$menuBootDeferred = false;
		$uiModalDeferred  = false;
		$trpBootDeferred  = false;
		$homeHost         = function_exists( 'home_url' ) && function_exists( 'wp_parse_url' )
			? strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) )
			: '';

		foreach ( $externalScripts as $sc ) {
			$seq      = $sc['seq'];
			$id       = $sc['id'];
			$origBase = $sc['origBase'];
			$hFlags   = $sc['hFlags'];
			$token    = $id . ' ' . $sc['srcLower'];

			if ( ! empty( $hFlags['f'] ) || ( '' !== $origBase && isset( $hasAfterBases[ $origBase ] ) ) ) {
				$hasAfterSeqs[ $seq ] = true;
			}
			if ( $sc['isCf7Core'] ) {
				// Keep wp-hooks-js synchronous ahead of wp-i18n-js when CF7 requires wp.i18n (prevents defer/sync inversion).
				$hasAfterSeqs[ $seq ] = true;
			}

			$pairedIds = array();
			if ( '' !== $id ) {
				$base = preg_replace( '/-js$/', '', $id );
				if ( is_string( $base ) && '' !== $base ) {
					$pairedIds[] = $base . '-js-extra';
					$pairedIds[] = $base . '-js-before';
					$pairedIds[] = $id . '-extra';
					$pairedIds[] = $id . '-before';
				}
			}
			if ( '' !== $origBase ) {
				$pairedIds[] = $origBase . '-js-extra';
				$pairedIds[] = $origBase . '-js-before';
				$pairedIds[] = $origBase . '-extra';
				$pairedIds[] = $origBase . '-before';
			}

			if ( $sc['isExcluded'] ) {
				$excludedSeqs[ $seq ] = true;
				if ( ! empty( $hFlags['m'] ) || 1 === preg_match( self::MENU_HANDLE_REGEX, $token ) ) {
					$menuBootDeferred = true;
				}
				if ( ! empty( $hFlags['t'] ) || 1 === preg_match( self::TRP_HANDLE_REGEX, $token ) ) {
					$trpBootDeferred = true;
				}
				if ( ! empty( $hFlags['u'] ) || 1 === preg_match( self::MODAL_HANDLE_REGEX, $token ) ) {
					$uiModalDeferred = true;
				}
				foreach ( $pairedIds as $pid ) {
					$paired[ $pid ] = true;
				}
				if ( '' !== $id ) {
					$base = preg_replace( '/-js$/', '', $id );
					if ( is_string( $base ) && '' !== $base ) {
						$paired[ $base . '-js-after' ] = true;
						$paired[ $id . '-after' ]      = true;
					}
				}
				if ( '' !== $origBase ) {
					$paired[ $origBase . '-js-after' ] = true;
					$paired[ $origBase . '-after' ]    = true;
					$pairedByBase[ $origBase ]         = true;
					$pairedAfterByBase[ $origBase ]    = true;
				}
				if ( $sc['isCf7Core'] ) {
					$paired['wp-i18n-js-after']  = true;
					$pairedByBase['wp-i18n']     = true;
					$pairedAfterByBase['wp-i18n'] = true;
				}
				continue;
			}

			if ( $sc['hasAsync'] || $sc['hasBlocking'] || ! in_array( $sc['type'], self::CLASSIC_JS_TYPES, true ) ) {
				continue;
			}
			if ( isset( $hasAfterSeqs[ $seq ] ) ) {
				continue;
			}

			if ( 1 === preg_match( self::BLOCKED_AUTO_DEFER_REGEX, $token ) ) {
				continue;
			}
			if ( empty( $hFlags['a'] ) && 1 !== preg_match( self::AUTO_DEFER_HANDLE_REGEX, $token ) ) {
				continue;
			}

			$pairedUnsafe = false;
			foreach ( $pairedIds as $pid ) {
				if ( isset( $inlineBodiesById[ $pid ] ) ) {
					$pClean = self::stripJsCommentsAndStrings( $inlineBodiesById[ $pid ] )['clean'];
					if ( 1 === preg_match( self::DEP_CODE_REGEX, $pClean ) ) {
						$pairedUnsafe = true;
						break;
					}
				}
			}
			if ( ! $pairedUnsafe && '' !== $origBase && ! empty( $inlineBodiesByPairBase[ $origBase ] ) ) {
				foreach ( $inlineBodiesByPairBase[ $origBase ] as $pBody ) {
					$pClean = self::stripJsCommentsAndStrings( $pBody )['clean'];
					if ( 1 === preg_match( self::DEP_CODE_REGEX, $pClean ) ) {
						$pairedUnsafe = true;
						break;
					}
				}
			}
			if ( $pairedUnsafe ) {
				continue;
			}

			$localPath = class_exists( '\\FeatherCache\\CacheStore' ) ? CacheStore::urlToPath( $sc['src'] ) : null;
			if ( null !== $localPath && is_file( $localPath ) && is_readable( $localPath ) ) {
				$size = @filesize( $localPath );
				if ( false === $size || $size <= 0 || $size > self::LOCAL_AUTO_DEFER_MAX_BYTES ) {
					continue;
				}
				$code = @file_get_contents( $localPath );
				if ( ! is_string( $code ) ) {
					continue;
				}
				$cleanCode = self::stripJsCommentsAndStrings( $code )['clean'];
				if ( 1 === preg_match( self::DEP_CODE_REGEX, $cleanCode ) ) {
					continue;
				}
			} else {
				// Non-local or virtual/stealth URL: never promote 3rd-party hosts; allow already-defer'd
				// lightweight UI handles or `script_loader_tag` zero-dep verified (`z`) handles even when
				// jQuery/Elementor are delayed on the same page.
				$srcHost = '';
				if ( 0 !== strpos( $sc['src'], '/' ) || 0 === strpos( $sc['src'], '//' ) ) {
					$parsedSrc = function_exists( 'wp_parse_url' ) ? wp_parse_url( ( 0 === strpos( $sc['src'], '//' ) ? 'https:' . $sc['src'] : $sc['src'] ) ) : parse_url( $sc['src'] );
					$srcHost   = is_array( $parsedSrc ) && isset( $parsedSrc['host'] ) ? strtolower( (string) $parsedSrc['host'] ) : '';
				}
				if ( '' !== $srcHost && ( '' === $homeHost || $srcHost !== $homeHost ) ) {
					continue;
				}
				if ( ( $jqueryDelayed || $elementorDelayed ) && empty( $sc['hasDefer'] ) && empty( $hFlags['z'] ) ) {
					continue;
				}
			}

			$autoDeferSeqs[ $seq ] = true;
			if ( ! empty( $hFlags['m'] ) || 1 === preg_match( self::MENU_HANDLE_REGEX, $token ) ) {
				$menuBootDeferred = true;
			}
			if ( ! empty( $hFlags['t'] ) || 1 === preg_match( self::TRP_HANDLE_REGEX, $token ) ) {
				$trpBootDeferred = true;
			}
			if ( ! empty( $hFlags['u'] ) || 1 === preg_match( self::MODAL_HANDLE_REGEX, $token ) ) {
				$uiModalDeferred = true;
			}
			foreach ( $pairedIds as $pid ) {
				$paired[ $pid ] = true;
			}
			if ( '' !== $origBase ) {
				$pairedByBase[ $origBase ] = true;
			}
		}

		// Mark paired inline scripts (*-js-extra / *-js-before / *-js-after, incl. obfuscated `data-ec-h`) as kept so they also seed transitive closure.
		foreach ( $inlineScripts as $seq => &$in ) {
			$matchedById   = ( '' !== $in['id'] && isset( $paired[ $in['id'] ] ) );
			$matchedByBase = ( '' !== $in['pair_base']
				&& ( ( 'p' === $in['pair_kind'] && isset( $pairedByBase[ $in['pair_base'] ] ) )
					|| ( 'r' === $in['pair_kind'] && isset( $pairedAfterByBase[ $in['pair_base'] ] ) ) ) );
			if ( $matchedById || $matchedByBase ) {
				$pairedSeqs[ $seq ] = true;
				if ( ! $in['kept'] ) {
					$in['kept']         = true;
					$in['seedable']     = ( 'module' !== $in['type'] && 0 !== strpos( $in['id'], 'ec-' ) );
					$in['eligible']     = false;
					$liveInlineBodies[] = $in['id'] . ' ' . $in['body'];
				}
			}
		}
		unset( $in );

		// Compute multi-script transitive inline dependency closure:
		// If any kept inline script references a function/global defined by a sibling zero-dep
		// non-analytics inline script (<=16KB), keep that sibling (and transitively its deps) live too.
		$closureKeptSeqs = array();
		$globalToSeqs    = array();
		foreach ( $inlineScripts as $seq => $in ) {
			if ( ! $in['eligible'] ) {
				continue;
			}
			$defined = self::extractInlineDefinedGlobals( $in['body'] );
			foreach ( $defined as $sym => $_ ) {
				$globalToSeqs[ $sym ][] = $seq;
			}
		}

		if ( ! empty( $globalToSeqs ) ) {
			$queue = array();
			foreach ( $inlineScripts as $seq => $in ) {
				if ( $in['seedable'] ) {
					$queue[] = $seq;
				}
			}
			$visited = array();
			$guard   = 0;
			while ( ! empty( $queue ) && $guard < 128 ) {
				$guard++;
				$curSeq = array_shift( $queue );
				if ( isset( $visited[ $curSeq ] ) || ! isset( $inlineScripts[ $curSeq ] ) ) {
					continue;
				}
				$visited[ $curSeq ] = true;
				$refs               = self::extractInlineReferencedGlobals( $inlineScripts[ $curSeq ]['body'] );
				foreach ( $refs as $sym => $_ ) {
					if ( ! isset( $globalToSeqs[ $sym ] ) ) {
						continue;
					}
					foreach ( $globalToSeqs[ $sym ] as $targetSeq ) {
						if ( ! $inlineScripts[ $targetSeq ]['kept'] ) {
							$inlineScripts[ $targetSeq ]['kept']     = true;
							$inlineScripts[ $targetSeq ]['seedable'] = true;
							$closureKeptSeqs[ $targetSeq ]           = true;
							$liveInlineBodies[]                      = $inlineScripts[ $targetSeq ]['id'] . ' ' . $inlineScripts[ $targetSeq ]['body'];
							$queue[]                                 = $targetSeq;
						}
					}
				}
			}
		}

		// Kept zero-dependency / excluded inline interactive scripts are ALSO already live on first paint;
		// prevent capture-phase click interception from stalling or double-firing their controls.
		foreach ( $liveInlineBodies as $liveBody ) {
			if ( ! $menuBootDeferred && preg_match( '/(?:mobile-toggle|menu-toggle|mobileToggleBtn|nav-toggle|mobile-menu)/i', $liveBody ) ) {
				$menuBootDeferred = true;
			}
			if ( ! $trpBootDeferred && preg_match( '/(?:trp-shortcode-switcher|trp-language-switcher|trp-ls-shortcode|trp-current-language)/i', $liveBody ) ) {
				$trpBootDeferred = true;
			}
			if ( ! $uiModalDeferred && preg_match( '/(?:data-full|egc-team-card|js-open-modal|lightbox|modal|load-more|fs-item|egc-cert-item)/i', $liveBody ) ) {
				$uiModalDeferred = true;
			}
		}

		return array(
			'paired'            => $paired,
			'paired_seqs'       => $pairedSeqs,
			'has_after_seqs'    => $hasAfterSeqs,
			'auto_defer_seqs'   => $autoDeferSeqs,
			'excluded_seqs'     => $excludedSeqs,
			'closure_kept_seqs' => $closureKeptSeqs,
			'onclick_fns'       => $onclickFns,
			'menu_deferred'     => $menuBootDeferred,
			'modal_deferred'    => $uiModalDeferred,
			'trp_deferred'      => $trpBootDeferred,
		);
	}

	/**
	 * Extract custom JS function identifiers invoked inside HTML onclick="..." attributes.
	 *
	 * @return array<string,bool>
	 */
	private static function extractOnclickFunctionNames( string $html ): array {
		$fns = array();
		if ( false === stripos( $html, 'onclick' ) ) {
			return $fns;
		}
		if ( ! preg_match_all( '/\bonclick\s*=\s*(["\'])(.*?)\1/is', $html, $matches ) ) {
			return $fns;
		}
		$builtins = array(
			'window' => true, 'document' => true, 'history' => true, 'location' => true,
			'console' => true, 'alert' => true, 'confirm' => true, 'event' => true,
			'this' => true, 'return' => true, 'void' => true, 'true' => true, 'false' => true,
			'if' => true, 'for' => true, 'while' => true, 'try' => true,
		);
		foreach ( $matches[2] as $expr ) {
			if ( preg_match_all( '/(?:^|[;(&|!?\s])(?:window\.)?([A-Za-z_$][A-Za-z0-9_$]*)\s*\(/', $expr, $calls ) ) {
				foreach ( $calls[1] as $fn ) {
					if ( ! isset( $builtins[ $fn ] ) ) {
						$fns[ $fn ] = true;
					}
				}
			}
		}
		return $fns;
	}

	/**
	 * Check whether a classic inline script is a lightweight, zero-dependency UI handler
	 * (defines page [onclick] functions or binds local FAQ/accordion/lightbox/modal DOM events
	 * without jQuery, Elementor, analytics trackers, or external script injection).
	 *
	 * @param array<string,bool> $onclickFns
	 */
	private static function isZeroDepInteractiveInline( string $body, array $onclickFns ): bool {
		$len = strlen( $body );
		if ( $len <= 0 || $len > 24576 ) {
			return false;
		}
		// Never auto-keep scripts depending on delayed libraries (jQuery/Elementor/Swiper/CF7/WC) or injecting external <script> tags.
		if ( preg_match( '/\b(?:jQuery|elementorFrontend|elementorModules|Swiper|EvgSwiper|wpcf7|wc_|woocommerce)\b|\$\s*\(|\$\.|createElement\s*\(\s*["\'\x60]script["\'\x60]/i', $body ) ) {
			return false;
		}
		$parts = self::stripJsCommentsAndStrings( $body );
		// 1) Defines any function called by an [onclick="..."] attribute on this page (safe even if comments/click-callbacks mention window.gtag/fbq).
		if ( ! empty( $onclickFns ) ) {
			foreach ( $onclickFns as $fn => $_ ) {
				$q = preg_quote( $fn, '/' );
				if ( preg_match( '/(?:\bfunction\s*\*?\s*' . $q . '\b|(?:window|globalThis)\s*\.\s*' . $q . '\s*=(?!=)|\b' . $q . '\s*=\s*(?:async\s+)?(?:function\b|\([^)]*\)\s*=>|[A-Za-z_$][A-Za-z0-9_$]*\s*=>))/', $parts['clean'] )
					|| preg_match( '/\b(?:window|globalThis)\s*\[\s*["\']' . $q . '["\']\s*\]\s*=(?!=)/', $parts['nocomments'] ) ) {
					return true;
				}
			}
		}
		// Block pure analytics/tracker/captcha/network-ping inline blocks from rules (2) & (3).
		if ( preg_match( '/\b(?:gtag|dataLayer|fbq|ttq|clarity|_hmt|lintrk|grecaptcha|turnstile|XMLHttpRequest|sendBeacon)\b/i', $parts['clean'] ) ) {
			return false;
		}
		// 2) Tiny (<=16KB) pure-DOM interactive UI widget script (FAQ/accordion/lightbox/modal/slider/carousel/gallery/grid-hover/tabs/dropdown/menu/file-slot).
		if ( $len <= 16384
			&& preg_match( '/\b(?:addEventListener|onclick)\b/', $parts['clean'] )
			&& preg_match( '/(?:faq|accordion|lightbox|modal|popup|dialog|drawer|slider|carousel|gallery|luxury-grid|ix-stage|proj-grid|load-more|team-card|partners-track|marquee|dropdown|lang-switch|menu-toggle|mobile-menu|nav-toggle|tab-btn|tabs-|data-evg-add-file|aria-expanded)/i', $parts['nocomments'] ) ) {
			return true;
		}
		// 3) Compact (<=12KB) zero-dep pure-DOM UI renderer (no external fetch / iframe / link / document.write,
		// combining click interaction binding with DOM rendering via createElement/appendChild/insertBefore/innerHTML/insertAdjacentHTML/replaceChildren).
		if ( $len <= 12288
			&& 1 !== preg_match( '/\b(?:fetch\s*\(|document\s*\.\s*write\s*\()/i', $parts['clean'] )
			&& 1 !== preg_match( '/\bcreateElement\s*\(\s*["\'\x60](?:iframe|link)["\'\x60]/i', $parts['nocomments'] )
			&& 1 === preg_match( '/\baddEventListener\s*\(\s*["\'\x60]click["\'\x60]|\.onclick\s*=/', $parts['nocomments'] )
			&& 1 === preg_match( '/\b(?:createElement|appendChild|insertBefore|innerHTML|insertAdjacentHTML|replaceChildren)\b/', $parts['clean'] ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether a sibling classic inline script is eligible to be pulled into the live set by
	 * transitive inline dependency closure (<=16KB, zero delayed library deps, zero analytics/trackers).
	 */
	private static function isClosureEligibleInline( string $body ): bool {
		$len = strlen( $body );
		if ( $len <= 0 || $len > 16384 ) {
			return false;
		}
		if ( 1 === preg_match( '/\b(?:jQuery|elementorFrontend|elementorModules|Swiper|EvgSwiper|wpcf7|wc_|woocommerce)\b|\$\s*\(|\$\./i', $body ) ) {
			return false;
		}
		if ( 1 === preg_match( '/\b(?:gtag|dataLayer|fbq|_fbq|ttq|clarity|_hmt|lintrk|grecaptcha|turnstile|hj|_hjSettings|sendBeacon|google-analytics|googletagmanager)\b/i', $body ) ) {
			return false;
		}
		// Allow on-demand same-origin lazy data loaders (e.g. window.evcLoadCases loading "/assets/data.js" on click/hover),
		// while still refusing third-party external script injectors inside transitive closure.
		if ( 1 === preg_match( '/\bcreateElement\s*\(\s*["\'\x60]script["\'\x60]/i', $body )
			&& 1 === preg_match( '/(?:https?:)?\/\/[a-z0-9.-]+/i', $body ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Built-in JS/DOM/analytics identifiers excluded from transitive inline dependency matching.
	 *
	 * @return array<string,bool>
	 */
	private static function closureIgnoredIdentifiers(): array {
		static $set = null;
		if ( null === $set ) {
			$set = array_fill_keys(
				array(
					'if', 'else', 'for', 'while', 'do', 'switch', 'case', 'default', 'break', 'continue',
					'function', 'return', 'typeof', 'instanceof', 'new', 'delete', 'void', 'throw', 'try', 'catch', 'finally',
					'var', 'let', 'const', 'class', 'extends', 'super', 'this', 'true', 'false', 'null', 'undefined',
					'async', 'await', 'yield', 'import', 'export', 'from', 'of', 'in', 'with', 'debugger',
					'NaN', 'Infinity', 'arguments', 'window', 'document', 'globalThis', 'self', 'top', 'parent', 'frames',
					'console', 'location', 'history', 'navigator', 'screen', 'performance', 'localStorage', 'sessionStorage',
					'Math', 'Date', 'JSON', 'Array', 'Object', 'String', 'Number', 'Boolean', 'RegExp', 'Error', 'TypeError',
					'Promise', 'Map', 'Set', 'WeakMap', 'WeakSet', 'Symbol', 'Proxy', 'Reflect', 'Intl', 'BigInt',
					'URL', 'URLSearchParams', 'FormData', 'Headers', 'Request', 'Response', 'Event', 'CustomEvent',
					'MouseEvent', 'PointerEvent', 'KeyboardEvent', 'TouchEvent', 'FocusEvent', 'PageTransitionEvent',
					'MutationObserver', 'IntersectionObserver', 'ResizeObserver', 'XMLHttpRequest', 'AbortController',
					'Node', 'NodeList', 'Element', 'HTMLElement', 'SVGElement', 'DocumentFragment', 'Image', 'Audio', 'Option',
					'Blob', 'File', 'FileReader', 'Worker', 'DOMParser', 'CSS', 'WebAssembly',
					'setTimeout', 'clearTimeout', 'setInterval', 'clearInterval', 'requestAnimationFrame', 'cancelAnimationFrame',
					'queueMicrotask', 'fetch', 'alert', 'confirm', 'prompt', 'open', 'close', 'focus', 'blur', 'print',
					'scroll', 'scrollTo', 'scrollBy', 'getComputedStyle', 'matchMedia', 'atob', 'btoa',
					'encodeURI', 'decodeURI', 'encodeURIComponent', 'decodeURIComponent', 'parseInt', 'parseFloat',
					'isNaN', 'isFinite', 'eval', 'Function', 'addEventListener', 'removeEventListener', 'dispatchEvent',
					'postMessage', 'innerWidth', 'innerHeight', 'outerWidth', 'outerHeight', 'scrollY', 'scrollX',
					'pageYOffset', 'pageXOffset', 'devicePixelRatio', 'onload', 'onerror', 'onclick', 'onresize', 'onscroll',
					'gtag', 'fbq', '_fbq', 'ttq', 'clarity', 'dataLayer', '_hmt', 'lintrk', 'grecaptcha', 'turnstile',
					'hj', '_hjSettings', 'jQuery', 'elementorFrontend', 'elementorModules', 'Swiper', 'EvgSwiper', 'wpcf7',
				),
				true
			);
		}
		return $set;
	}

	/**
	 * Single-pass O(N) JS comment/string/regex-literal stripper + top-level brace-depth skeleton builder
	 * for read-only transitive inline dependency and zero-dep analysis.
	 *
	 * @return array{clean:string,top:string,nocomments:string}
	 */
	private static function stripJsCommentsAndStrings( string $code ): array {
		static $regexKeywords = array(
			'return' => true, 'case' => true, 'throw' => true, 'in' => true,
			'instanceof' => true, 'typeof' => true, 'void' => true, 'delete' => true,
			'new' => true, 'do' => true, 'else' => true, 'of' => true,
			'yield' => true, 'await' => true,
		);
		static $regexPrevChars = array(
			'(' => true, '[' => true, '{' => true, ',' => true, ';' => true,
			':' => true, '?' => true, '=' => true, '!' => true, '&' => true,
			'|' => true, '^' => true, '~' => true, '+' => true, '-' => true,
			'*' => true, '%' => true, '<' => true, '>' => true,
		);

		$len           = strlen( $code );
		$clean         = '';
		$top           = '';
		$nocomments    = '';
		$depth         = 0;
		$tplStack      = array();
		$inTpl         = false;
		$canStartRegex = true;

		for ( $i = 0; $i < $len; $i++ ) {
			$c    = $code[ $i ];
			$next = ( $i + 1 < $len ) ? $code[ $i + 1 ] : '';

			if ( $inTpl ) {
				if ( '\\' === $c && $i + 1 < $len ) {
					$nocomments .= $c . $next;
					$clean      .= '  ';
					if ( 0 === $depth ) {
						$top .= '  ';
					}
					$i++;
					continue;
				}
				if ( '`' === $c ) {
					$inTpl         = false;
					$canStartRegex = false;
					$nocomments   .= '`';
					$clean        .= '"';
					if ( 0 === $depth ) {
						$top .= '"';
					}
					continue;
				}
				if ( '$' === $c && '{' === $next ) {
					$inTpl         = false;
					$canStartRegex = true;
					$tplStack[]    = $depth;
					$depth++;
					$nocomments   .= '${';
					$clean        .= ' {';
					if ( 1 === $depth ) {
						$top .= '{';
					}
					$i++;
					continue;
				}
				$nocomments .= $c;
				$clean      .= ( "\n" === $c ? "\n" : ' ' );
				if ( 0 === $depth ) {
					$top .= ( "\n" === $c ? "\n" : ' ' );
				}
				continue;
			}

			// Single-line comment // ...
			if ( '/' === $c && '/' === $next ) {
				$i += 2;
				while ( $i < $len && "\n" !== $code[ $i ] ) {
					$i++;
				}
				$nocomments .= "\n";
				$clean      .= "\n";
				if ( 0 === $depth ) {
					$top .= "\n";
				}
				continue;
			}

			// Block comment /* ... */
			if ( '/' === $c && '*' === $next ) {
				$i += 2;
				while ( $i + 1 < $len && ! ( '*' === $code[ $i ] && '/' === $code[ $i + 1 ] ) ) {
					$i++;
				}
				$i++;
				$nocomments .= ' ';
				$clean      .= ' ';
				if ( 0 === $depth ) {
					$top .= ' ';
				}
				continue;
			}

			// RegExp literal /pattern/flags (when `/` starts an expression rather than division).
			if ( '/' === $c && $canStartRegex ) {
				$j       = $i + 1;
				$inClass = false;
				$closed  = false;
				while ( $j < $len ) {
					$rc = $code[ $j ];
					if ( "\n" === $rc || "\r" === $rc ) {
						break;
					}
					if ( '\\' === $rc && $j + 1 < $len ) {
						$j += 2;
						continue;
					}
					if ( '[' === $rc ) {
						$inClass = true;
					} elseif ( ']' === $rc ) {
						$inClass = false;
					} elseif ( '/' === $rc && ! $inClass ) {
						$closed = true;
						$j++;
						while ( $j < $len && ctype_alpha( $code[ $j ] ) ) {
							$j++;
						}
						break;
					}
					$j++;
				}
				if ( $closed ) {
					$nocomments   .= substr( $code, $i, $j - $i );
					$clean        .= ' / / ';
					if ( 0 === $depth ) {
						$top .= ' / / ';
					}
					$i             = $j - 1;
					$canStartRegex = false;
					continue;
				}
			}

			// Single or double quoted string literal
			if ( '"' === $c || "'" === $c ) {
				$q           = $c;
				$nocomments .= $q;
				$clean      .= $q;
				if ( 0 === $depth ) {
					$top .= $q;
				}
				$i++;
				while ( $i < $len ) {
					$sc = $code[ $i ];
					if ( '\\' === $sc && $i + 1 < $len ) {
						$nocomments .= $sc . $code[ $i + 1 ];
						$i += 2;
						continue;
					}
					$nocomments .= $sc;
					if ( $sc === $q || "\n" === $sc ) {
						break;
					}
					$i++;
				}
				$clean .= $q;
				if ( 0 === $depth ) {
					$top .= $q;
				}
				$canStartRegex = false;
				continue;
			}

			// Template string literal `...`
			if ( '`' === $c ) {
				$inTpl       = true;
				$nocomments .= '`';
				$clean      .= '"';
				if ( 0 === $depth ) {
					$top .= '"';
				}
				continue;
			}

			// Identifier / keyword token (fast-path so regex-preceding keywords like `return /re/` work).
			if ( ctype_alpha( $c ) || '_' === $c || '$' === $c ) {
				$wStart = $i;
				$i++;
				while ( $i < $len && ( ctype_alnum( $code[ $i ] ) || '_' === $code[ $i ] || '$' === $code[ $i ] ) ) {
					$i++;
				}
				$word        = substr( $code, $wStart, $i - $wStart );
				$nocomments .= $word;
				$clean      .= $word;
				if ( 0 === $depth ) {
					$top .= $word;
				}
				$canStartRegex = isset( $regexKeywords[ $word ] );
				$i--;
				continue;
			}

			// Handle ++ and -- (postfix increment/decrement precedes division, not regex).
			if ( ( '+' === $c && '+' === $next ) || ( '-' === $c && '-' === $next ) ) {
				$pair        = $c . $next;
				$nocomments .= $pair;
				$clean      .= $pair;
				if ( 0 === $depth ) {
					$top .= $pair;
				}
				$canStartRegex = false;
				$i++;
				continue;
			}

			$nocomments .= $c;
			$clean      .= $c;

			if ( '{' === $c ) {
				if ( 0 === $depth ) {
					$top .= '{';
				}
				$depth++;
				$canStartRegex = true;
			} elseif ( '}' === $c ) {
				if ( ! empty( $tplStack ) && end( $tplStack ) === $depth - 1 ) {
					array_pop( $tplStack );
					$depth--;
					$inTpl = true;
					if ( 0 === $depth ) {
						$top .= '}';
					}
				} else {
					if ( $depth > 0 ) {
						$depth--;
					}
					if ( 0 === $depth ) {
						$top .= '}';
					}
					$canStartRegex = true;
				}
			} else {
				if ( 0 === $depth ) {
					$top .= $c;
				}
				if ( ! ctype_space( $c ) ) {
					$canStartRegex = isset( $regexPrevChars[ $c ] );
				}
			}
		}

		return array(
			'clean'      => $clean,
			'top'        => $top,
			'nocomments' => $nocomments,
		);
	}

	/**
	 * Extract declared variable names from `var`/`let`/`const` statements (including comma-separated
	 * multi-declarators like `var a = 1, b = function(){};` and optional destructuring bindings).
	 *
	 * @param bool $topLevelOnly Skip `var/let/const` inside `(...)` (e.g. `for (var i = 0; ...)`).
	 * @return array<int,string>
	 */
	private static function extractVarDeclaratorNames( string $cleanCode, bool $topLevelOnly ): array {
		$names  = array();
		$len    = strlen( $cleanCode );
		$pDepth = 0;
		$bDepth = 0;
		$cDepth = 0;

		for ( $i = 0; $i < $len; $i++ ) {
			$c = $cleanCode[ $i ];
			if ( '(' === $c ) {
				$pDepth++;
				continue;
			}
			if ( ')' === $c ) {
				if ( $pDepth > 0 ) {
					$pDepth--;
				}
				continue;
			}
			if ( '[' === $c ) {
				$bDepth++;
				continue;
			}
			if ( ']' === $c ) {
				if ( $bDepth > 0 ) {
					$bDepth--;
				}
				continue;
			}
			if ( '{' === $c ) {
				$cDepth++;
				continue;
			}
			if ( '}' === $c ) {
				if ( $cDepth > 0 ) {
					$cDepth--;
				}
				continue;
			}

			if ( ! ( ctype_alpha( $c ) || '_' === $c || '$' === $c ) ) {
				continue;
			}
			$wStart = $i;
			$i++;
			while ( $i < $len && ( ctype_alnum( $cleanCode[ $i ] ) || '_' === $cleanCode[ $i ] || '$' === $cleanCode[ $i ] ) ) {
				$i++;
			}
			$word = substr( $cleanCode, $wStart, $i - $wStart );
			$i--;

			if ( 'var' !== $word && 'let' !== $word && 'const' !== $word ) {
				continue;
			}
			if ( $topLevelOnly && ( $pDepth > 0 || $bDepth > 0 || $cDepth > 0 ) ) {
				continue;
			}

			// Scan declarator list until statement terminator (`;`, ASI newline, or unmatched closer) at this nesting level.
			$baseP     = $pDepth;
			$baseB     = $bDepth;
			$baseC     = $cDepth;
			$expectId  = true;
			$prevNonWs = '';
			$j         = $i + 1;
			while ( $j < $len ) {
				$ch = $cleanCode[ $j ];
				if ( "\n" === $ch || "\r" === $ch ) {
					$j++;
					if ( ! $expectId && $pDepth === $baseP && $bDepth === $baseB && $cDepth === $baseC
						&& '' !== $prevNonWs && false === strpos( ',=?:+-*/&|!^%~<>', $prevNonWs )
					) {
						$peek = $j;
						while ( $peek < $len && ctype_space( $cleanCode[ $peek ] ) ) {
							$peek++;
						}
						if ( $peek >= $len || ',' !== $cleanCode[ $peek ] ) {
							break;
						}
					}
					continue;
				}
				if ( ctype_space( $ch ) ) {
					$j++;
					continue;
				}
				if ( $expectId && $pDepth === $baseP && $bDepth === $baseB && $cDepth === $baseC ) {
					if ( ctype_alpha( $ch ) || '_' === $ch || '$' === $ch ) {
						$idStart = $j;
						$j++;
						while ( $j < $len && ( ctype_alnum( $cleanCode[ $j ] ) || '_' === $cleanCode[ $j ] || '$' === $cleanCode[ $j ] ) ) {
							$j++;
						}
						$names[]   = substr( $cleanCode, $idStart, $j - $idStart );
						$expectId  = false;
						$prevNonWs = 'a';
						continue;
					}
					if ( ! $topLevelOnly && ( '{' === $ch || '[' === $ch ) ) {
						// Capture simple destructuring bindings (localDecls mode only): const { a, b: c } = x / const [a, b] = x.
						$closeChar = ( '{' === $ch ) ? '}' : ']';
						$dStart    = $j + 1;
						$nest      = 1;
						$j++;
						while ( $j < $len && $nest > 0 ) {
							if ( $cleanCode[ $j ] === $ch ) {
								$nest++;
							} elseif ( $cleanCode[ $j ] === $closeChar ) {
								$nest--;
							}
							$j++;
						}
						$inner = substr( $cleanCode, $dStart, max( 0, $j - $dStart - 1 ) );
						if ( preg_match_all( '/([A-Za-z_$][A-Za-z0-9_$]*)/', $inner, $dm ) ) {
							foreach ( $dm[1] as $ds ) {
								$names[] = $ds;
							}
						}
						$expectId  = false;
						$prevNonWs = $closeChar;
						continue;
					}
					break;
				}

				if ( $pDepth === $baseP && $bDepth === $baseB && $cDepth === $baseC ) {
					if ( ';' === $ch || ')' === $ch || '}' === $ch ) {
						break;
					}
					if ( ',' === $ch ) {
						$expectId  = true;
						$prevNonWs = ',';
						$j++;
						continue;
					}
				}
				if ( '(' === $ch ) {
					$pDepth++;
				} elseif ( ')' === $ch && $pDepth > $baseP ) {
					$pDepth--;
				} elseif ( '[' === $ch ) {
					$bDepth++;
				} elseif ( ']' === $ch && $bDepth > $baseB ) {
					$bDepth--;
				} elseif ( '{' === $ch ) {
					$cDepth++;
				} elseif ( '}' === $ch && $cDepth > $baseC ) {
					$cDepth--;
				}
				$prevNonWs = $ch;
				$j++;
			}
			$pDepth = $baseP;
			$bDepth = $baseB;
			$cDepth = $baseC;
		}

		return $names;
	}

	/**
	 * Extract global function/variable identifiers defined by a sibling inline script:
	 *  - `window.fn =` / `globalThis.fn =` / `window['fn'] =` (at any scope depth, incl. inside IIFEs)
	 *  - top-level (brace depth 0) `function fn(` / `function* fn(` / `var|let|const a = ..., b = ...` / `class Fn`
	 *
	 * @return array<string,bool>
	 */
	private static function extractInlineDefinedGlobals( string $body ): array {
		$ignored = self::closureIgnoredIdentifiers();
		$parts   = self::stripJsCommentsAndStrings( $body );
		$defined = array();

		if ( preg_match_all( '/\b(?:window|globalThis)\s*\.\s*([A-Za-z_$][A-Za-z0-9_$]*)\s*=(?!=)/', $parts['clean'], $m ) ) {
			foreach ( $m[1] as $sym ) {
				if ( strlen( $sym ) >= 3 && ! isset( $ignored[ $sym ] ) ) {
					$defined[ $sym ] = true;
				}
			}
		}
		if ( preg_match_all( '/\b(?:window|globalThis)\s*\[\s*["\']([A-Za-z_$][A-Za-z0-9_$]*)["\']\s*\]\s*=(?!=)/', $parts['nocomments'], $m ) ) {
			foreach ( $m[1] as $sym ) {
				if ( strlen( $sym ) >= 3 && ! isset( $ignored[ $sym ] ) ) {
					$defined[ $sym ] = true;
				}
			}
		}
		if ( preg_match_all( '/\bfunction\s*\*?\s*([A-Za-z_$][A-Za-z0-9_$]*)\s*\(/', $parts['top'], $m ) ) {
			foreach ( $m[1] as $sym ) {
				if ( strlen( $sym ) >= 3 && ! isset( $ignored[ $sym ] ) ) {
					$defined[ $sym ] = true;
				}
			}
		}
		foreach ( self::extractVarDeclaratorNames( $parts['top'], true ) as $sym ) {
			if ( strlen( $sym ) >= 3 && ! isset( $ignored[ $sym ] ) ) {
				$defined[ $sym ] = true;
			}
		}
		if ( preg_match_all( '/\bclass\s+([A-Za-z_$][A-Za-z0-9_$]*)\b/', $parts['top'], $m ) ) {
			foreach ( $m[1] as $sym ) {
				if ( strlen( $sym ) >= 3 && ! isset( $ignored[ $sym ] ) ) {
					$defined[ $sym ] = true;
				}
			}
		}

		return $defined;
	}

	/**
	 * Extract global identifiers referenced by a kept inline script (`window.fn`, `window['fn']`,
	 * or bare undeclared identifiers not declared locally inside the same script).
	 *
	 * @return array<string,bool>
	 */
	private static function extractInlineReferencedGlobals( string $body ): array {
		if ( strlen( $body ) > 65536 ) {
			$body = substr( $body, 0, 65536 );
		}
		$ignored = self::closureIgnoredIdentifiers();
		$parts   = self::stripJsCommentsAndStrings( $body );
		$refs    = array();

		// 1) Explicit window.X / globalThis.X / window['X'] references (always global).
		if ( preg_match_all( '/\b(?:window|globalThis)\s*\.\s*([A-Za-z_$][A-Za-z0-9_$]*)/', $parts['clean'], $m ) ) {
			foreach ( $m[1] as $sym ) {
				if ( strlen( $sym ) >= 3 && ! isset( $ignored[ $sym ] ) ) {
					$refs[ $sym ] = true;
				}
			}
		}
		if ( preg_match_all( '/\b(?:window|globalThis)\s*\[\s*["\']([A-Za-z_$][A-Za-z0-9_$]*)["\']\s*\]/', $parts['nocomments'], $m ) ) {
			foreach ( $m[1] as $sym ) {
				if ( strlen( $sym ) >= 3 && ! isset( $ignored[ $sym ] ) ) {
					$refs[ $sym ] = true;
				}
			}
		}

		// 2) Build local declarations (var/let/const incl. multi-declarators, function/class names, function/arrow/catch params).
		$localDecls = array();
		if ( preg_match_all( '/\b(?:function\s*\*?|class)\s+([A-Za-z_$][A-Za-z0-9_$]*)\b/', $parts['clean'], $m ) ) {
			foreach ( $m[1] as $sym ) {
				$localDecls[ $sym ] = true;
			}
		}
		foreach ( self::extractVarDeclaratorNames( $parts['clean'], false ) as $sym ) {
			$localDecls[ $sym ] = true;
		}
		// Function parameter lists: `function foo(a, b = 1)` and `function(a, b)`.
		if ( preg_match_all( '/\bfunction\s*\*?\s*(?:[A-Za-z_$][A-Za-z0-9_$]*)?\s*\(([^)]*)\)/', $parts['clean'], $m ) ) {
			foreach ( $m[1] as $pList ) {
				if ( '' !== trim( $pList ) && preg_match_all( '/(?:^|,)\s*(?:\.\.\.)?([A-Za-z_$][A-Za-z0-9_$]*)/', $pList, $pm ) ) {
					foreach ( $pm[1] as $ps ) {
						$localDecls[ $ps ] = true;
					}
				}
			}
		}
		// Arrow parameter lists: `(a, b) =>` and single `item =>`.
		if ( preg_match_all( '/\(([^()]*)\)\s*=>/', $parts['clean'], $m ) ) {
			foreach ( $m[1] as $pList ) {
				if ( '' !== trim( $pList ) && preg_match_all( '/(?:^|,)\s*(?:\.\.\.)?([A-Za-z_$][A-Za-z0-9_$]*)/', $pList, $pm ) ) {
					foreach ( $pm[1] as $ps ) {
						$localDecls[ $ps ] = true;
					}
				}
			}
		}
		if ( preg_match_all( '/\b([A-Za-z_$][A-Za-z0-9_$]*)\s*=>/', $parts['clean'], $m ) ) {
			foreach ( $m[1] as $ps ) {
				$localDecls[ $ps ] = true;
			}
		}
		// `catch (err)` parameter.
		if ( preg_match_all( '/\bcatch\s*\(\s*([A-Za-z_$][A-Za-z0-9_$]*)\s*\)/', $parts['clean'], $m ) ) {
			foreach ( $m[1] as $ps ) {
				$localDecls[ $ps ] = true;
			}
		}

		// 3) Bare undeclared identifiers (calls, member bases, callbacks, ternary branches; skipping object literal keys `{ k: v }`).
		$clean    = $parts['clean'];
		$cleanLen = strlen( $clean );
		if ( preg_match_all( '/(?<![.\w$])([A-Za-z_$][A-Za-z0-9_$]{2,})(?![\w$])/', $clean, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $match ) {
				$sym = $match[0];
				if ( isset( $ignored[ $sym ] ) || isset( $localDecls[ $sym ] ) ) {
					continue;
				}
				$off   = $match[1];
				$after = $off + strlen( $sym );
				while ( $after < $cleanLen && ctype_space( $clean[ $after ] ) ) {
					$after++;
				}
				if ( $after < $cleanLen && ':' === $clean[ $after ] && ( $after + 1 >= $cleanLen || ':' !== $clean[ $after + 1 ] ) ) {
					// Followed by `:`: keep if ternary branch (`cond ? sym : alt`), skip object literal key (`{ sym: val }`).
					$before = $off - 1;
					while ( $before >= 0 && ctype_space( $clean[ $before ] ) ) {
						$before--;
					}
					if ( $before < 0 || '?' !== $clean[ $before ] ) {
						continue;
					}
				}
				$refs[ $sym ] = true;
			}
		}

		return $refs;
	}

	/**
	 * Standard WordPress ecosystem attributes opting a script out of JS delay
	 * (WP Rocket / LiteSpeed / Perfmatters / WP Meteor / Autoptimize / Rocket Loader).
	 *
	 * @param array<string,array{name:string,value:?string}> $attrs
	 */
	private static function hasEcosystemNoDelay( array $attrs ): bool {
		foreach ( array( 'data-no-optimize', 'data-no-delay', 'data-perfmatters-no-delay', 'data-wpmeteor-nooptimize' ) as $k ) {
			if ( isset( $attrs[ $k ] ) ) {
				$v = strtolower( trim( (string) ( $attrs[ $k ]['value'] ?? '' ) ) );
				if ( '' === $v || '1' === $v || 'true' === $v || 'yes' === $v ) {
					return true;
				}
			}
		}
		if ( isset( $attrs['data-cfasync'] ) && 'false' === strtolower( trim( (string) ( $attrs['data-cfasync']['value'] ?? '' ) ) ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Attributes opting an external script out of automatic `defer` promotion.
	 *
	 * @param array<string,array{name:string,value:?string}> $attrs
	 */
	private static function hasEcosystemNoDefer( array $attrs ): bool {
		if ( isset( $attrs['data-ec-blocking'] ) || isset( $attrs['data-pagespeed-no-defer'] ) ) {
			return true;
		}
		if ( isset( $attrs['data-no-defer'] ) ) {
			$v = strtolower( trim( (string) ( $attrs['data-no-defer']['value'] ?? '' ) ) );
			if ( '' === $v || '1' === $v || 'true' === $v || 'yes' === $v ) {
				return true;
			}
		}
		return false;
	}

	private static function rewriteScript(
		string $openTag,
		string $body,
		string $full,
		int $seq,
		string $mode,
		array $delayExcludes,
		array $pairedInlineIds,
		array $pairedSeqs,
		array $hasAfterSeqs,
		array $autoDeferSeqs,
		array $excludedSeqs,
		array $closureKeptSeqs,
		array $onclickFns,
		int &$delayed
	): string {
		$parsed = SafeScanner::parseOpenTag( $openTag );
		if ( 'script' !== $parsed['tag'] ) {
			return $full;
		}

		// Always strip internal `data-ec-h` handle marker before returning any <script> tag.
		$hadMarker = isset( $parsed['attrs']['data-ec-h'] );
		if ( $hadMarker ) {
			unset( $parsed['attrs']['data-ec-h'] );
		}
		$cleanFull = $hadMarker ? ( SafeScanner::buildOpenTag( $parsed ) . $body . '</script>' ) : $full;

		// Skip <script nomodule> completely: modern browsers never execute it or fire onload/onerror
		// (delaying it would permanently deadlock step() in every modern browser).
		if ( isset( $parsed['attrs']['nomodule'] ) ) {
			return $cleanFull;
		}

		// Extract normalized MIME type (strip charset/parameters if present).
		$rawType = isset( $parsed['attrs']['type']['value'] ) ? strtolower( trim( (string) $parsed['attrs']['type']['value'] ) ) : '';
		$type    = ( false !== strpos( $rawType, ';' ) ) ? trim( (string) strtok( $rawType, ';' ) ) : $rawType;

		// Never touch non-JS blocks (application/ld+json, speculationrules, importmap, text/template, already text/ec-delay).
		if ( ! in_array( $type, self::JS_TYPES, true ) ) {
			return $cleanFull;
		}

		$src = isset( $parsed['attrs']['src']['value'] ) ? trim( (string) $parsed['attrs']['src']['value'] ) : null;
		$id  = isset( $parsed['attrs']['id']['value'] ) ? strtolower( trim( (string) $parsed['attrs']['id']['value'] ) ) : '';

		// Never touch EvolutionCache's own runtime, explicitly kept scripts,
		// or tiny first-paint anti-FOUC / no-transition boot scripts (<=600B).
		$isTinyNoTransBoot = ( null === $src && strlen( $body ) <= 600
			&& ( false !== strpos( $id, 'no-trans' )
				|| ( false !== stripos( $body, 'classList.add' ) && false !== stripos( $body, 'no-trans' ) ) ) );

		$explicitKeep = isset( $parsed['attrs']['data-ec-keep'] )
			|| isset( $parsed['attrs']['data-feathercache-keep'] )
			|| 0 === strpos( $id, 'ec-' )
			|| 'feathercache-delay' === $id
			|| $isTinyNoTransBoot;

		$hasBlocking = self::hasEcosystemNoDefer( $parsed['attrs'] );

		// Defer mode: add `defer` to blocking external classic scripts (respecting data-ec-keep & data-no-defer!).
		if ( 'defer' === $mode ) {
			if ( null !== $src && '' !== $src
				&& ! $explicitKeep
				&& ! $hasBlocking
				&& in_array( $type, self::CLASSIC_JS_TYPES, true )
				&& ! isset( $parsed['attrs']['async'] )
				&& ! isset( $parsed['attrs']['defer'] )
			) {
				$parsed['attrs']['defer'] = array( 'name' => 'defer', 'value' => null );
				return SafeScanner::buildOpenTag( $parsed ) . $body . '</script>';
			}
			return $cleanFull;
		}

		// Delay mode.
		if ( null === $src && '' === trim( $body ) ) {
			return $cleanFull; // Empty inline tag.
		}

		$isExcluded = $explicitKeep || self::hasEcosystemNoDelay( $parsed['attrs'] ) || isset( $excludedSeqs[ $seq ] );

		// Always keep synchronous Google Consent Mode default initialization (prevents GDPR race),
		// transitive-closure inline dependencies, and zero-dependency [onclick]/FAQ/pure-DOM UI scripts.
		if ( ! $isExcluded && null === $src && self::isConsentDefaultInline( $body ) ) {
			$isExcluded = true;
		}
		if ( ! $isExcluded && null === $src && isset( $closureKeptSeqs[ $seq ] ) ) {
			$isExcluded = true;
		}
		if ( ! $isExcluded && null === $src && 'module' !== $type && self::isZeroDepInteractiveInline( $body, $onclickFns ) ) {
			$isExcluded = true;
		}

		// Keep WP inline localization data blocks paired with excluded/auto-deferred external scripts (by id or obfuscated `data-ec-h`).
		if ( ! $isExcluded && null === $src && ( isset( $pairedSeqs[ $seq ] ) || ( '' !== $id && isset( $pairedInlineIds[ $id ] ) ) ) ) {
			$isExcluded = true;
		}

		// Match exclusion keywords against src, id, AND inline script body.
		if ( ! $isExcluded && ! empty( $delayExcludes ) ) {
			$haystack = '';
			if ( null !== $src ) {
				$haystack .= strtolower( $src ) . ' ';
			}
			if ( '' !== $id ) {
				$haystack .= $id . ' ';
			}
			$bodyLower = ( null === $src ) ? strtolower( $body ) : '';

			foreach ( $delayExcludes as $needle ) {
				if ( '' === $needle ) {
					continue;
				}
				if ( '' !== $haystack && false !== strpos( $haystack, $needle ) ) {
					$isExcluded = true;
					break;
				}
				if ( '' !== $bodyLower && false !== strpos( $bodyLower, $needle ) ) {
					$isExcluded = true;
					break;
				}
			}
		}

		$isAutoDeferred = ! $isExcluded
			&& null !== $src
			&& '' !== $src
			&& ! isset( $hasAfterSeqs[ $seq ] )
			&& isset( $autoDeferSeqs[ $seq ] );

		// Excluded or auto-deferred scripts: external classic scripts degrade cleanly to `defer`
		// UNLESS explicitly kept, marked data-ec-blocking, or followed by a synchronous *-js-after inline block.
		if ( $isExcluded || $isAutoDeferred ) {
			if ( null !== $src && '' !== $src
				&& ! $explicitKeep
				&& ! $hasBlocking
				&& ! isset( $hasAfterSeqs[ $seq ] )
				&& in_array( $type, self::CLASSIC_JS_TYPES, true )
				&& ! isset( $parsed['attrs']['async'] )
				&& ! isset( $parsed['attrs']['defer'] )
			) {
				$parsed['attrs']['defer'] = array( 'name' => 'defer', 'value' => null );
				return SafeScanner::buildOpenTag( $parsed ) . $body . '</script>';
			}
			return $cleanFull;
		}

		// Rewrite IN-PLACE to <script type="text/ec-delay" ...> (ZERO <template>, ZERO <div>!).
		if ( 'module' === $type ) {
			$parsed['attrs']['data-ec-type'] = array( 'name' => 'data-ec-type', 'value' => 'module' );
		}
		$parsed['attrs']['type'] = array( 'name' => 'type', 'value' => 'text/ec-delay' );

		if ( null !== $src && '' !== $src ) {
			$parsed['attrs']['data-ec-src'] = array( 'name' => 'data-ec-src', 'value' => $src );
			unset( $parsed['attrs']['src'] );
		}

		$delayed++;
		return SafeScanner::buildOpenTag( $parsed ) . $body . '</script>';
	}

	private static function isConsentDefaultInline( string $body ): bool {
		return (bool) preg_match( '/gtag\s*\(\s*["\']consent["\']\s*,\s*["\']default["\']/i', $body );
	}

	/**
	 * Build the compact ATF visibility guard for Elementor `.elementor-invisible` elements
	 * under `js_mode='delay'` (zero external requests, safe on js_delay_timeout=0).
	 */
	private static function buildElementorInvisibleGuard(): string {
		return '<script id="ec-el-invis-rt" data-ec-keep>!function(){'
			. '"use strict";'
			. 'var d=document,w=window,io=null;'
			. 'function stop(){if(io){io.disconnect();io=null}}'
			. 'function vis(el){var r=el.getBoundingClientRect();return r.top<(w.innerHeight||d.documentElement.clientHeight||900)&&r.bottom>=0&&(r.width>0||r.height>0)}'
			. 'function chk(){'
			. 'if(w.elementorFrontend&&w.elementorFrontend.elementsHandler){stop();return}'
			. 'var ls=d.querySelectorAll(".elementor-invisible"),rem=0;'
			. 'for(var i=0;i<ls.length;i++){var el=ls[i];if(vis(el)){el.classList.remove("elementor-invisible");if(io)io.unobserve(el)}else rem++}'
			. 'if(!rem)stop()'
			. '}'
			. 'chk();'
			. 'if(w.requestAnimationFrame)w.requestAnimationFrame(chk);'
			. 'if(d.readyState==="loading")d.addEventListener("DOMContentLoaded",chk,{once:!0});'
			. 'w.addEventListener("load",chk,{once:!0});'
			. 'w.addEventListener("elementor/frontend/init",stop,{once:!0});'
			. 'if("IntersectionObserver" in w){'
			. 'var ls=d.querySelectorAll(".elementor-invisible");'
			. 'if(ls.length){'
			. 'io=new IntersectionObserver(function(es){'
			. 'if(w.elementorFrontend&&w.elementorFrontend.elementsHandler){stop();return}'
			. 'for(var i=0;i<es.length;i++){var e=es[i];if(e.isIntersecting&&(e.boundingClientRect.width>0||e.boundingClientRect.height>0)){e.target.classList.remove("elementor-invisible");if(io)io.unobserve(e.target)}}'
			. '},{rootMargin:"50px"});'
			. 'for(var j=0;j<ls.length;j++)io.observe(ls[j])'
			. '}'
			. '}'
			. '}();</script>';
	}

	/**
	 * Build the compact zero-eval delay scheduler runtime.
	 * Emits setTimeout ONLY when $timeout > 0 (fixes v1.3.3 setTimeout(e,0) bug!).
	 */
	private static function buildRuntime( int $timeout, bool $menuBootDeferred = false, bool $uiModalDeferred = false, bool $trpBootDeferred = false ): string {
		// Only schedule fallback timeout when strictly > 0 (default 12000ms; 0 = pure interaction).
		$timerJs       = ( $timeout > 0 ) ? ( 'var tm=setTimeout(go,' . $timeout . ');' ) : 'var tm=0;';
		$skipLiveMenu  = $menuBootDeferred ? 'if(t.closest(".mobile-toggle,.menu-toggle,#mobileToggleBtn")&&!t.closest(".elementor-widget"))return null;' : '';
		$skipLiveTrp   = $trpBootDeferred ? 'if(t.closest(".trp-shortcode-switcher__wrapper,.trp-shortcode-overlay,.trp-language-switcher,.trp-current-language-item__wrapper,.trp-ls-shortcode-current-language,.trp-shortcode-arrow")&&!t.closest(".elementor-widget"))return null;' : '';
		$skipLiveModal = $uiModalDeferred ? 'if(t.closest("[data-full],.egc-team-card,.fs-item,.egc-cert-item,.js-open-modal,a[href*=\'#contact\'],[class*=load-more]")&&!t.closest(".elementor-widget"))return null;' : '';

		return '<script id="ec-delay-rt" data-ec-keep>!function(){'
			. '"use strict";'
			. 'var d=document,w=window,run=0,done=0,rep=0,pc=null,pk=null,ph=null,mx=null,my=null,dcl=[],rs=[],ld=[],ps=[],pend=0,sawPend=0,mo=null,mc=0,pOl=null,pOrs=null,rst=null;'
			// Real-interaction capture & replay (never blocks native <details>/<summary>, already-defined [onclick], normal <a href="/page">, <button type="submit">, or .ec-facade).
			. 'function ndOc(el){var c=(el.getAttribute("onclick")||"").trim(),m=c.match(/^(?:return\s+)?(?:window\.)?([A-Za-z_$][\w$]*)\s*\(/);return!!(m&&typeof w[m[1]]!=="function")}'
			. 'function ic(t){if(t&&t.nodeType===3)t=t.parentElement;if(!t||!t.closest)return null;'
			. 'if(t.closest(".ec-facade,summary")||t.closest("[data-ec-live],.evot-switcher,.evot-lang-hint"))return null;'
			. $skipLiveMenu
			. $skipLiveTrp
			. $skipLiveModal
			. 'var oc=t.closest("[onclick]");if(oc)return ndOc(oc)?oc:null;'
			. 'var a=t.closest("a[href]");'
			. 'if(a){var h=(a.getAttribute("href")||"").trim();'
			. 'var tog=(h===""||h==="#"||h.indexOf("javascript:")===0)'
			. '||(a.matches&&a.matches("[aria-haspopup],[role=tab],.dropdown-toggle,.menu-toggle,.sub-menu-toggle,.ast-menu-toggle,.elementor-menu-toggle,.trp-ls-shortcode-disabled-language,[data-toggle],[data-bs-toggle],[data-wp-on--click],[data-elementor-open-lightbox],[data-lightbox],[data-fancybox],.js-open-modal"))'
			. '||!!a.closest(".trp-ls-shortcode-current-language,.trp-current-language-item__wrapper");'
			. 'return tog?a:null}'
			. 'if(t.closest(".faq-trigger,[class*=faq-trigger],[class*=accordion-trigger],[id*=slider] button,[class*=slider] button,.next-btn,.prev-btn,[data-evg-add-file]")&&!t.closest(".elementor-widget"))return null;'
			. 'var e=t.closest("button,[role=button],[role=tab],.menu-toggle,.sub-menu-toggle,.ast-menu-toggle,.elementor-menu-toggle,.wp-block-navigation__responsive-container-open,.wp-block-navigation-submenu__toggle,.dropdown-toggle,.elementor-tab-title,[data-wp-on--click],[aria-haspopup],[aria-expanded],[aria-controls],[data-toggle],[data-bs-toggle],[data-full],[data-lightbox],[data-fancybox],[data-elementor-open-lightbox],.js-open-modal,.trp-shortcode-arrow,.trp-current-language-item__wrapper,.trp-ls-shortcode-current-language,.trp-ls-shortcode-disabled-language,.trp-shortcode-switcher__wrapper,.trp-shortcode-overlay,.trp-language-switcher,a[href=\'#\'],a[href=\'\'],a[href^=\'javascript:\']");'
			. 'if(!e)return null;'
			. 'if(e.tagName==="BUTTON"){var bt=(e.getAttribute("type")||"").toLowerCase();if(bt==="submit"||(!bt&&e.form))return null}'
			. 'if((e.tagName==="INPUT"&&(e.type||"").toLowerCase()!=="button")||e.tagName==="TEXTAREA"||e.tagName==="SELECT")return null;'
			. 'return e}'
			. 'function onC(ev){if(done||rep||ev.defaultPrevented)return;var e=ic(ev.target);if(!e)return;ev.preventDefault();ev.stopImmediatePropagation();pc={e:e,orig:ev.target,id:e.id||"",t:Date.now()};pk=null;ph=null;go()}'
			. 'function onK(ev){if(done||rep||ev.defaultPrevented)return;if(ev.ctrlKey||ev.metaKey||ev.altKey)return;var k=ev.key;if(k!=="Enter"&&k!==" "&&k!=="Spacebar")return;var e=ic(ev.target);if(!e)return;ev.preventDefault();ev.stopImmediatePropagation();pk={e:e,orig:ev.target,id:e.id||"",key:k,code:ev.code||"",kc:ev.keyCode||(k==="Enter"?13:32),t:Date.now()};pc=null;ph=null;go()}'
			. 'function onH(ev){if(done||rep||pc||pk)return;var t=ev.target;if(t&&t.nodeType===3)t=t.parentElement;if(!t||!t.closest)return;var h=ic(t)||t.closest(".menu-item-has-children,.elementor-item");if(!h)return;ph={e:h,orig:t,id:h.id||"",t:Date.now()};go()}'
			. 'function onHO(ev){if(!ph||done||rep)return;if(ph.e&&(!ev.relatedTarget||!ph.e.contains(ev.relatedTarget)))ph=null}'
			. 'function rm(){d.removeEventListener("click",onC,!0);d.removeEventListener("keydown",onK,!0);d.removeEventListener("pointerover",onH,!0);d.removeEventListener("pointerout",onHO,!0)}'
			. 'd.addEventListener("click",onC,!0);d.addEventListener("keydown",onK,!0);d.addEventListener("pointerover",onH,{capture:!0,passive:!0});d.addEventListener("pointerout",onHO,{capture:!0,passive:!0});'
			. 'function isFnL(fn){return typeof fn==="function"||(fn&&typeof fn==="object"&&typeof fn.handleEvent==="function")}'
			. 'function callL(it,ev){if(it.o&&typeof it.o==="object"&&it.o.signal&&it.o.signal.aborted)return;if(typeof it.fn==="function")it.fn.call(it.ctx,ev);else it.fn.handleEvent(ev)}'
			// Trigger loader: parallel preload (modulepreload + crossorigin/integrity/referrerpolicy aware) + dynamic chunk MO + sequential/module execution + scoped DOMContentLoaded/readystatechange/load/pageshow replay (never re-dispatches globally to already-executed non-delayed scripts).
			. 'function go(){if(run)return;run=1;if(tm)clearTimeout(tm);'
			. 'd.removeEventListener("focusin",onF,!0);w.removeEventListener("mousemove",onM);w.removeEventListener("scroll",onS);'
			. 'for(var i=0;i<ev.length;i++)w.removeEventListener(ev[i],go);'
			. 'if(io)io.disconnect();'
			. 'if(w.MutationObserver){try{mo=new MutationObserver(function(ms){for(var i=0;i<ms.length;i++){var ad=ms[i].addedNodes;for(var j=0;j<ad.length;j++){var n=ad[j];if(n&&n.nodeType===1&&n.tagName==="SCRIPT"&&n.src&&!n._ec){var u="";try{u=new URL(n.src,w.location.href).origin}catch(_){}if(u===w.location.origin){pend++;sawPend=1;(function(sc){var dn=function(){if(!sc._ed){sc._ed=1;if(pend>0)pend--}};sc.addEventListener("load",dn,{once:!0});sc.addEventListener("error",dn,{once:!0});setTimeout(dn,4000)})(n)}}}}});mo.observe(d.documentElement,{childList:!0,subtree:!0})}catch(_){}}'
			. 'var q=[].slice.call(d.querySelectorAll(\'script[type="text/ec-delay"]\'));'
			. 'if(!q.length){fin();return}'
			// Parallel network preload for all delayed external scripts (preserving crossorigin, integrity, referrerpolicy).
			. 'for(var p=0;p<q.length;p++){var qn=q[p],u=qn.getAttribute("data-ec-src");if(u){var l=d.createElement("link");if(qn.getAttribute("data-ec-type")==="module"){l.rel="modulepreload"}else{l.rel="preload";l.as="script"}var co=qn.getAttribute("crossorigin");if(co!==null)l.setAttribute("crossorigin",co);var ig=qn.getAttribute("integrity");if(ig)l.setAttribute("integrity",ig);var rp=qn.getAttribute("referrerpolicy");if(rp)l.setAttribute("referrerpolicy",rp);l.href=u;d.head.appendChild(l)}}'
			// Temporarily intercept lifecycle registrations ONLY for delayed scripts executing inside step() (never re-fires already-executed non-delayed listeners).
			. 'pOl=w.onload;pOrs=d.onreadystatechange;'
			. 'var dAdd=d.addEventListener,wAdd=w.addEventListener;'
			. 'rst=function(){d.addEventListener=dAdd;w.addEventListener=wAdd};'
			. 'd.addEventListener=function(t,fn,o){if(t==="DOMContentLoaded"&&isFnL(fn)){dcl.push({ctx:d,fn:fn,o:o});return}if(t==="readystatechange"&&isFnL(fn)){rs.push({ctx:d,fn:fn,o:o});return}return dAdd.call(d,t,fn,o)};'
			. 'w.addEventListener=function(t,fn,o){if(t==="DOMContentLoaded"&&isFnL(fn)){dcl.push({ctx:w,fn:fn,o:o});return}if(t==="load"&&isFnL(fn)){ld.push({ctx:w,fn:fn,o:o});return}if(t==="pageshow"&&isFnL(fn)){ps.push({ctx:w,fn:fn,o:o});return}return wAdd.call(w,t,fn,o)};'
			. 'var idx=0;'
			. 'function mk(o){var s=d.createElement("script"),as=o.attributes;s._ec=1;for(var k=0;k<as.length;k++){var n=as[k].name;if(n!=="type"&&n!=="data-ec-src"&&n!=="data-ec-type"&&n!=="defer"&&n!=="nonce")s.setAttribute(n,as[k].value)}if(o.nonce)s.nonce=o.nonce;var ot=o.getAttribute("data-ec-type");if(ot)s.type=ot;return s}'
			. 'function step(){if(idx>=q.length){fin();return}'
			. 'var o=q[idx++];if(!o||!o.isConnected){step();return}'
			. 'var s=mk(o),ot=o.getAttribute("data-ec-type"),src=o.getAttribute("data-ec-src"),isA=o.hasAttribute("async");'
			. 'if(src&&isA){s.async=!0;s.src=src;try{o.replaceWith(s)}catch(_){}step()}'
			. 'else if(src&&ot==="module"){var ms=[{o:o,s:s,u:src}];while(idx<q.length){var nq=q[idx];if(nq&&nq.isConnected&&nq.getAttribute("data-ec-src")&&nq.getAttribute("data-ec-type")==="module"&&!nq.hasAttribute("async")){idx++;ms.push({o:nq,s:mk(nq),u:nq.getAttribute("data-ec-src")})}else break}var rem=ms.length,adv=0,st=0,nx=function(){if(adv)return;adv=1;if(st)clearTimeout(st);step()};st=setTimeout(nx,8000);for(var m2=0;m2<ms.length;m2++){(function(it){var dn=0,ok=function(){if(dn)return;dn=1;if(--rem<=0)nx()};it.s.onload=it.s.onerror=ok;it.s.src=it.u;try{it.o.replaceWith(it.s)}catch(_){ok()}})(ms[m2])}}'
			. 'else if(src){s.async=!1;var adv=0,st=0,nx=function(){if(adv)return;adv=1;if(st)clearTimeout(st);step()};st=setTimeout(nx,8000);s.onload=s.onerror=nx;s.src=src;try{o.replaceWith(s)}catch(_){nx()}}'
			. 'else if(ot==="module"){var txt=o.textContent||"",runM=function(tg,cd){var mid=++mc,fr=0,st=0;w.__ecMD=w.__ecMD||{};var dm=function(){if(fr)return;fr=1;if(st)clearTimeout(st);if(w.__ecMD)delete w.__ecMD[mid];step()};w.__ecMD[mid]=dm;st=setTimeout(dm,4000);var s2=mk(o);s2.type="module";s2.onerror=dm;s2.text=cd+"\n;window.__ecMD&&window.__ecMD["+mid+"]&&window.__ecMD["+mid+"]();";try{tg.replaceWith(s2)}catch(_){dm()}};if(w.Blob&&w.URL&&URL.createObjectURL&&!/\b(?:import|export)\b[\s\S]*?\bfrom\b|\bimport\s*[\'"]|\bimport\s*\(|\bimport\.meta\b/.test(txt)){try{var bu=URL.createObjectURL(new Blob([txt],{type:"text/javascript"})),adv=0,st=0,nx=function(){if(adv)return;adv=1;if(st)clearTimeout(st);try{URL.revokeObjectURL(bu)}catch(_){}step()};st=setTimeout(nx,8000);s.onload=nx;s.onerror=function(){if(adv)return;adv=1;if(st)clearTimeout(st);try{URL.revokeObjectURL(bu)}catch(_){}runM(s,txt)};s.src=bu;o.replaceWith(s);return}catch(_){}}runM(o,txt)}'
			. 'else{s.async=!1;s.text=o.textContent||"";try{o.replaceWith(s)}catch(_){}step()}}'
			. 'step()}'
			// Replay ONLY captured lifecycle listeners registered by delayed scripts (incl. load/pageshow chained inside DOMContentLoaded) + pending first interaction.
			. 'function fin(){'
			. 'var rec0=pc||pk||ph,elRdy=0,elWt="",elHk=0;'
			. 'function hookEl(){if(elHk)return;var r=pc||pk||ph||rec0;try{var wg=r&&r.e&&r.e.closest?r.e.closest(".elementor-widget[data-widget_type]"):null;if(wg){elWt=wg.getAttribute("data-widget_type")||"";if(elWt&&w.elementorFrontend&&w.elementorFrontend.hooks&&w.elementorFrontend.hooks.addAction){elHk=1;w.elementorFrontend.hooks.addAction("frontend/element_handler_ready/"+elWt,function(){elRdy=1})}}}catch(_){}}'
			. 'hookEl();'
			. 'try{'
			. 'var i,e1=new Event("DOMContentLoaded",{bubbles:!0});'
			. 'for(i=0;i<dcl.length&&i<200;i++)try{callL(dcl[i],e1)}catch(_){}'
			. 'var er=new Event("readystatechange");'
			. 'for(i=0;i<rs.length&&i<200;i++)try{callL(rs[i],er)}catch(_){}'
			. 'if(typeof d.onreadystatechange==="function"&&d.onreadystatechange!==pOrs)try{d.onreadystatechange.call(d,er)}catch(_){}'
			. 'var e2=new Event("load");'
			. 'for(i=0;i<ld.length&&i<200;i++)try{callL(ld[i],e2)}catch(_){}'
			. 'if(typeof w.onload==="function"&&w.onload!==pOl)try{w.onload.call(w,e2)}catch(_){}'
			. 'var ep=w.PageTransitionEvent?new PageTransitionEvent("pageshow",{persisted:!1}):new Event("pageshow");'
			. 'for(i=0;i<ps.length&&i<200;i++)try{callL(ps[i],ep)}catch(_){}'
			. '}finally{if(rst){rst();rst=null}}'
			. 'if(!pc&&!pk&&!ph){done=1;rm();if(mo){mo.disconnect();mo=null}return}'
			. 'hookEl();'
			. 'var iw=d.querySelectorAll("[data-wp-interactive]").length,wt=iw?Math.min(20,iw*2+2):0,t0=Date.now();'
			. 'function rpl(){if(wt>0){wt--;setTimeout(rpl,0);return}if(pend>0&&Date.now()-t0<2500){setTimeout(rpl,20);return}'
			. 'if(elWt&&!elRdy&&Date.now()-t0<(sawPend?2500:400)){var eh=w.elementorFrontend&&w.elementorFrontend.elementsHandler&&w.elementorFrontend.elementsHandler.elementsHandlers;if(eh&&eh[elWt]){setTimeout(rpl,20);return}}'
			. 'if(mo){mo.disconnect();mo=null}'
			. 'setTimeout(function(){done=1;rm();'
			. 'var rec=pc||pk||ph,kind=pc?"c":(pk?"k":(ph?"h":""));pc=null;pk=null;ph=null;'
			. 'if(!rec)return;'
			. 'var age=Date.now()-rec.t;if(!(age<10000))return;'
			. 'var tgt=(rec.orig&&rec.orig.isConnected)?rec.orig:(rec.e&&rec.e.isConnected?rec.e:(rec.id?d.getElementById(rec.id):null));'
			. 'if(!tgt||!tgt.isConnected)return;rep=1;'
			. 'try{if(kind==="c"){var me={bubbles:!0,cancelable:!0,composed:!0,view:w};'
			. 'try{if(w.PointerEvent)tgt.dispatchEvent(new PointerEvent("pointerdown",me))}catch(_){}'
			. 'try{tgt.dispatchEvent(new MouseEvent("mousedown",me))}catch(_){}'
			. 'try{if(w.PointerEvent)tgt.dispatchEvent(new PointerEvent("pointerup",me))}catch(_){}'
			. 'try{tgt.dispatchEvent(new MouseEvent("mouseup",me))}catch(_){}'
			. 'if(typeof tgt.click==="function")tgt.click();else tgt.dispatchEvent(new MouseEvent("click",me))}'
			. 'else if(kind==="k"){var ke=new KeyboardEvent("keydown",{key:rec.key,code:rec.code,keyCode:rec.kc,which:rec.kc,bubbles:!0,cancelable:!0,composed:!0});'
			. 'var ok=tgt.dispatchEvent(ke),act=(tgt.tagName==="BUTTON"||tgt.tagName==="A")?tgt:(rec.e&&rec.e.isConnected?rec.e:null);if(ok&&act&&(act.tagName==="BUTTON"||(act.tagName==="A"&&rec.key==="Enter"))){if(typeof act.click==="function")act.click();else act.dispatchEvent(new MouseEvent("click",{bubbles:!0,cancelable:!0,composed:!0,view:w}))}}'
			. 'else if(kind==="h"){var hv={bubbles:!0,cancelable:!0,composed:!0,view:w};'
			. 'try{if(w.PointerEvent)tgt.dispatchEvent(new PointerEvent("pointerover",hv))}catch(_){}'
			. 'try{tgt.dispatchEvent(new MouseEvent("mouseover",hv))}catch(_){}'
			. 'var ch=[],cur=tgt;while(cur&&cur.nodeType===1){ch.unshift(cur);if(cur===rec.e)break;cur=cur.parentElement}'
			. 'for(var ci=0;ci<ch.length;ci++){try{if(w.PointerEvent)ch[ci].dispatchEvent(new PointerEvent("pointerenter",{bubbles:!1,composed:!1,view:w}))}catch(_){}try{ch[ci].dispatchEvent(new MouseEvent("mouseenter",{bubbles:!1,composed:!1,view:w}))}catch(_){}}}}catch(_){}'
			. 'rep=0},0)}'
			. 'var rf=0,runRpl=function(){if(rf)return;rf=1;rpl()};'
			. 'setTimeout(function(){setTimeout(function(){if(w.requestAnimationFrame)w.requestAnimationFrame(runRpl);setTimeout(runRpl,50)},0)},0)}'
			// Real-interaction triggers + >15px mousemove guard + >40px passive scroll wake + form focusin + post-scroll 300px IO for captchas.
			. 'var ev=["pointerdown","keydown","touchstart","wheel"];'
			. 'for(var j=0;j<ev.length;j++)w.addEventListener(ev[j],go,{once:!0,passive:!0});'
			. 'function onM(e){if(mx===null){mx=e.clientX;my=e.clientY;return}if(Math.abs(e.clientX-mx)+Math.abs(e.clientY-my)>15)go()}'
			. 'w.addEventListener("mousemove",onM,{passive:!0});'
			. 'function onS(){if((w.scrollY||w.pageYOffset||0)>40)go()}'
			. 'w.addEventListener("scroll",onS,{passive:!0});'
			. 'function onF(e){if(e.target&&e.target.closest&&e.target.closest("form,input,textarea,select"))go()}'
			. 'd.addEventListener("focusin",onF,!0);'
			. 'var io=null;'
			. 'if("IntersectionObserver" in w){var fs=d.querySelectorAll("form,.cf-turnstile,.g-recaptcha");'
			. 'if(fs.length){io=new IntersectionObserver(function(es){if(w.scrollY<=40)return;for(var k=0;k<es.length;k++)if(es[k].isIntersecting){go();break}},{rootMargin:"300px"});'
			. 'for(var m=0;m<fs.length;m++)io.observe(fs[m])}}'
			. $timerJs
			. '}();</script>';
	}
}
