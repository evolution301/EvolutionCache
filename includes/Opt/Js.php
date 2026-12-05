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

	public static function process( string $html, array $sett ): string {
		$mode = (string) ( $sett['js_mode'] ?? 'delay' );
		if ( 'off' === $mode || false === stripos( $html, '<script' ) ) {
			return $html;
		}

		$delayExcludes = array_map( 'strtolower', Options::parseLines( (string) ( $sett['js_delay_exclude'] ?? '' ) ) );
		$timeout       = isset( $sett['js_delay_timeout'] ) ? (int) $sett['js_delay_timeout'] : 12000;

		// Pass 1 (delay mode): ALWAYS discover WP handles of excluded / data-ec-keep external scripts
		// (even when js_delay_exclude is empty!) so paired inline blocks stay un-delayed, detect
		// synchronous *-js-after inline dependents so their owner external script isn't degraded to defer,
		// and identify dependency-safe lightweight jQuery-free TRP/menu boot scripts eligible for defer.
		$pairedInlineIds  = array();
		$hasAfterOwners   = array();
		$autoDeferKeys    = array();
		$onclickFns       = array();
		$menuBootDeferred = false;
		$uiModalDeferred  = false;
		if ( 'delay' === $mode ) {
			$pairInfo         = self::analyzeScriptPlan( $html, $delayExcludes );
			$pairedInlineIds  = $pairInfo['paired'];
			$hasAfterOwners   = $pairInfo['has_after'];
			$autoDeferKeys    = $pairInfo['auto_defer'];
			$onclickFns       = $pairInfo['onclick_fns'];
			$menuBootDeferred = ! empty( $pairInfo['menu_deferred'] );
			$uiModalDeferred  = ! empty( $pairInfo['modal_deferred'] );
		}

		$delayed = 0;

		// Pass 2: Safe deterministic <script> rewriting (shields comments, <noscript>, <template>, <textarea>, <pre>, <svg>).
		$html = SafeScanner::replaceTagBlocks(
			$html,
			'script',
			function ( string $openTag, string $body, string $full ) use ( $mode, $delayExcludes, $pairedInlineIds, $hasAfterOwners, $autoDeferKeys, $onclickFns, &$delayed ) {
				return self::rewriteScript( $openTag, $body, $full, $mode, $delayExcludes, $pairedInlineIds, $hasAfterOwners, $autoDeferKeys, $onclickFns, $delayed );
			},
			array( 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' ),
			false
		);

		// Pass 3: Inject compact high-compatibility delay runtime (+ ATF .elementor-invisible guard when needed) before final </body>.
		if ( 'delay' === $mode && $delayed > 0 ) {
			$runtime = self::buildRuntime( $timeout, $menuBootDeferred, $uiModalDeferred );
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
	 *  1) Pair WP inline *-js-extra / *-js-before / *-js-after blocks with excluded owners.
	 *  2) Detect synchronous *-js-after dependents for any external script.
	 *  3) Inventory whether jQuery or Elementor frontend is delayed on the page.
	 *  4) Select lightweight, dependency-safe, jQuery-free TRP/header-menu boot scripts for `defer` promotion.
	 *
	 * @param array<int,string> $delayExcludes
	 * @return array{paired:array<string,bool>,has_after:array<string,bool>,auto_defer:array<string,bool>,onclick_fns:array<string,bool>}
	 */
	private static function analyzeScriptPlan( string $html, array $delayExcludes ): array {
		$paired           = array();
		$afterToOwner     = array();
		$inlineBodiesById = array();
		$externalScripts  = array();
		$jqueryDelayed    = false;
		$elementorDelayed = false;
		$hasWpcf7Form     = ( false !== stripos( $html, 'wpcf7-form' ) );
		$onclickFns       = self::extractOnclickFunctionNames( $html );

		SafeScanner::replaceTagBlocks(
			$html,
			'script',
			function ( string $openTag, string $body, string $full ) use (
				$delayExcludes,
				$hasWpcf7Form,
				&$afterToOwner,
				&$inlineBodiesById,
				&$externalScripts,
				&$jqueryDelayed,
				&$elementorDelayed
			) {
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

				if ( '' === $src ) {
					if ( '' !== $id ) {
						$inlineBodiesById[ $id ] = $body;
					}
					return $full;
				}

				$explicitKeep = isset( $parsed['attrs']['data-ec-keep'] )
					|| isset( $parsed['attrs']['data-feathercache-keep'] )
					|| 0 === strpos( $id, 'ec-' )
					|| 'feathercache-delay' === $id;

				$hasBlocking = self::hasEcosystemNoDefer( $parsed['attrs'] );
				$isExcluded  = $explicitKeep || self::hasEcosystemNoDelay( $parsed['attrs'] );
				if ( ! $isExcluded && $hasWpcf7Form && ( 'wp-hooks-js' === $id || 'wp-i18n-js' === $id ) ) {
					$isExcluded = true;
				}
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
						$afterToOwner[ $base . '-js-after' ] = $id;
						$afterToOwner[ $id . '-after' ]      = $id;
					}
				}

				$externalScripts[] = array(
					'id'           => $id,
					'src'          => $src,
					'srcLower'     => $srcLower,
					'type'         => $type,
					'hasAsync'     => isset( $parsed['attrs']['async'] ),
					'hasDefer'     => isset( $parsed['attrs']['defer'] ),
					'hasBlocking'  => $hasBlocking,
					'explicitKeep' => $explicitKeep,
					'isExcluded'   => $isExcluded,
				);

				return $full;
			},
			array( 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' ),
			false
		);

		$hasAfter = array();
		foreach ( $afterToOwner as $afterId => $ownerId ) {
			if ( isset( $inlineBodiesById[ $afterId ] ) ) {
				$hasAfter[ $ownerId ] = true;
			}
		}
		// Keep wp-hooks-js synchronous ahead of wp-i18n-js when CF7 requires wp.i18n (prevents defer/sync inversion).
		if ( $hasWpcf7Form ) {
			$hasAfter['wp-hooks-js'] = true;
			$hasAfter['wp-i18n-js']  = true;
		}

		$autoDefer        = array();
		$menuBootDeferred = false;
		$uiModalDeferred  = false;
		$depRegex         = '/\b(?:jQuery|elementorFrontend|elementorModules|EvgSwiper)\b|\$\s*\(|\$\./';
		$homeHost  = function_exists( 'home_url' ) && function_exists( 'wp_parse_url' )
			? strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) )
			: '';

		foreach ( $externalScripts as $sc ) {
			$id    = $sc['id'];
			$token = $id . ' ' . $sc['srcLower'];
			if ( $sc['isExcluded'] ) {
				if ( preg_match( '/(?:lightbox|modal|popup|dialog|gallery|preview-ui|load-more)/i', $token ) ) {
					$uiModalDeferred = true;
				}
				if ( '' !== $id ) {
					$base = preg_replace( '/-js$/', '', $id );
					if ( is_string( $base ) && '' !== $base ) {
						$paired[ $base . '-js-extra' ]  = true;
						$paired[ $base . '-js-before' ] = true;
						$paired[ $base . '-js-after' ]  = true;
						$paired[ $id . '-extra' ]       = true;
						$paired[ $id . '-before' ]      = true;
						$paired[ $id . '-after' ]       = true;
					}
				}
				continue;
			}

			if ( $sc['hasAsync'] || $sc['hasBlocking'] || ! in_array( $sc['type'], self::CLASSIC_JS_TYPES, true ) ) {
				continue;
			}
			if ( '' !== $id && isset( $hasAfter[ $id ] ) ) {
				continue;
			}

			if ( preg_match( '/(?:^|[\/_-])(?:jquery|elementor-frontend|elementor-pro-frontend|elementor-waypoints|swiper|gtag|gtm|analytics|fbevents|clarity|turnstile|recaptcha|hotjar|lintrk|ttq)(?:[._-]|$|\?)/i', $token ) ) {
				continue;
			}
			if ( ! preg_match( '/(?:^|[\/_-])(?:trp-clickable(?:-[a-z0-9_-]+)?|trp-language-switcher|trp-switcher|hello-frontend|hello-theme-frontend|astra-theme-js|generate-menu|kadence-navigation|nav-menu|menu-toggle|header-menu|site-header-boot|header-boot|site-header|faq-accordion|accordion|lightbox|modal|popup|dialog|drawer|gallery|slider|carousel|tabs|preview-ui|load-more|posts-grid|back-top|hero-lcp|whatsapp-widget)(?:[._\-\s]|$|\?)/i', $token ) ) {
				continue;
			}

			$pairedIds = array();
			if ( '' !== $id ) {
				$base = preg_replace( '/-js$/', '', $id );
				if ( is_string( $base ) && '' !== $base ) {
					$pairedIds = array(
						$base . '-js-extra',
						$base . '-js-before',
						$id . '-extra',
						$id . '-before',
					);
				}
			}

			$pairedUnsafe = false;
			foreach ( $pairedIds as $pid ) {
				if ( isset( $inlineBodiesById[ $pid ] ) && preg_match( $depRegex, $inlineBodiesById[ $pid ] ) ) {
					$pairedUnsafe = true;
					break;
				}
			}
			if ( $pairedUnsafe ) {
				continue;
			}

			$localPath = class_exists( '\\FeatherCache\\CacheStore' ) ? CacheStore::urlToPath( $sc['src'] ) : null;
			if ( null !== $localPath && is_file( $localPath ) && is_readable( $localPath ) ) {
				$size = @filesize( $localPath );
				if ( false === $size || $size <= 0 || $size > 32768 ) {
					continue;
				}
				$code = @file_get_contents( $localPath );
				if ( ! is_string( $code ) || preg_match( $depRegex, $code ) ) {
					continue;
				}
			} else {
				// Non-local or virtual/stealth URL: never promote 3rd-party hosts; allow already-defer'd
				// lightweight UI handles even when jQuery/Elementor are delayed on the same page.
				$srcHost = '';
				if ( 0 !== strpos( $sc['src'], '/' ) || 0 === strpos( $sc['src'], '//' ) ) {
					$parsedSrc = function_exists( 'wp_parse_url' ) ? wp_parse_url( ( 0 === strpos( $sc['src'], '//' ) ? 'https:' . $sc['src'] : $sc['src'] ) ) : parse_url( $sc['src'] );
					$srcHost   = is_array( $parsedSrc ) && isset( $parsedSrc['host'] ) ? strtolower( (string) $parsedSrc['host'] ) : '';
				}
				if ( '' !== $srcHost && ( '' === $homeHost || $srcHost !== $homeHost ) ) {
					continue;
				}
				if ( ( $jqueryDelayed || $elementorDelayed ) && empty( $sc['hasDefer'] ) ) {
					continue;
				}
			}

			if ( '' !== $id ) {
				$autoDefer[ 'id:' . $id ] = true;
			} else {
				$autoDefer[ 'src:' . $sc['srcLower'] ] = true;
			}
			if ( preg_match( '/(?:hello-frontend|hello-theme-frontend|astra-theme-js|generate-menu|kadence-navigation|nav-menu|menu-toggle|header-menu|site-header-boot|header-boot)/i', $token ) ) {
				$menuBootDeferred = true;
			}
			if ( preg_match( '/(?:lightbox|modal|popup|dialog|gallery|preview-ui|load-more)/i', $token ) ) {
				$uiModalDeferred = true;
			}
			foreach ( $pairedIds as $pid ) {
				$paired[ $pid ] = true;
			}
		}

		return array(
			'paired'         => $paired,
			'has_after'      => $hasAfter,
			'auto_defer'     => $autoDefer,
			'onclick_fns'    => $onclickFns,
			'menu_deferred'  => $menuBootDeferred,
			'modal_deferred' => $uiModalDeferred,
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
		if ( preg_match( '/\b(?:jQuery|elementorFrontend|elementorModules|Swiper|EvgSwiper|wpcf7|wc_|woocommerce)\b|\$\s*\(|\$\.|createElement\s*\(\s*["\']script["\']/i', $body ) ) {
			return false;
		}
		// 1) Defines any function called by an [onclick="..."] attribute on this page (safe even if comments/click-callbacks mention window.gtag/fbq).
		if ( ! empty( $onclickFns ) ) {
			foreach ( $onclickFns as $fn => $_ ) {
				$q = preg_quote( $fn, '/' );
				if ( preg_match( '/(?:\bfunction\s+' . $q . '\b|(?:window\s*\.\s*|\b)' . $q . '\s*=\s*(?:function\b|\([^)]*\)\s*=>|[A-Za-z_$][A-Za-z0-9_$]*\s*=>)|window\s*\[\s*["\']' . $q . '["\']\s*\]\s*=)/', $body ) ) {
					return true;
				}
			}
		}
		// Block pure analytics/tracker/captcha/network-ping inline blocks from rule (2).
		if ( preg_match( '/\b(?:gtag|dataLayer|fbq|ttq|clarity|_hmt|lintrk|grecaptcha|turnstile|XMLHttpRequest|sendBeacon)\b/i', $body ) ) {
			return false;
		}
		// 2) Tiny (<=16KB) pure-DOM interactive UI widget script (FAQ/accordion/lightbox/modal/slider/carousel/gallery/grid-hover/tabs/file-slot).
		if ( $len <= 16384
			&& preg_match( '/\b(?:addEventListener|onclick)\b/', $body )
			&& preg_match( '/(?:faq|accordion|lightbox|modal|popup|dialog|drawer|slider|carousel|gallery|luxury-grid|ix-stage|proj-grid|load-more|team-card|partners-track|marquee|data-evg-add-file|aria-expanded)/i', $body ) ) {
			return true;
		}
		return false;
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
		string $mode,
		array $delayExcludes,
		array $pairedInlineIds,
		array $hasAfterOwners,
		array $autoDeferKeys,
		array $onclickFns,
		int &$delayed
	): string {
		$parsed = SafeScanner::parseOpenTag( $openTag );
		if ( 'script' !== $parsed['tag'] ) {
			return $full;
		}

		// Skip <script nomodule> completely: modern browsers never execute it or fire onload/onerror
		// (delaying it would permanently deadlock step() in every modern browser).
		if ( isset( $parsed['attrs']['nomodule'] ) ) {
			return $full;
		}

		// Extract normalized MIME type (strip charset/parameters if present).
		$rawType = isset( $parsed['attrs']['type']['value'] ) ? strtolower( trim( (string) $parsed['attrs']['type']['value'] ) ) : '';
		$type    = ( false !== strpos( $rawType, ';' ) ) ? trim( (string) strtok( $rawType, ';' ) ) : $rawType;

		// Never touch non-JS blocks (application/ld+json, speculationrules, importmap, text/template, already text/ec-delay).
		if ( ! in_array( $type, self::JS_TYPES, true ) ) {
			return $full;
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
			return $full;
		}

		// Delay mode.
		if ( null === $src && '' === trim( $body ) ) {
			return $full; // Empty inline tag.
		}

		$isExcluded = $explicitKeep || self::hasEcosystemNoDelay( $parsed['attrs'] );

		// Always keep synchronous Google Consent Mode default initialization (prevents GDPR race),
		// CF7 core wp-hooks / wp-i18n primitives (when paired), and zero-dependency [onclick]/FAQ inline UI scripts.
		if ( ! $isExcluded && null === $src && self::isConsentDefaultInline( $body ) ) {
			$isExcluded = true;
		}
		if ( ! $isExcluded && null !== $src && ( 'wp-hooks-js' === $id || 'wp-i18n-js' === $id ) && isset( $hasAfterOwners[ $id ] ) && isset( $pairedInlineIds['wp-i18n-js-after'] ) ) {
			$isExcluded = true;
		}
		if ( ! $isExcluded && null === $src && 'module' !== $type && self::isZeroDepInteractiveInline( $body, $onclickFns ) ) {
			$isExcluded = true;
		}

		// Keep WP inline localization data blocks paired with excluded external scripts.
		if ( ! $isExcluded && null === $src && '' !== $id && isset( $pairedInlineIds[ $id ] ) ) {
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
			&& ! isset( $hasAfterOwners[ $id ] )
			&& ( '' !== $id ? isset( $autoDeferKeys[ 'id:' . $id ] ) : isset( $autoDeferKeys[ 'src:' . strtolower( $src ) ] ) );

		// Excluded or auto-deferred scripts: external classic scripts degrade cleanly to `defer`
		// UNLESS explicitly kept, marked data-ec-blocking, or followed by a synchronous *-js-after inline block.
		if ( $isExcluded || $isAutoDeferred ) {
			if ( null !== $src && '' !== $src
				&& ! $explicitKeep
				&& ! $hasBlocking
				&& ! isset( $hasAfterOwners[ $id ] )
				&& in_array( $type, self::CLASSIC_JS_TYPES, true )
				&& ! isset( $parsed['attrs']['async'] )
				&& ! isset( $parsed['attrs']['defer'] )
			) {
				$parsed['attrs']['defer'] = array( 'name' => 'defer', 'value' => null );
				return SafeScanner::buildOpenTag( $parsed ) . $body . '</script>';
			}
			return $full;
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
	private static function buildRuntime( int $timeout, bool $menuBootDeferred = false, bool $uiModalDeferred = false ): string {
		// Only schedule fallback timeout when strictly > 0 (default 12000ms; 0 = pure interaction).
		$timerJs       = ( $timeout > 0 ) ? ( 'var tm=setTimeout(go,' . $timeout . ');' ) : 'var tm=0;';
		$skipLiveMenu  = $menuBootDeferred ? 'if(t.closest(".mobile-toggle,.menu-toggle,#mobileToggleBtn")&&!t.closest(".elementor-widget"))return null;' : '';
		$skipLiveModal = $uiModalDeferred ? 'if(t.closest("[data-full],.egc-team-card,.fs-item,.egc-cert-item,.js-open-modal,a[href*=\'#contact\'],[class*=load-more]")&&!t.closest(".elementor-widget"))return null;' : '';

		return '<script id="ec-delay-rt" data-ec-keep>!function(){'
			. '"use strict";'
			. 'var d=document,w=window,run=0,done=0,rep=0,pc=null,pk=null,ph=null,mx=null,my=null,dcl=[],ld=[],pend=0,sawPend=0,mo=null,mc=0;'
			// Real-interaction capture & replay (never blocks native <details>/<summary>, already-defined [onclick], normal <a href="/page">, <button type="submit">, or .ec-facade).
			. 'function ndOc(el){var c=(el.getAttribute("onclick")||"").trim(),m=c.match(/^(?:return\s+)?(?:window\.)?([A-Za-z_$][\w$]*)\s*\(/);return!!(m&&typeof w[m[1]]!=="function")}'
			. 'function ic(t){if(t&&t.nodeType===3)t=t.parentElement;if(!t||!t.closest)return null;'
			. 'if(t.closest(".ec-facade,summary"))return null;'
			. $skipLiveMenu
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
			. 'function onC(ev){if(done||rep)return;var e=ic(ev.target);if(!e)return;ev.preventDefault();ev.stopImmediatePropagation();pc={e:e,orig:ev.target,id:e.id||"",t:Date.now()};pk=null;ph=null;go()}'
			. 'function onK(ev){if(done||rep)return;if(ev.ctrlKey||ev.metaKey||ev.altKey)return;var k=ev.key;if(k!=="Enter"&&k!==" "&&k!=="Spacebar")return;var e=ic(ev.target);if(!e)return;ev.preventDefault();ev.stopImmediatePropagation();pk={e:e,orig:ev.target,id:e.id||"",key:k,code:ev.code||"",kc:ev.keyCode||(k==="Enter"?13:32),t:Date.now()};pc=null;ph=null;go()}'
			. 'function onH(ev){if(done||rep||pc||pk)return;var t=ev.target;if(t&&t.nodeType===3)t=t.parentElement;if(!t||!t.closest)return;var h=ic(t)||t.closest(".menu-item-has-children,.elementor-item");if(!h)return;ph={e:h,orig:t,id:h.id||"",t:Date.now()};go()}'
			. 'function onHO(ev){if(!ph||done||rep)return;if(ph.e&&(!ev.relatedTarget||!ph.e.contains(ev.relatedTarget)))ph=null}'
			. 'function rm(){d.removeEventListener("click",onC,!0);d.removeEventListener("keydown",onK,!0);d.removeEventListener("pointerover",onH,!0);d.removeEventListener("pointerout",onHO,!0)}'
			. 'd.addEventListener("click",onC,!0);d.addEventListener("keydown",onK,!0);d.addEventListener("pointerover",onH,{capture:!0,passive:!0});d.addEventListener("pointerout",onHO,{capture:!0,passive:!0});'
			. 'function isFnL(fn){return typeof fn==="function"||(fn&&typeof fn==="object"&&typeof fn.handleEvent==="function")}'
			. 'function callL(it,ev){if(it.o&&typeof it.o==="object"&&it.o.signal&&it.o.signal.aborted)return;if(typeof it.fn==="function")it.fn.call(it.ctx,ev);else it.fn.handleEvent(ev)}'
			// Trigger loader: parallel preload (modulepreload + crossorigin aware) + dynamic chunk MO + sequential/module execution + DOMContentLoaded/load capture.
			. 'function go(){if(run)return;run=1;if(tm)clearTimeout(tm);'
			. 'd.removeEventListener("focusin",onF,!0);w.removeEventListener("mousemove",onM);'
			. 'for(var i=0;i<ev.length;i++)w.removeEventListener(ev[i],go);'
			. 'if(io)io.disconnect();'
			. 'if(w.MutationObserver){try{mo=new MutationObserver(function(ms){for(var i=0;i<ms.length;i++){var ad=ms[i].addedNodes;for(var j=0;j<ad.length;j++){var n=ad[j];if(n&&n.nodeType===1&&n.tagName==="SCRIPT"&&n.src&&!n._ec){var u="";try{u=new URL(n.src,w.location.href).origin}catch(_){}if(u===w.location.origin){pend++;sawPend=1;(function(sc){var dn=function(){if(!sc._ed){sc._ed=1;if(pend>0)pend--}};sc.addEventListener("load",dn,{once:!0});sc.addEventListener("error",dn,{once:!0});setTimeout(dn,4000)})(n)}}}}});mo.observe(d.documentElement,{childList:!0,subtree:!0})}catch(_){}}'
			. 'var q=[].slice.call(d.querySelectorAll(\'script[type="text/ec-delay"]\'));'
			. 'if(!q.length){fin();return}'
			// Parallel network preload for all delayed external scripts (modulepreload for ES modules, preserving crossorigin).
			. 'for(var p=0;p<q.length;p++){var qn=q[p],u=qn.getAttribute("data-ec-src");if(u){var l=d.createElement("link");if(qn.getAttribute("data-ec-type")==="module"){l.rel="modulepreload"}else{l.rel="preload";l.as="script"}var co=qn.getAttribute("crossorigin");if(co!==null)l.setAttribute("crossorigin",co);l.href=u;d.head.appendChild(l)}}'
			// Temporarily intercept DOMContentLoaded (document + window) / load registrations while delayed scripts execute.
			. 'var dAdd=d.addEventListener,wAdd=w.addEventListener;'
			. 'd.addEventListener=function(t,fn,o){if(t==="DOMContentLoaded"&&isFnL(fn)){dcl.push({ctx:d,fn:fn,o:o});return}return dAdd.call(d,t,fn,o)};'
			. 'w.addEventListener=function(t,fn,o){if(t==="DOMContentLoaded"&&isFnL(fn)){dcl.push({ctx:w,fn:fn,o:o});return}if(t==="load"&&isFnL(fn)){ld.push({ctx:w,fn:fn,o:o});return}return wAdd.call(w,t,fn,o)};'
			. 'var idx=0;'
			. 'function mk(o){var s=d.createElement("script"),as=o.attributes;s._ec=1;for(var k=0;k<as.length;k++){var n=as[k].name;if(n!=="type"&&n!=="data-ec-src"&&n!=="data-ec-type")s.setAttribute(n,as[k].value)}var ot=o.getAttribute("data-ec-type");if(ot)s.type=ot;return s}'
			. 'function step(){if(idx>=q.length){d.addEventListener=dAdd;w.addEventListener=wAdd;fin();return}'
			. 'var o=q[idx++],s=mk(o),ot=o.getAttribute("data-ec-type"),src=o.getAttribute("data-ec-src"),isA=o.hasAttribute("async");'
			. 'if(src&&isA){s.async=!0;s.src=src;o.replaceWith(s);step()}'
			. 'else if(src&&ot==="module"){var ms=[{o:o,s:s,u:src}];while(idx<q.length){var nq=q[idx];if(nq.getAttribute("data-ec-src")&&nq.getAttribute("data-ec-type")==="module"&&!nq.hasAttribute("async")){idx++;ms.push({o:nq,s:mk(nq),u:nq.getAttribute("data-ec-src")})}else break}var rem=ms.length,adv=0,st=0,nx=function(){if(adv)return;adv=1;if(st)clearTimeout(st);step()};st=setTimeout(nx,8000);for(var m2=0;m2<ms.length;m2++){(function(it){var dn=0,ok=function(){if(dn)return;dn=1;if(--rem<=0)nx()};it.s.onload=it.s.onerror=ok;it.s.src=it.u;it.o.replaceWith(it.s)})(ms[m2])}}'
			. 'else if(src){s.async=!1;var adv=0,st=0,nx=function(){if(adv)return;adv=1;if(st)clearTimeout(st);step()};st=setTimeout(nx,8000);s.onload=s.onerror=nx;s.src=src;o.replaceWith(s)}'
			. 'else if(ot==="module"){var txt=o.textContent||"",runM=function(tg,cd){var mid=++mc,fr=0,st=0;w.__ecMD=w.__ecMD||{};var dm=function(){if(fr)return;fr=1;if(st)clearTimeout(st);if(w.__ecMD)delete w.__ecMD[mid];step()};w.__ecMD[mid]=dm;st=setTimeout(dm,4000);var s2=mk(o);s2.type="module";s2.onerror=dm;s2.text=cd+"\n;window.__ecMD&&window.__ecMD["+mid+"]&&window.__ecMD["+mid+"]();";tg.replaceWith(s2)};if(w.Blob&&w.URL&&URL.createObjectURL&&!/\b(?:import|export)\b[\s\S]*?\bfrom\b|\bimport\s*[\'"]|\bimport\s*\(|\bimport\.meta\b/.test(txt)){try{var bu=URL.createObjectURL(new Blob([txt],{type:"text/javascript"})),adv=0,st=0,nx=function(){if(adv)return;adv=1;if(st)clearTimeout(st);try{URL.revokeObjectURL(bu)}catch(_){}step()};st=setTimeout(nx,8000);s.onload=nx;s.onerror=function(){if(adv)return;adv=1;if(st)clearTimeout(st);try{URL.revokeObjectURL(bu)}catch(_){}runM(s,txt)};s.src=bu;o.replaceWith(s);return}catch(_){}}runM(o,txt)}'
			. 'else{s.async=!1;s.text=o.textContent||"";o.replaceWith(s);step()}}'
			. 'step()}'
			// Replay captured lifecycle events + pending first interaction (async-hydration, chunk, and rAF aware; 10s Slow-4G-safe window).
			. 'function fin(){'
			. 'var rec0=pc||pk||ph,elRdy=0,elWt="",elHk=0;'
			. 'function hookEl(){if(elHk)return;var r=pc||pk||ph||rec0;try{var wg=r&&r.e&&r.e.closest?r.e.closest(".elementor-widget[data-widget_type]"):null;if(wg){elWt=wg.getAttribute("data-widget_type")||"";if(elWt&&w.elementorFrontend&&w.elementorFrontend.hooks&&w.elementorFrontend.hooks.addAction){elHk=1;w.elementorFrontend.hooks.addAction("frontend/element_handler_ready/"+elWt,function(){elRdy=1})}}}catch(_){}}'
			. 'hookEl();'
			. 'var i,e1=new Event("DOMContentLoaded",{bubbles:!0});'
			. 'for(i=0;i<dcl.length;i++)try{callL(dcl[i],e1)}catch(_){}'
			. 'try{d.dispatchEvent(e1);d.dispatchEvent(new Event("readystatechange"))}catch(_){}'
			. 'var e2=new Event("load");'
			. 'for(i=0;i<ld.length;i++)try{callL(ld[i],e2)}catch(_){}'
			. 'try{w.dispatchEvent(e2);w.dispatchEvent(new Event("pageshow"))}catch(_){}'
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
			// Real-interaction triggers + >15px mousemove guard + form focusin + post-scroll 300px IO for captchas.
			. 'var ev=["pointerdown","keydown","touchstart","wheel"];'
			. 'for(var j=0;j<ev.length;j++)w.addEventListener(ev[j],go,{once:!0,passive:!0});'
			. 'function onM(e){if(mx===null){mx=e.clientX;my=e.clientY;return}if(Math.abs(e.clientX-mx)+Math.abs(e.clientY-my)>15)go()}'
			. 'w.addEventListener("mousemove",onM,{passive:!0});'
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
